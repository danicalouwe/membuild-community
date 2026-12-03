// Sound on stories and reels: the member's choice, kept on this device across visits (like Instagram).
// Turning the sound on or off with the button saves it; the browser refusing sound does not.
//
// iPhones only let a video play with sound when it starts from a tap. Stories therefore use one shared
// <video> that the tap opening the viewer starts playing; after that one tap, the same video may play
// later stories with sound too.
import { ref } from 'vue'

const KEY = 'mbcom-sound'

function read() {
  try {
    const v = localStorage.getItem(KEY)
    return v === 'on' || v === 'off' ? v : null
  } catch {
    return null
  }
}

/** 'on', 'off', or null when the member hasn't chosen yet. */
export const soundChoice = ref(read())

/** The member pressed the sound button. */
export function chooseSound(on) {
  soundChoice.value = on ? 'on' : 'off'
  try {
    localStorage.setItem(KEY, soundChoice.value)
  } catch {
    // Private window or storage blocked: the choice lasts for this page only.
  }
}

let player = null

/** The one <video> every story video plays in. */
export function storyPlayer() {
  if (!player) {
    player = document.createElement('video')
    player.playsInline = true
    player.setAttribute('playsinline', '')
    player.preload = 'auto'
  }
  return player
}

let silence = null

// A tenth of a second of silence, to start the shared video from the tap when the first story isn't a video.
function silentClip() {
  if (silence) return silence
  const rate = 8000
  const samples = 800
  const buf = new DataView(new ArrayBuffer(44 + samples))
  const text = (at, s) => [...s].forEach((c, i) => buf.setUint8(at + i, c.charCodeAt(0)))
  text(0, 'RIFF')
  buf.setUint32(4, 36 + samples, true)
  text(8, 'WAVEfmt ')
  buf.setUint32(16, 16, true)
  buf.setUint16(20, 1, true) // PCM
  buf.setUint16(22, 1, true) // mono
  buf.setUint32(24, rate, true)
  buf.setUint32(28, rate, true)
  buf.setUint16(32, 1, true)
  buf.setUint16(34, 8, true)
  text(36, 'data')
  buf.setUint32(40, samples, true)
  for (let i = 0; i < samples; i++) buf.setUint8(44 + i, 128) // 8-bit silence
  silence = URL.createObjectURL(new Blob([buf], { type: 'audio/wav' }))
  return silence
}

/**
 * Call inside the tap that opens the stories. With the first story's video address it starts that video
 * straight away (with sound unless the member turned sound off); without one it plays a moment of silence.
 */
export function startStoriesFromTap(url) {
  const v = storyPlayer()
  v.muted = soundChoice.value === 'off'
  if (url) {
    if (v.getAttribute('src') !== url) v.src = url
    v.play().catch(() => {})
  } else if (soundChoice.value !== 'off') {
    v.src = silentClip()
    v.play().then(() => v.getAttribute('src') === silence && v.pause()).catch(() => {})
  }
}
