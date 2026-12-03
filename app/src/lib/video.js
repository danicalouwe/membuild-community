import {
  BlobSource,
  BufferTarget,
  CanvasSink,
  Conversion,
  Input,
  MP4,
  Mp4OutputFormat,
  Output,
  QTFF,
  Quality,
  WEBM,
  canEncodeVideo,
} from 'mediabunny'

// What phones and cameras record: MP4, QuickTime (.mov from iPhones) and WebM.
// Naming just these (not ALL_FORMATS) keeps the other demuxers out of the bundle.
const FORMATS = [MP4, QTFF, WEBM]

import { even, SHORT_SIDE } from './poster.js'
import { toBlob } from './image.js'
import { t } from './i18n.js'

// Full HD (1080p) since 3 Dec: the story camera records it, and 720p looked soft.
const VIDEO_SHORT_SIDE = 1080
const BITRATE = 4_000_000

/**
 * Re-encodes a video in the browser to 1080p H.264 MP4 with the index at the
 * front (fast start) and frequent keyframes, trimmed to `maxSeconds`.
 * Falls back to the original file when the browser cannot encode video.
 *
 * @param {File} file
 * `tall` keeps the middle of a wide video at 9:16, like a story (a computer's webcam).
 *
 * @param {{maxSeconds?: number, tall?: boolean, onProgress?: (fraction: number) => void, signal?: AbortSignal}} opts
 * @returns {Promise<{blob: Blob, width: number, height: number, duration: number, compressed: boolean}>}
 */
export async function compressVideo(file, { maxSeconds = 60, tall = false, onProgress, signal } = {}) {
  const input = new Input({ source: new BlobSource(file), formats: FORMATS })
  const track = await input.getPrimaryVideoTrack()
  if (!track) throw Object.assign(new Error(t.__('This file has no video.', 'membuild-community')), { ours: true })

  const duration = await input.computeDuration()
  const crop = tall && track.displayWidth * 16 > track.displayHeight * 9 ? middle(track.displayWidth, track.displayHeight) : null
  const shownWidth = crop?.width ?? track.displayWidth
  const shownHeight = crop?.height ?? track.displayHeight
  const scale = Math.min(1, VIDEO_SHORT_SIDE / Math.min(shownWidth, shownHeight))
  const width = even(shownWidth * scale)
  const height = even(shownHeight * scale)
  const end = Math.min(duration, maxSeconds)

  const fallback = { blob: file, width: track.displayWidth, height: track.displayHeight, duration: end, compressed: false }
  const canEncode =
    typeof VideoEncoder !== 'undefined' && (await canEncodeVideo('avc', { width, height, bitrate: BITRATE }).catch(() => false))
  if (!canEncode) {
    if (duration > maxSeconds + 0.5) {
      throw Object.assign(new Error(t.sprintf(/* translators: %d: the longest clip allowed, in seconds */ t._n('This browser can\'t trim video. Please choose a clip under %d second.', 'This browser can\'t trim video. Please choose a clip under %d seconds.', maxSeconds, 'membuild-community'), maxSeconds)), { ours: true })
    }
    return fallback
  }

  const output = new Output({ format: new Mp4OutputFormat({ fastStart: 'in-memory' }), target: new BufferTarget() })
  const conversion = await Conversion.init({
    input,
    output,
    trim: { start: 0, end },
    video: { ...(crop ? { crop } : {}), width, height, fit: 'contain', codec: 'avc', quality: new Quality({ bitrate: BITRATE }), keyFrameInterval: 2, forceTranscode: true },
  })
  if (!conversion.isValid) {
    if (duration > maxSeconds + 0.5) {
      throw Object.assign(new Error(t.sprintf(/* translators: %d: the longest clip allowed, in seconds */ t._n('Please choose a clip under %d second.', 'Please choose a clip under %d seconds.', maxSeconds, 'membuild-community'), maxSeconds)), { ours: true })
    }
    return fallback
  }

  const abort = () => conversion.cancel()
  if (signal?.aborted) abort() // stopped while getting ready: don't keep the phone busy
  signal?.addEventListener('abort', abort, { once: true })
  conversion.onProgress = (p) => onProgress?.(p)
  try {
    await conversion.execute()
  } finally {
    signal?.removeEventListener('abort', abort)
  }

  const blob = new Blob([output.target.buffer], { type: 'video/mp4' })
  // A short, already-small MP4 can come out larger; keep whichever is smaller.
  if (!crop && blob.size >= file.size && file.type === 'video/mp4' && duration <= maxSeconds + 0.5) return fallback
  return { blob, width, height, duration: end, compressed: true }
}

/** The middle of a wide frame at 9:16, in whole even pixels. */
function middle(w, h) {
  const width = Math.min(w, even((h * 9) / 16))
  return { left: Math.floor((w - width) / 4) * 2, top: 0, width, height: h }
}

/**
 * The video's size and length, read from the file itself (no <video> element).
 *
 * @param {Blob} file
 * @returns {Promise<{width: number, height: number, duration: number}>}
 */
export async function readVideo(file) {
  const input = new Input({ source: new BlobSource(file), formats: FORMATS })
  const track = await input.getPrimaryVideoTrack()
  if (!track) throw Object.assign(new Error(t.__('This file has no video.', 'membuild-community')), { ours: true })
  return { width: track.displayWidth, height: track.displayHeight, duration: await input.computeDuration() }
}

/**
 * A JPEG poster frame decoded straight from the file, for when the browser's own
 * <video> element never hands one over (seen on iPhones).
 *
 * @param {Blob} blob
 * @returns {Promise<{blob: Blob, width: number, height: number, duration: number}>}
 */
export async function grabFrame(blob) {
  const input = new Input({ source: new BlobSource(blob), formats: FORMATS })
  const track = await input.getPrimaryVideoTrack()
  if (!track) throw new Error('no video track')
  const duration = await input.computeDuration()
  const scale = Math.min(1, SHORT_SIDE / Math.min(track.displayWidth, track.displayHeight))
  const width = even(track.displayWidth * scale)
  const height = even(track.displayHeight * scale)
  const sink = new CanvasSink(track, { width, height, fit: 'contain' })
  const frame = (await sink.getCanvas(Math.min(0.5, duration / 3))) || (await sink.getCanvas(0))
  if (!frame) throw new Error('no frame')
  let canvas = frame.canvas
  if (!(canvas instanceof HTMLCanvasElement)) {
    // an OffscreenCanvas: copy it onto a normal one so toBlob works everywhere
    const plain = document.createElement('canvas')
    plain.width = width
    plain.height = height
    plain.getContext('2d').drawImage(canvas, 0, 0)
    canvas = plain
  }
  const poster = await toBlob(canvas, 'image/jpeg', 0.8)
  if (!poster) throw new Error('no poster')
  return { blob: poster, width, height, duration }
}
