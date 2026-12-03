import { reactive } from 'vue'
import { request, timeLimit } from '../api.js'
import { cfg } from '../config.js'
import { prepareImage } from './image.js'
import { uploadBlob } from './upload.js'
import { t } from './i18n.js'
import { reportProblem } from './problems.js'

let localId = 0

/**
 * Starts processing and uploading a picked file right away, so by the time
 * the member taps "Post" the upload is usually already done.
 *
 * Returns a reactive attachment: { kind, previewUrl, width, height, status,
 * stage, progress, media, error, cancel(), release() }.
 *
 * The local previews are object URLs that hold the file in memory: cancel()
 * (removed or discarded) and release() (the saved media now shows instead)
 * let them go. cancel() also deletes whatever already reached the server, so a
 * photo or video the member didn't post doesn't stay behind.
 */
export function startAttachment(file, { compress = true, bunny = true, tall = false } = {}) {
  const kind = file.type.startsWith('video/') ? 'video' : file.type.startsWith('image/') ? 'image' : 'file'
  const controller = new AbortController()
  const item = reactive({
    key: `local-${++localId}`,
    kind,
    previewUrl: URL.createObjectURL(file),
    poster: null,
    width: 0,
    height: 0,
    status: 'working', // working | done | error
    stage: kind === 'video' && compress ? t._x('Preparing', 'upload stage', 'membuild-community') : t._x('Uploading', 'upload stage', 'membuild-community'),
    name: file.name,
    preparing: kind === 'video' && compress, // shrinking on the phone, before anything is sent
    progress: 0,
    media: null,
    posterId: null, // a video's poster frame, uploaded before the video itself
    error: null,
    cancel: () => {
      controller.abort()
      release()
      // The server only deletes the member's own uploads that nothing uses yet.
      for (const id of [item.media?.id, item.media ? null : item.posterId]) {
        if (id) request(`/media/${id}`, { method: 'DELETE' }).catch(() => {}) // left over, the hourly cleanup removes it
      }
    },
    release: () => release(),
  })
  function release() {
    for (const key of ['previewUrl', 'poster']) {
      if (item[key]?.startsWith('blob:')) URL.revokeObjectURL(item[key])
    }
  }
  item.promise = run(item, file, controller.signal, compress, bunny, tall).catch((err) => {
    if (controller.signal.aborted) return
    item.status = 'error'
    item.error = err.message || t.__('Upload failed', 'membuild-community')
  })
  return item
}

/** Videos go to Bunny Stream when the admin turned it on (stories excepted); everything else to the site. */
async function uploadVideo(blob, opts, bunny) {
  if (bunny && cfg.community.video === 'bunny') {
    const { uploadToBunny } = await import('./bunny.js')
    return uploadToBunny(blob, opts)
  }
  return uploadBlob(blob, opts)
}

// The browser's own decode errors ("The source image cannot be decoded.") mean nothing to a member:
// say it in one plain line. Our own messages (clip too long, no video) are marked `ours` and kept (#134, #62, #94).
const unreadable = (line) => (err) => {
  throw err?.ours ? err : new Error(line)
}
const photoLine = () => t.__('We couldn’t open this photo. Try another one.', 'membuild-community')
const videoLine = () => t.__('We couldn’t open this video. Try another one.', 'membuild-community')

async function run(item, file, signal, compress, bunny, tall) {
  if (item.kind === 'file') {
    item.media = await uploadBlob(file, { name: file.name, signal, onProgress: (p) => (item.progress = p) })
  } else if (item.kind === 'video' && !compress) {
    // Lesson videos can be long: upload the original, with a poster frame for the player.
    const poster = await posterFor(file, file, signal)
    if (poster) item.poster = URL.createObjectURL(poster.blob)
    const posterMedia = poster ? await uploadBlob(poster.blob, { name: 'poster.jpg', meta: { width: poster.width, height: poster.height }, signal }) : null
    item.posterId = posterMedia?.id ?? null
    item.media = await uploadVideo(
      file,
      {
        name: file.name,
        meta: { width: poster?.width || 0, height: poster?.height || 0, duration: poster?.duration || 0, poster_media_id: posterMedia?.id },
        signal,
        onProgress: (p) => (item.progress = p),
      },
      bunny,
    )
  } else if (item.kind === 'image') {
    const { blob, width, height } = await prepareImage(file).catch(unreadable(photoLine()))
    Object.assign(item, { width, height })
    item.media = await uploadBlob(blob, {
      name: file.name,
      meta: { width, height },
      signal,
      onProgress: (p) => (item.progress = p),
    })
  } else {
    item.stage = t._x('Preparing', 'upload stage', 'membuild-community')
    const video = await shrink(file, signal, (p) => (item.progress = p * 0.5), tall)
    const poster = await posterFor(video.blob, file, signal)
    Object.assign(item, { width: video.width, height: video.height })
    if (poster) item.poster = URL.createObjectURL(poster.blob)

    item.stage = t._x('Uploading', 'upload stage', 'membuild-community')
    item.preparing = false
    const posterMedia = poster
      ? await uploadBlob(poster.blob, {
          name: 'poster.jpg',
          meta: { width: poster.width, height: poster.height },
          signal,
        })
      : null
    item.posterId = posterMedia?.id ?? null
    item.media = await uploadVideo(
      video.blob,
      {
        name: video.compressed ? file.name.replace(/\.[^.]+$/, '') + '.mp4' : file.name,
        meta: { width: video.width, height: video.height, duration: video.duration, poster_media_id: posterMedia?.id },
        signal,
        onProgress: (p) => (item.progress = 0.5 + p * 0.5),
      },
      bunny,
    )
  }
  item.progress = 1
  item.status = 'done'
  item.stage = t._x('Ready', 'upload stage', 'membuild-community')
}

/**
 * A GIF picked from GIPHY, as an attachment like a photo: it becomes a media
 * row of the member's own that points at GIPHY's address (nothing is copied).
 * Same shape as startAttachment(), so composers treat both the same.
 */
export function startGif(gif) {
  const item = reactive({
    key: `local-${++localId}`,
    kind: 'image',
    previewUrl: gif.preview,
    poster: null,
    width: gif.pick.width,
    height: gif.pick.height,
    status: 'working',
    stage: t._x('Adding', 'upload stage', 'membuild-community'),
    name: gif.title || 'GIF',
    progress: 1,
    media: null,
    posterId: null,
    error: null,
    cancel: () => {
      if (item.media?.id) request(`/media/${item.media.id}`, { method: 'DELETE' }).catch(() => {})
    },
    release: () => {},
  })
  item.promise = request('/media/gif', { method: 'POST', signal: timeLimit(30000), body: { id: gif.id, url: gif.pick.url, mp4: gif.pick.mp4, still: gif.pick.still, width: gif.pick.width, height: gif.pick.height, title: gif.title } })
    .then((media) => {
      item.media = media
      item.previewUrl = media.url
      item.status = 'done'
    })
    .catch((err) => {
      item.status = 'error'
      item.error = err.message
    })
  return item
}

// Shrinking a video and grabbing its poster frame happen on the phone. If the phone stops answering
// (seen on an iPhone: stuck on 50% for good), these limits move on instead of waiting forever, and the
// Problems page gets a line saying which step stopped.
const SHRINK_STALL = 20000 // no progress for this long while shrinking
const POSTER_LIMIT = 10000 // per way of getting a poster frame

function noteStall(step, file) {
  const size = Math.round((file.size / 1048576) * 10) / 10
  const browser = navigator.userAgent.match(/(iPhone|iPad|Android)[^;)]*/)?.[0] || ''
  reportProblem(new Error(`A video stopped while ${step} (${file.type || 'unknown type'}, ${size} MB${browser ? `, ${browser}` : ''}); it went on without that step.`), 'video', 0, step)
}

/** Waits for `promise`, but gives up once `ms` pass (null: no time limit) or `signal` aborts. */
function within(promise, ms, signal) {
  return new Promise((resolve, reject) => {
    const giveUp = () => reject(Object.assign(new Error('stalled'), { stalled: true }))
    const timer = ms ? setTimeout(giveUp, ms) : null
    if (signal?.aborted) giveUp()
    signal?.addEventListener('abort', giveUp, { once: true })
    promise.then(resolve, reject).finally(() => {
      clearTimeout(timer)
      signal?.removeEventListener('abort', giveUp)
    })
  })
}

/** Shrinks a video to 1080p; if the phone stalls, the original file goes up instead (when it's short enough). */
async function shrink(file, signal, onProgress, tall = false) {
  const { compressVideo, readVideo } = await import('./video.js')
  const guard = new AbortController()
  const stop = () => guard.abort()
  signal.addEventListener('abort', stop, { once: true })
  let timer
  const poke = () => {
    clearTimeout(timer)
    timer = setTimeout(() => guard.abort(), SHRINK_STALL)
  }
  poke()
  try {
    return await within(
      compressVideo(file, {
        maxSeconds: cfg.limits.reelSeconds,
        tall,
        signal: guard.signal,
        onProgress: (p) => {
          poke()
          onProgress(p)
        },
      }),
      null, // only the stall guard ends it
      guard.signal,
    ).catch(unreadable(videoLine()))
  } catch (err) {
    if (signal.aborted || !guard.signal.aborted) throw err
    noteStall('shrinking', file)
    const { width, height, duration } = await within(readVideo(file), POSTER_LIMIT, signal).catch(unreadable(videoLine()))
    const max = cfg.limits.reelSeconds
    if (duration > max + 0.5) {
      throw new Error(t.sprintf(/* translators: %d: the longest clip allowed, in seconds */ t._n('Please choose a clip under %d second.', 'Please choose a clip under %d seconds.', max, 'membuild-community'), max))
    }
    return { blob: file, width, height, duration, compressed: false }
  } finally {
    clearTimeout(timer)
    signal.removeEventListener('abort', stop)
  }
}

/** A poster frame: from a <video> element, else decoded from the file, else none (the video still goes up). */
async function posterFor(blob, file, signal) {
  const { capturePoster } = await import('./poster.js')
  const limit = AbortSignal.any ? AbortSignal.any([signal, timeLimit(POSTER_LIMIT)]) : timeLimit(POSTER_LIMIT)
  try {
    return await within(capturePoster(blob, limit), POSTER_LIMIT, signal) // the element is let go when the limit ends
  } catch (err) {
    if (signal.aborted) throw err
  }
  try {
    const { grabFrame } = await import('./video.js')
    return await within(grabFrame(blob), POSTER_LIMIT, signal)
  } catch (err) {
    if (signal.aborted) throw err
  }
  noteStall('getting a cover picture', file)
  return null
}
