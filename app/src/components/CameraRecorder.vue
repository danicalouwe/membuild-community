<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { cfg } from '../config.js'
import { countCameras, openCamera, recorderType } from '../lib/camera.js'
import { t } from '../lib/i18n.js'
import { useDialog } from '../lib/useDialog.js'
import Icon from './Icon.vue'

// Record a video (canvas: Story camera, 3 Dec). Full screen on phones; on computers a tall frame
// shaped like a story inside the creator. Up to the story and reel limit, then it stops by itself.
// Close throws the take away; a call, a lock or switching apps keeps it and goes to the Preview.
const emit = defineEmits(['done', 'close', 'pick'])

const LIMIT = cfg.limits?.reelSeconds || 60
const phone = window.matchMedia('(max-width: 767px)').matches

const panel = ref(null)
const view = ref(null)
const state = ref('starting') // starting | ready | recording | stopping | blocked | missing
const facing = ref(phone ? 'environment' : 'user')
const cameras = ref(1)
const elapsed = ref(0)
const said = ref('') // read out by screen readers
const mirrored = computed(() => facing.value === 'user') // like a mirror; the posted video is not
const recording = computed(() => state.value === 'recording')

let stream = null
let recorder = null
let chunks = []
let started = 0
let timer = null
let keep = false
let gone = false

function stopTracks() {
  stream?.getTracks().forEach((track) => track.stop())
  stream = null
}

async function start() {
  stopTracks()
  state.value = 'starting'
  try {
    const next = await openCamera(facing.value)
    if (gone) return next.getTracks().forEach((track) => track.stop())
    stream = next
    // The phone or another app took the camera (a call, Siri, an unplugged webcam): start it again
    // when nothing is being recorded; a recording in progress stops by itself and is kept.
    stream.getVideoTracks().forEach((track) => track.addEventListener('ended', () => state.value === 'ready' && !gone && start()))
    view.value.srcObject = stream
    await view.value.play().catch(() => {})
    cameras.value = await countCameras()
    state.value = 'ready'
  } catch (err) {
    if (gone) return
    state.value = err?.name === 'NotFoundError' || err?.name === 'OverconstrainedError' ? 'missing' : 'blocked'
    said.value = state.value === 'missing' ? t.__('We can’t find a camera', 'membuild-community') : t.__('We can’t use your camera', 'membuild-community')
  }
}

function record() {
  if (state.value !== 'ready' || !stream) return
  const type = recorderType(stream.getAudioTracks().length > 0)
  const begin = (options) => {
    const next = new MediaRecorder(stream, options)
    next.ondataavailable = (e) => e.data?.size && chunks.push(e.data)
    next.onstop = finished
    next.onerror = () => clearInterval(timer) // it stops next; finished() keeps what was recorded
    next.start(1000)
    return next
  }
  chunks = []
  keep = false
  try {
    recorder = begin({ ...(type ? { mimeType: type } : {}), videoBitsPerSecond: 8_000_000 })
  } catch {
    try {
      recorder = begin() // the browser's own choice
    } catch {
      return
    }
  }
  started = performance.now()
  elapsed.value = 0
  state.value = 'recording'
  said.value = t.__('Recording', 'membuild-community')
  timer = setInterval(() => {
    elapsed.value = Math.min(LIMIT, (performance.now() - started) / 1000)
    if (elapsed.value >= LIMIT) stopRecording()
  }, 200)
}

function stopRecording() {
  if (recorder?.state !== 'recording') return
  clearInterval(timer)
  keep = true
  state.value = 'stopping'
  said.value = t.__('Recording stopped', 'membuild-community')
  recorder.stop()
}

function finished() {
  const take = chunks
  chunks = []
  if (gone) return
  // Stopped without Stop (the camera was taken away, or an error): keep what was recorded.
  if (state.value === 'recording') {
    clearInterval(timer)
    keep = true
    said.value = t.__('Recording stopped', 'membuild-community')
  }
  if (!keep) return
  // A tap that started and stopped at once, or nothing came through: stay on the camera.
  if ((performance.now() - started) / 1000 < 1 || !take.length) {
    if (stream?.getVideoTracks().some((track) => track.readyState === 'live')) state.value = 'ready'
    else start()
    return
  }
  const mime = (recorder.mimeType || recorderType() || 'video/webm').split(';')[0]
  const file = new File(take, `recording.${mime.includes('mp4') ? 'mp4' : 'webm'}`, { type: mime })
  stopTracks()
  emit('done', file, { tall: !phone })
}

function close() {
  keep = false
  clearInterval(timer)
  if (recorder?.state === 'recording') recorder.stop()
  emit('close')
}

function flip() {
  if (state.value !== 'ready') return
  facing.value = facing.value === 'user' ? 'environment' : 'user'
  start()
}

// A call, locking the phone or switching apps: keep what was recorded. Coming back to a camera
// that's waiting, its picture can be paused or gone: wake it up.
function hidden() {
  if (document.hidden) {
    if (recording.value) stopRecording()
    return
  }
  if (state.value !== 'ready') return
  if (!stream || stream.getVideoTracks().some((track) => track.readyState === 'ended')) start()
  else view.value?.play().catch(() => {})
}

const clock = (s) => `${Math.floor(s / 60)}:${String(Math.floor(s % 60)).padStart(2, '0')}`

useDialog(panel, { onClose: close })
onMounted(() => {
  document.addEventListener('visibilitychange', hidden)
  start()
})
onBeforeUnmount(() => {
  gone = true
  keep = false
  clearInterval(timer)
  document.removeEventListener('visibilitychange', hidden)
  if (recorder?.state === 'recording') recorder.stop()
  stopTracks()
})
</script>

<template>
  <div ref="panel" class="camera" role="dialog" aria-modal="true" :aria-label="t.__('Record a video', 'membuild-community')">
    <div class="frame">
      <video v-show="state !== 'blocked' && state !== 'missing'" ref="view" class="view" :class="{ mirrored }" muted playsinline autoplay />

      <div v-if="state === 'blocked' || state === 'missing'" class="message">
        <Icon name="videoOff" :size="40" />
        <strong>{{ state === 'blocked' ? t.__('We can’t use your camera', 'membuild-community') : t.__('We can’t find a camera', 'membuild-community') }}</strong>
        <p v-if="state === 'blocked'">{{ t.__('Allow the camera and microphone for this site in your browser’s settings, then try again.', 'membuild-community') }}</p>
        <button v-if="state === 'blocked'" type="button" class="wide main" @click="start">{{ t.__('Try again', 'membuild-community') }}</button>
        <button type="button" class="wide" :class="{ main: state === 'missing' }" @click="emit('pick')">{{ t.__('Choose a video instead', 'membuild-community') }}</button>
      </div>

      <template v-else>
        <span class="shade top" aria-hidden="true" />
        <span class="shade bottom" aria-hidden="true" />
        <span v-if="recording || state === 'stopping'" class="timer"><i aria-hidden="true" />{{ clock(elapsed) }} / {{ clock(LIMIT) }}</span>
        <p v-else class="limit">{{ t.sprintf(/* translators: %d: the longest video, in seconds */ t._n('Up to %d second', 'Up to %d seconds', LIMIT, 'membuild-community'), LIMIT) }}</p>
        <button
          type="button"
          class="rec"
          :class="{ on: recording || state === 'stopping' }"
          :disabled="state === 'starting'"
          :style="{ '--done': `${(elapsed / LIMIT) * 360}deg` }"
          :aria-label="recording ? t.__('Stop recording', 'membuild-community') : t.__('Start recording', 'membuild-community')"
          @click="recording ? stopRecording() : state === 'ready' && record()"
        ><span /></button>
        <button v-if="cameras > 1 && state === 'ready'" type="button" class="flip" :aria-label="facing === 'user' ? t.__('Switch to back camera', 'membuild-community') : t.__('Switch to front camera', 'membuild-community')" @click="flip"><Icon name="switchCamera" :size="22" /></button>
      </template>

      <button type="button" class="close" :aria-label="t.__('Close camera', 'membuild-community')" @click="close"><Icon name="close" :size="20" /></button>
    </div>
    <p class="sr-only" aria-live="polite">{{ said }}</p>
  </div>
</template>

<style scoped>
/* Computers: over the creator's right side, a tall frame in the middle. */
.camera {
  position: absolute;
  inset: 0;
  z-index: 5;
  display: grid;
  place-items: center;
  padding: 24px;
  background: var(--player-surface);
  color: var(--on-color);
}

.frame {
  position: relative;
  height: min(100%, 860px);
  aspect-ratio: 9 / 16;
  overflow: hidden;
  border-radius: var(--radius-lg);
  background: var(--player-bg);
}

.view {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover; /* the middle of a wide webcam, as it will be posted */
}

.view.mirrored {
  transform: scaleX(-1);
}

/* Shading so the white buttons and words stay readable over a bright sky or a white wall. */
.shade {
  position: absolute;
  right: 0;
  left: 0;
  pointer-events: none;
}

.shade.top {
  top: 0;
  height: 110px;
  background: linear-gradient(color-mix(in srgb, var(--scrim) 55%, transparent), transparent);
}

.shade.bottom {
  bottom: 0;
  height: 180px;
  background: linear-gradient(transparent, color-mix(in srgb, var(--scrim) 55%, transparent));
}

.close,
.flip {
  position: absolute;
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: color-mix(in srgb, var(--scrim) 45%, transparent);
  color: var(--on-color);
  cursor: pointer;
}

.close {
  top: calc(16px + env(safe-area-inset-top));
  left: 14px;
}

.flip {
  right: 28px;
  bottom: calc(48px + env(safe-area-inset-bottom));
}

.timer {
  position: absolute;
  top: calc(24px + env(safe-area-inset-top));
  left: 50%;
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 5px 12px;
  border-radius: var(--radius-pill);
  background: color-mix(in srgb, var(--scrim) 60%, transparent);
  font-size: var(--fs-md);
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  transform: translateX(-50%);
}

.timer i {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--danger);
}

.limit {
  position: absolute;
  right: 0;
  bottom: calc(124px + env(safe-area-inset-bottom));
  left: 0;
  margin: 0;
  font-size: var(--fs-sm);
  font-weight: 600;
  text-align: center;
}

/* Record: a white ring with a red dot. Recording: a red square, and the ring fills to the limit. */
.rec {
  position: absolute;
  bottom: calc(34px + env(safe-area-inset-bottom));
  left: 50%;
  display: grid;
  place-items: center;
  width: 72px;
  height: 72px;
  padding: 0;
  border: 4px solid var(--on-color);
  border-radius: 50%;
  background: transparent;
  cursor: pointer;
  transform: translateX(-50%);
}

.rec span {
  width: 56px;
  height: 56px;
  border-radius: 50%;
  background: var(--danger);
  transition: all 0.15s ease;
}

.rec:disabled {
  opacity: 0.45;
  cursor: default;
}

.rec.on {
  border: 0;
  background: conic-gradient(var(--on-color) 0 var(--done), color-mix(in srgb, var(--on-color) 35%, transparent) var(--done) 360deg);
}

.rec.on::before {
  position: absolute;
  inset: 4px;
  border-radius: 50%;
  background: var(--player-surface);
  content: '';
}

.rec.on span {
  position: relative;
  width: 26px;
  height: 26px;
  border-radius: var(--radius-xs);
}

.rec.on:disabled {
  opacity: 1;
}

.message {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 14px;
  padding: 0 24px;
  background: var(--player-surface);
  text-align: center;
}

.message strong {
  font-size: var(--fs-xl);
}

.message p {
  margin: 0;
  color: color-mix(in srgb, var(--on-color) 80%, transparent);
}

.wide {
  width: 100%;
  max-width: 320px;
  min-height: 48px;
  border: 0;
  border-radius: var(--radius-pill);
  background: color-mix(in srgb, var(--on-color) 14%, transparent);
  color: var(--on-color);
  font-weight: 700;
  cursor: pointer;
}

.wide.main {
  background: var(--accent);
  color: var(--accent-ink);
}

/* Phones: the whole screen. */
@media (max-width: 767px) {
  .camera {
    position: fixed;
    z-index: 100;
    padding: 0;
    background: var(--player-bg);
  }

  .frame {
    width: 100%;
    height: 100%;
    aspect-ratio: auto;
    border-radius: 0;
  }
}
</style>
