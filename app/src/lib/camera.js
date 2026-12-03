// Our own camera for stories and reels. The iPhone's camera for websites records at 480 × 360;
// recording the camera ourselves (getUserMedia + MediaRecorder) keeps full HD.

/** True when this browser can show the camera and record it, so "Record a video" can show. */
export function canRecord() {
  return !!(window.isSecureContext && navigator.mediaDevices?.getUserMedia && typeof MediaRecorder !== 'undefined')
}

// MP4 first: iPhones record it, and it needs no conversion to play everywhere. Chrome and Firefox
// on computers record WebM; the phone-side shrink turns it into MP4 before it's sent.
const TYPES = ['video/mp4;codecs=avc1.640028,mp4a.40.2', 'video/mp4', 'video/webm;codecs=vp9,opus', 'video/webm;codecs=vp8,opus', 'video/webm']
const SILENT = ['video/mp4;codecs=avc1.640028', 'video/mp4', 'video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm'] // no microphone

export function recorderType(sound = true) {
  return (sound ? TYPES : SILENT).find((type) => MediaRecorder.isTypeSupported?.(type)) || ''
}

/** The camera (and microphone when there is one) at up to full HD. */
export async function openCamera(facing) {
  const video = { facingMode: { ideal: facing }, width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30 } }
  try {
    return await navigator.mediaDevices.getUserMedia({ video, audio: true })
  } catch (err) {
    // No microphone: record without sound rather than not at all.
    if (err?.name !== 'NotFoundError' && err?.name !== 'OverconstrainedError') throw err
    return navigator.mediaDevices.getUserMedia({ video, audio: false })
  }
}

/** How many cameras there are (after the member allowed one, so the list is complete). */
export async function countCameras() {
  try {
    return (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput').length
  } catch {
    return 1
  }
}
