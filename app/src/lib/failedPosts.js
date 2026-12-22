import { nextTick, onActivated, onBeforeUnmount, onDeactivated, onMounted } from 'vue'

/**
 * A post that couldn't be sent comes back in its window with everything in it. The composer it was
 * written in takes it when that's still on the page (Home's, a lesson's); App.vue takes the rest:
 * a finished course shared from a page without Home's composer, a question whose lesson has been
 * left, or a Home post once Home is put away. While any other post is being written or edited it
 * waits until that window closes, so neither one is lost or covered.
 */
const REOPEN = 'mbcom:reopen-composer'
export const REOPEN_ANYWHERE = 'mbcom:reopen-anywhere'

const waiting = []
const writing = new Set() // the post windows on screen

function next() {
  if (writing.size || !waiting.length) return
  const detail = waiting.shift()
  const taken = !window.dispatchEvent(new CustomEvent(REOPEN, { detail, cancelable: true }))
  if (!taken) window.dispatchEvent(new CustomEvent(REOPEN_ANYWHERE, { detail, cancelable: true }))
}

export function giveBack(draft) {
  waiting.push(draft)
  next()
}

/** In the post window itself: failed posts wait while it's on screen. */
export function usePostWindow() {
  const id = {}
  const open = () => writing.add(id)
  const closed = () => {
    writing.delete(id)
    nextTick(next) // after the window has really gone, so the next one starts fresh
  }
  onMounted(open)
  onActivated(open)
  onDeactivated(closed)
  onBeforeUnmount(closed)
}

/** In a composer: `mine` says whether a draft belongs here, `show` opens the window with it. */
export function useFailedPosts({ mine = () => true, show, event = REOPEN }) {
  let away = false // on a page kept in memory but not on screen (Home): nobody would see the window
  function take(e) {
    if (away || e.defaultPrevented || !mine(e.detail)) return
    e.preventDefault()
    show(e.detail)
  }
  onActivated(() => (away = false))
  onDeactivated(() => (away = true))
  onMounted(() => window.addEventListener(event, take))
  onBeforeUnmount(() => window.removeEventListener(event, take))
}
