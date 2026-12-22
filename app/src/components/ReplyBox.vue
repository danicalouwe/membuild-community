<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { answered, api } from '../api.js'
import { cfg } from '../config.js'
import { t } from '../lib/i18n.js'
import { holdReplyBox, mayLeaveReply } from '../lib/replyBox.js'
import { showToast } from '../lib/toast.js'
import { replyAdded } from '../stores/feed.js'
import { pointsMayHaveChanged } from '../stores/me.js'
import CommentBox from './CommentBox.vue'

/**
 * Reply, the way Facebook does it: a box right under the comment, the person's name already in it.
 * The words stay in the box until the server has them, so a reply that can't be sent is never lost.
 * `close` says why: 'done' (sent, or Escape) puts the keyboard back on Reply; otherwise something
 * else took over. Backspace at the start takes the name off; it still goes under that comment.
 */
const props = defineProps({ comment: { type: Object, required: true } })
const emit = defineEmits(['close', 'replied'])

const root = ref(null)
const box = ref(null)
const busy = ref(false)
const error = ref('')
const name = props.comment.author?.name || ''
let alive = true

// The answer was lost, but the reply may be saved all the same: then it isn't offered again, or it would be posted twice.
const plain = (s) => (s || '').replace(/\s+/g, ' ').trim()
async function savedAnyway(content, pic) {
  const res = await api.replies(props.comment.parent_id || props.comment.id).then(answered).catch(() => null)
  const mine = res?.items?.findLast((r) => r.author?.id === cfg.user.id)
  const now = mine && Date.now() - new Date(mine.created_at) < 120000 // not the same words from an earlier day
  return now && plain(mine.content) === plain(content) && (mine.image?.url || mine.image_url || '') === (pic?.media.url || '') ? mine : null
}

async function send({ content, pic, named }) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  try {
    if (pic) await pic.promise
    if (pic && pic.status !== 'done') throw new Error(pic.error || t.__('The photo failed to upload.', 'membuild-community'))
    const c = props.comment
    const saved = await api.createComment(c.post_id, content, { parentId: c.id, replyToUserId: named ? c.author.id : 0, mediaId: pic?.media.id })
      .then(answered)
      .catch(async (err) => {
        const there = err.code === 'no_answer' && (await savedAnyway(content, pic))
        if (there) return there
        throw err
      })
    replyAdded(c.post_id, saved)
    pointsMayHaveChanged()
    pic?.release()
    box.value?.clear()
    emit('replied', saved)
    emit('close', 'done')
  } catch (err) {
    busy.value = false
    if (!alive) return showToast(err.message) // the post was closed meanwhile
    error.value = err.message
    if (!root.value?.isConnected) return showToast(err.message) // Home is out of sight: the words wait there, in the box
    nextTick(inSight)
  }
}

function escape(e) {
  e.preventDefault()
  e.stopPropagation() // the post underneath stays open
  mayLeaveReply(root.value, 'done')
}

// The whole box stays in sight: above the phone's keyboard and tab bar, and in an opened post above
// the comment box pinned to its bottom.
function inSight() {
  const el = root.value
  if (!el) return
  let list = el.parentElement
  while (list && !/auto|scroll/.test(getComputedStyle(list).overflowY)) list = list.parentElement
  const pinned = el.closest('.thread')?.querySelector(':scope > .composer')
  const bar = list ? null : document.querySelector('.tabbar')
  const screen = window.visualViewport
  const floor = Math.min(
    screen ? screen.offsetTop + screen.height : window.innerHeight,
    list ? list.getBoundingClientRect().bottom : Infinity,
    pinned ? pinned.getBoundingClientRect().top : Infinity,
    bar && getComputedStyle(bar).display !== 'none' ? bar.getBoundingClientRect().top : Infinity,
  )
  const at = el.getBoundingClientRect()
  const under = at.bottom + 8 - floor
  const ceiling = list ? list.getBoundingClientRect().top : 64
  if (under > 0) (list || window).scrollBy({ top: Math.min(under, Math.max(0, at.top - ceiling)) })
}
const onScreen = () => root.value?.contains(document.activeElement) && inSight()

let release
onMounted(() => {
  release = holdReplyBox({
    root: () => root.value,
    dirty: () => !!box.value?.dirty(),
    busy: () => busy.value,
    close: (why) => emit('close', why),
    focus: () => box.value?.focus(),
  })
  box.value.focus({ preventScroll: true })
  nextTick(inSight)
  window.visualViewport?.addEventListener('resize', onScreen) // the keyboard opening
})
onBeforeUnmount(() => {
  alive = false
  release()
  window.visualViewport?.removeEventListener('resize', onScreen)
  if (!busy.value) box.value?.removePhoto() // thrown away: its upload goes too
})
</script>

<template>
  <div ref="root" class="reply-box">
    <CommentBox ref="box" :name="name" :label="t.sprintf(/* translators: %s: the name of the person being replied to */ t.__('Reply to %s…', 'membuild-community'), name)" :busy="busy" @send="send" @escape="escape" @changed="nextTick(inSight)" />
    <p v-if="error" class="error-text" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.reply-box {
  margin: 6px 0 2px;
}

.reply-box .error-text {
  margin: 6px 0 0 42px;
}
</style>
