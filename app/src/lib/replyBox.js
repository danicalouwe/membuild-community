import { askConfirm } from './confirm.js'
import { t } from './i18n.js'

/**
 * One reply box at a time, anywhere in the app. The open one (ReplyBox.vue) registers here as
 * { root(): Element, dirty(): boolean, busy(): boolean, close(why), focus() }.
 */
let current = null

export function holdReplyBox(box) {
  current = box
  return () => {
    if (current === box) current = null
  }
}

/**
 * Before something takes the reply box away (Reply on another comment, closing the post, another
 * page): true when it's gone or there was none. With words in it, asks first. `within` limits it
 * to a box inside that element. A reply on its way to the server is left alone: it finishes by itself.
 */
export async function mayLeaveReply(within = null, why = '') {
  const box = current
  // Home is kept in memory: a box that was left there while it was sending is out of sight, so it never asks.
  if (!box || box.busy() || !box.root()?.isConnected || (within && !within.contains(box.root()))) return true
  if (box.dirty()) {
    const discard = await askConfirm({ title: t.__('Discard your reply?', 'membuild-community'), text: t.__('What you wrote will be lost.', 'membuild-community'), confirm: t.__('Discard', 'membuild-community'), cancel: t.__('Keep writing', 'membuild-community'), danger: true })
    if (!discard) {
      box.focus()
      return false
    }
  }
  box.close(why)
  return true
}

export function watchReplyBox(router) {
  // Another page, topic or course tab (a link, the menu, the browser's back), or a linked post that closes
  // or makes way for another. A post opening over the page takes nothing away.
  // (a reply on the page behind that post stays).
  const swaps = (to, from) => {
    if (to.path !== from.path || ['topic', 'tab', 'quiz'].some((k) => (to.query[k] || '') !== (from.query[k] || ''))) return true
    return from.query.post && to.query.post !== from.query.post && !!current?.root()?.closest('[role="dialog"]')
  }
  router.beforeEach(async (to, from) => {
    if (swaps(to, from) && !(await mayLeaveReply())) return false
  })
  // Reloading or closing the tab: the browser's own question.
  window.addEventListener('beforeunload', (e) => {
    if (current?.root()?.isConnected && current.dirty()) e.preventDefault()
  })
}
