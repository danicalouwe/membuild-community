import { nextTick, reactive, watch } from 'vue'
import { celebrating } from './popups.js'

/**
 * One short message at the bottom of the screen ("Nice work! Lesson done."),
 * gone after a few seconds. A new one replaces the old. It can carry an icon
 * ('megaphone') and one action, like "View post" ({ label, post }), which opens
 * that post on top of the page; { label, to } goes to a page and { label, run } calls
 * a function. A message with an action stays a little longer.
 */
export const toast = reactive({ message: '', emoji: '', icon: '', action: null, id: 0 })

let timer = null
let waiting = null // a note that came while a celebration was up: it shows after, for its full time
export function showToast(message, emoji = '', { icon = '', action = null } = {}) {
  if (celebrating.value) {
    waiting = [message, emoji, { icon, action }]
    return
  }
  clearTimeout(timer)
  Object.assign(toast, { message, emoji, icon, action, id: toast.id + 1 })
  timer = setTimeout(hideToast, action ? 6000 : 3200)
}
watch(celebrating, (busy) => {
  if (busy && toast.message) hideToast() // a celebration takes the spot
  if (!busy && waiting) {
    const next = waiting
    waiting = null
    showToast(...next)
  }
})

/** Say it in a toast only when the page's own message (el) is out of sight, so it isn't said twice. */
export async function showToastUnlessSeen(el, message) {
  await nextTick()
  const box = el()?.getBoundingClientRect()
  if (!box || box.top < 56 || box.bottom > window.innerHeight - 72) showToast(message) // under the top or tab bar counts as out of sight
}

export function hideToast() {
  clearTimeout(timer)
  toast.message = ''
}
