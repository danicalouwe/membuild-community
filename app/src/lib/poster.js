import { toBlob } from './image.js'
import { t } from './i18n.js'

// Kept apart from video.js so grabbing a poster never loads the video encoder.
export const SHORT_SIDE = 720
export const even = (n) => Math.max(2, Math.round(n / 2) * 2)

/**
 * True when the picture is all black. iPhones sometimes draw a video before its frame is ready,
 * which gives an all-black poster (seen on a story recorded with the camera, 3 Dec).
 */
export function isBlank(canvas) {
  const small = document.createElement('canvas')
  small.width = 16
  small.height = 16
  const ctx = small.getContext('2d', { willReadFrequently: true })
  ctx.drawImage(canvas, 0, 0, 16, 16)
  const px = ctx.getImageData(0, 0, 16, 16).data
  for (let i = 0; i < px.length; i += 4) if (px[i] > 12 || px[i + 1] > 12 || px[i + 2] > 12) return false
  return true
}

/**
 * Grabs a JPEG poster frame shortly after the start, so the reel shows a real
 * image instantly while the video loads.
 *
 * @param {Blob} blob
 * @param {AbortSignal} [signal] stops waiting and lets the video element go
 * @returns {Promise<{blob: Blob, width: number, height: number, duration: number}>}
 */
export function capturePoster(blob, signal) {
  return new Promise((resolve, reject) => {
    const video = document.createElement('video')
    const src = URL.createObjectURL(blob)
    let settled = false
    const done = (fn, value) => {
      if (settled) return
      settled = true
      signal?.removeEventListener('abort', stop)
      URL.revokeObjectURL(src)
      video.removeAttribute('src')
      video.load()
      fn(value)
    }
    video.muted = true
    video.playsInline = true
    video.preload = 'auto'
    video.onloadeddata = () => {
      video.currentTime = Math.min(0.5, (video.duration || 1) / 3)
    }
    video.onseeked = async () => {
      if (!video.videoWidth || !video.videoHeight) return done(reject, new Error('no picture')) // a browser that can't show this video
      const scale = Math.min(1, SHORT_SIDE / Math.min(video.videoWidth, video.videoHeight))
      const canvas = document.createElement('canvas')
      canvas.width = even(video.videoWidth * scale)
      canvas.height = even(video.videoHeight * scale)
      canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height)
      if (isBlank(canvas)) return done(reject, new Error('blank picture')) // the other way of grabbing a frame takes over
      const poster = await toBlob(canvas, 'image/jpeg', 0.8)
      if (!poster) return done(reject, new Error('no poster'))
      done(resolve, { blob: poster, width: canvas.width, height: canvas.height, duration: video.duration })
    }
    video.onerror = () => done(reject, new Error(t.__('This video could not be read.', 'membuild-community')))
    const stop = () => done(reject, Object.assign(new Error('stalled'), { stalled: true }))
    if (signal?.aborted) return stop()
    signal?.addEventListener('abort', stop, { once: true })
    video.src = src
  })
}
