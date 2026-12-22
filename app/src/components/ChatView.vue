<script setup>
import { activeLabel, isOnline } from '../lib/online.js'
import { askConfirm } from '../lib/confirm.js'
import { showToast } from '../lib/toast.js'
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import GifMedia from './GifMedia.vue'
import { gifBox } from '../lib/gifBox.js'
import { api, timeLimit } from '../api.js'
import { cfg } from '../config.js'
import { keepUnsent, messages, watchChat, pulseNow, takeShareDraft, takeUnsent } from '../stores/messages.js'
import { startAttachment, startGif } from '../lib/attachments.js'
import { giphyOn } from '../lib/giphy.js'
import { emojiFor } from '../lib/reactions.js'
import ReactionPicker from './ReactionPicker.vue'
import { storyBg, tileWords } from '../lib/postStyle.js'
import { sharedIn } from '../lib/links.js'

// The message's text once its community link became a card: the URL comes out, the words stay.
function textBesideCard(m) {
  if (!m.content) return ''
  const shared = sharedIn(m.content)
  if (!shared || !m.sharedOk) return m.content
  return m.content.replace(shared.href, '').replace(/[ \t]+/g, ' ').trim()
}
import SharedPost from './SharedPost.vue'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import RichText from './RichText.vue'
const GifPicker = defineAsyncComponent(() => import('./GifPicker.vue'))
import { listNames, locale, t } from '../lib/i18n.js'
import { useLatest } from '../lib/useLatest.js'
import { useMenu } from '../lib/useMenu.js'

/**
 * One conversation: bubbles grouped by sender, time breaks, "Seen" avatars,
 * typing dots, reactions, replies, photos and unsend. New messages arrive
 * through the pulse (every 3 seconds while the chat is open).
 */
const props = defineProps({
  threadId: { type: Number, required: true },
  // A small window docked at the bottom right instead of the Messages page pane.
  docked: { type: Boolean, default: false },
})
const emit = defineEmits(['back', 'left', 'read', 'loaded', 'minimize', 'close', 'expand', 'muted', 'renamed'])

const chat = ref(null)
const items = ref([])
const hasMore = ref(false)
const loadingOlder = ref(false)
const typing = ref([])
const draft = ref('')
const replyTo = ref(null)
const photos = ref([])
const showEmoji = ref(false)
// The emoji button opens the floating emoji panel (search, categories), anchored to it.
const emojiBtn = ref(null)
function toggleEmoji(e) {
  emojiBtn.value = e.currentTarget
  showEmoji.value = !showEmoji.value
}
const menuFor = ref(null) // message id with the reaction pill open
const moreFor = ref(null) // message id with the ⋮ menu open
const { open: more, root: moreRoot, trigger: moreTrigger, list: moreList, toggle: toggleMore, close: closeMore, onKeydown: onMoreKey } = useMenu()
// At once (sync): a late reset would wipe the message just picked when one menu closes for another's (#214).
watch(more, (o) => !o && (moreFor.value = null), { flush: 'sync' })
const reactAt = ref(null) // the open picker's anchor: { rect, side }
const { open: headerMenu, root: headerMenuRoot, trigger: headerMenuTrigger, list: headerMenuList, toggle: toggleHeaderMenu, close: closeHeaderMenu, onKeydown: onHeaderMenuKey } = useMenu()
const error = ref('')
const scroller = ref(null)
const input = ref(null)
const photoInput = ref(null)
let stopWatching = null
let lastTyping = 0
let tempId = 0
// Loads finish after awaits: a closed chat (or one switched away from) must not start watching.
let alive = true
const latest = useLatest()

const others = computed(() => chat.value?.members.filter((m) => m.id !== cfg.user.id && !m.left) || [])
const isGroup = computed(() => chat.value?.type === 'group')
// A one-on-one chat whose other member was deleted: nobody left to read a reply.
const gone = computed(() => chat.value?.type === 'direct' && !others.value.length)
const title = computed(() => chat.value?.title || listNames(others.value.map((m) => m.name)) || (gone.value ? t.__('Former member', 'membuild-community') : t.__('Just you', 'membuild-community')))
const userById = computed(() => Object.fromEntries((chat.value?.members || []).concat([cfg.user]).map((u) => [u.id, u])))
const lastRealId = () => [...items.value].reverse().find((m) => typeof m.id === 'number')?.id || 0

/* ---------- Layout helpers ---------- */

const fmtTime = new Intl.DateTimeFormat(locale, { hour: 'numeric', minute: '2-digit' })
// One formatter for day and time, so each language orders and joins them its own way.
const fmtDayTime = new Intl.DateTimeFormat(locale, { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
function stamp(iso) {
  const d = new Date(iso)
  const today = new Date()
  const sameDay = d.toDateString() === today.toDateString()
  return sameDay ? t.sprintf(/* translators: %s: a time of day, e.g. 3:45 PM */ t.__('Today %s', 'membuild-community'), fmtTime.format(d)) : fmtDayTime.format(d)
}

// Each message knows whether it starts a new time block and whether it is
// the first/last bubble in a run from the same person, for Messenger-style grouping.
const rows = computed(() =>
  items.value.map((m, i) => {
    const prev = items.value[i - 1]
    const next = items.value[i + 1]
    const gap = (a, b) => !a || !b || Math.abs(new Date(b.created_at) - new Date(a.created_at)) > 20 * 60 * 1000
    return {
      m,
      showTime: gap(prev, m),
      first: !prev || prev.user_id !== m.user_id || gap(prev, m),
      last: !next || next.user_id !== m.user_id || gap(m, next),
    }
  }),
)

// "Seen": under my latest message, the people who have read up to it.
const seenBy = computed(() => {
  const mine = [...items.value].reverse().find((m) => m.mine && typeof m.id === 'number')
  if (!mine || !chat.value) return { id: null, users: [] }
  return { id: mine.id, users: others.value.filter((u) => u.last_read_id >= mine.id) }
})

function scrollToBottom(smooth = false) {
  nextTick(() => scroller.value?.scrollTo({ top: scroller.value.scrollHeight, behavior: smooth ? 'smooth' : 'auto' }))
}

/*
 * Opening a chat lands on the newest message. Shared posts, photos and GIFs finish
 * loading a moment later and would push it out of view, so for the first couple of
 * seconds the chat stays pinned to the bottom, unless the member scrolls up first.
 */
let pinned = false
let pinTimer = null
let pinObserver = null
function pinToBottom(ms = 2500) {
  pinned = true
  clearTimeout(pinTimer)
  pinTimer = setTimeout(() => (pinned = false), ms)
}
function keepPinned() {
  const el = scroller.value
  if (pinned && el) el.scrollTop = el.scrollHeight
}
function unpin() {
  pinned = false
}
// When the chat gets shorter (the phone's keyboard opening), the newest message stays in view, as in Messenger.
let gap = 0 // how far from the bottom the member was before the size changed
let sizeObserver = null
const rememberGap = () => {
  const el = scroller.value
  if (el) gap = el.scrollHeight - el.scrollTop - el.clientHeight
}
function keepNewest() {
  const el = scroller.value
  if (el && gap < 160) el.scrollTop = el.scrollHeight
  rememberGap()
}
watch(scroller, (el, old) => {
  pinObserver?.disconnect()
  sizeObserver?.disconnect()
  old?.removeEventListener('load', keepPinned, true)
  old?.removeEventListener('scroll', rememberGap)
  if (!el) return
  pinObserver = new MutationObserver(keepPinned)
  pinObserver.observe(el, { childList: true, subtree: true, characterData: true })
  el.addEventListener('load', keepPinned, true) // images and videos inside the chat
  el.addEventListener('scroll', rememberGap, { passive: true })
  sizeObserver = new ResizeObserver(keepNewest)
  sizeObserver.observe(el)
})
onBeforeUnmount(() => {
  pinObserver?.disconnect()
  sizeObserver?.disconnect()
  clearTimeout(pinTimer)
})

function nearBottom() {
  const el = scroller.value
  return !el || el.scrollHeight - el.scrollTop - el.clientHeight < 160
}

/* ---------- Loading ---------- */

async function load() {
  error.value = ''
  loadedThread = null
  chat.value = null
  items.value = []
  typing.value = []
  replyTo.value = null
  stopWatching?.()
  stopWatching = null
  const current = latest()
  try {
    const [c, history] = await Promise.all([api.chat(props.threadId), api.chatMessages(props.threadId)])
    if (!alive || !current()) return
    chat.value = c
    emit('loaded', c)
    items.value = history.items
    hasMore.value = history.has_more
    loadedThread = props.threadId
    restoreUnsent()
    scrollToBottom()
    pinToBottom()
    markRead()
    const shared = takeShareDraft() // a link handed over by "Send in a message"
    if (shared) {
      draft.value = draft.value ? `${draft.value}\n${shared}` : shared
      nextTick(() => input.value?.focus())
    }
    stopWatching = watchChat(props.threadId, lastRealId, onPulse)
    nextTick(() => input.value?.focus())
  } catch (err) {
    if (alive && current()) error.value = err.message
  }
}

// Words and photos of messages that failed after this chat was closed. They go back oldest first.
let loadedThread = null
function restoreUnsent() {
  if (!alive || loadedThread !== props.threadId) return
  let tooMany = false
  for (const kept of takeUnsent(props.threadId).reverse()) {
    // It may have saved after all, with only the answer lost.
    if (kept.key && items.value.some((m) => m.client_key === kept.key)) kept.pics.forEach((p) => p.release())
    else tooMany = returnToBox(kept) || tooMany
  }
  if (tooMany) showToast(TOO_MANY_PHOTOS())
}
watch(() => messages.unsentVersion, restoreUnsent)

async function loadOlder() {
  if (!hasMore.value || loadingOlder.value) return
  loadingOlder.value = true
  const el = scroller.value
  const fromBottom = el.scrollHeight - el.scrollTop
  const thread = props.threadId
  try {
    const res = await api.chatMessages(thread, items.value.find((m) => typeof m.id === 'number')?.id)
    if (!alive || thread !== props.threadId) return
    items.value = [...res.items, ...items.value]
    hasMore.value = res.has_more
    nextTick(() => (el.scrollTop = el.scrollHeight - fromBottom)) // keep the reader's place
  } catch {
    // Scrolling back up tries again; no need to interrupt the chat.
  } finally {
    loadingOlder.value = false
  }
}

function onScroll() {
  if (scroller.value?.scrollTop < 80) loadOlder()
}

function onPulse(thread) {
  const stick = nearBottom()
  const known = new Set(items.value.map((m) => m.id))
  const fresh = thread.messages.filter((m) => !known.has(m.id))
  if (fresh.length) {
    // One of mine arriving while its send is still in flight replaces the pending bubble,
    // so a slow send (a busy host, mail going out in the same request) never shows it twice.
    // The same for a "Not sent" bubble: it saved, and only the answer was lost.
    for (const m of fresh) {
      if (!m.mine) continue
      const i = m.client_key ? items.value.findIndex((p) => p.outgoing?.key === m.client_key) : -1
      if (i >= 0) {
        items.value[i].outgoing.pics.forEach((p) => p.release())
        items.value.splice(i, 1)
      }
    }
    items.value.push(...fresh)
    if (stick) scrollToBottom(true)
    if (fresh.some((m) => !m.mine)) markRead()
  }
  typing.value = thread.typing
  for (const r of thread.reads) {
    const member = chat.value?.members.find((m) => m.id === r.user_id)
    if (member) member.last_read_id = r.last_read_id
  }
}

let readTimer = null
function markRead() {
  clearTimeout(readTimer)
  readTimer = setTimeout(async () => {
    if (document.hidden || !alive) return
    const res = await api.markRead(props.threadId, lastRealId()).catch(() => null)
    if (res && alive) emit('read', res.unread)
  }, 300)
}

// "Not sent" bubbles live only in this view, so leaving keeps their words for when the chat opens again.
// So do words that came back to the box from a failed send, and in a docked window anything typed: opening New
// message or another chat folds it without asking.
function keepFailed(thread) {
  for (const m of items.value) if (m.failed && m.outgoing) keepUnsent(m.outgoing.thread, m.outgoing)
  const content = draft.value.trim()
  if ((boxReturned || props.docked) && (content || photos.value.length)) {
    const pics = photos.value
    keepUnsent(thread, { thread, content, pics, reply: replyTo.value, key: sameAsReturned(content, pics) ? returned.key : undefined })
    draft.value = ''
    photos.value = []
    replyTo.value = null
  }
  returned = null
  boxReturned = false
}

watch(() => props.threadId, (_, left) => (keepFailed(left), load()))
load()
onBeforeUnmount(() => {
  alive = false
  keepFailed(props.threadId)
  clearTimeout(readTimer)
  stopWatching?.()
  stopWatching = null
})

/* ---------- Sending ---------- */

function onInput() {
  if (Date.now() - lastTyping > 3000) {
    lastTyping = Date.now()
    api.typing(props.threadId).catch(() => {})
  }
}

function pickPhotos(e) {
  for (const file of [...e.target.files].slice(0, 10 - photos.value.length)) {
    if (file.type.startsWith('image/')) photos.value.push(startAttachment(file))
  }
  e.target.value = ''
}

const showGifs = ref(false)
const popGifs = window.matchMedia('(min-width: 768px)').matches
function addGif(gif) {
  if (photos.value.length < 10) photos.value.push(startGif(gif))
  nextTick(() => input.value?.focus())
}

const MAX_MESSAGE = 4000 // the server keeps this many characters
const photoFailed = computed(() => photos.value.some((p) => p.status === 'error'))

async function send() {
  const typing = document.activeElement === input.value
  const content = draft.value.trim()
  // A photo that already failed is taken out; the rest still go (#135). It was marked in the box
  // as soon as it failed (#146), so no toast is needed now.
  const failed = photos.value.filter((p) => p.status === 'error')
  if (failed.length) {
    failed.forEach((p) => p.release())
    photos.value = photos.value.filter((p) => p.status !== 'error')
  }
  const pics = photos.value
  if (!content && !pics.length) return
  if (content.length > MAX_MESSAGE) return // words returned from a failed send can go past the box's limit; the note says so
  const reply = replyTo.value
  draft.value = ''
  photos.value = []
  replyTo.value = null
  showEmoji.value = false

  // Reactive, so "Not sent" shows as soon as the send fails, even offline when nothing else redraws.
  const temp = reactive({
    id: `tmp-${++tempId}`,
    user_id: cfg.user.id,
    mine: true,
    content: content || null,
    media: pics.map((p) => ({ url: p.previewUrl })),
    reply_to: reply ? { id: reply.id, user_id: reply.user_id, content: reply.content } : null,
    reactions: [],
    created_at: new Date().toISOString(),
    pending: true,
    // The key lets the server recognise a resend of a message it already saved.
    outgoing: { thread: props.threadId, content, pics, reply, key: sameAsReturned(content, pics) && returned.key ? returned.key : `${Date.now()}-${Math.random().toString(36).slice(2)}` },
  })
  returned = null
  boxReturned = false
  items.value.push(temp)
  scrollToBottom(true)
  if (typing) nextTick(() => input.value?.focus({ preventScroll: true })) // still typing: the keyboard stays
  deliver(temp)
}

// Waits for the photos, but no longer than the first one that fails: the message can't go without it.
const firstPhotoFailure = (pics) =>
  new Promise((done, fail) => {
    let left = pics.length
    if (!left) done()
    pics.forEach((p) => p.promise.then(() => (p.status === 'error' || !--left) && done(), fail))
  })

async function deliver(temp) {
  const { thread, content, pics, reply, key } = temp.outgoing
  try {
    await firstPhotoFailure(pics)
    if (pics.some((p) => p.status !== 'done')) throw new Error(t.__('A photo failed to upload.', 'membuild-community'))
    const saved = await api.sendMessage(
      thread, // the chat it was written in, even if another is open by now
      { content, media_ids: pics.map((p) => p.media.id), reply_to_id: reply?.id, client_key: key },
      timeLimit(30000), // a stalled connection never fails on its own
    )
    if (!saved?.id) throw new TypeError('no answer') // not JSON, such as a PHP notice printed before it
    if (chatClosed(temp)) return pics.forEach((p) => p.release())
    // The pulse may have delivered it already; keep exactly one copy.
    const i = items.value.indexOf(temp)
    if (items.value.some((m) => m.id === saved.id)) {
      if (i >= 0) items.value.splice(i, 1)
    } else if (i >= 0) {
      items.value.splice(i, 1, saved)
    } else {
      items.value.push(saved)
    }
    pics.forEach((p) => p.release()) // the saved photos show now, not the local previews
    pulseNow()
  } catch (err) {
    if (err.code === 'mbcom_photo_gone') pics.filter((p) => err.mediaIds?.includes(p.media?.id)).forEach((p) => (p.status = 'error'))
    if (pics.some((p) => p.status === 'error')) return backToComposer(temp, err)
    const noAnswer = err.code === 'no_answer' || err instanceof TypeError
    if (chatClosed(temp)) return keepForLater(temp.outgoing, noAnswer ? t.__('Not sent. Check your connection.', 'membuild-community') : notSent(err.message))
    temp.pending = false
    temp.failed = noAnswer ? t.__('Not sent. Check your connection.', 'membuild-community') : notSent(err.message)
    temp.canRetry = noAnswer || err.status >= 500 || err.status === 429
  }
}

// The member has moved on to another chat or page while this was sending.
const chatClosed = (temp) => !alive || props.threadId !== temp.outgoing.thread

function keepForLater(outgoing, why) {
  if (!outgoing.content && !outgoing.pics.length) return showToast(why)
  keepUnsent(outgoing.thread, outgoing)
  const back = outgoing.content ? t.__('Your words are back in the box for that chat.', 'membuild-community') : t.__('Your photos are back in the box for that chat.', 'membuild-community')
  showToast(`${why} ${back}`)
}

let returned = null
let boxReturned = false
// Only the very same words and photos are the same message.
const sameAsReturned = (content, pics) => returned?.content === content && returned.pics.length === pics.length && pics.every((p) => returned.pics.includes(p))
const MAX_PHOTOS = 10
const TOO_MANY_PHOTOS = () => t.__('A message holds up to 10 photos, so the newest were left out.', 'membuild-community')

// Words and photos back in the composer, ahead of whatever has been added since.
function returnToBox({ content, pics, reply, key }) {
  // Sent again unchanged, it keeps its key, so the server still knows it if the first try saved after all.
  returned = draft.value.trim() || photos.value.length ? null : { content: (content || '').trim(), key, pics: [...pics] }
  boxReturned ||= Boolean(content || pics.length)
  draft.value = [content, draft.value].filter(Boolean).join('\n')
  const back = [...pics, ...photos.value]
  back.slice(MAX_PHOTOS).forEach((p) => p.cancel())
  photos.value = back.slice(0, MAX_PHOTOS)
  replyTo.value ??= reply
  return back.length > MAX_PHOTOS
}

// A photo that failed to upload can't be resent: the words and the other photos go back in the composer,
// so only that photo has to be picked again.
function backToComposer(temp, err) {
  const { pics } = temp.outgoing
  const i = items.value.indexOf(temp)
  if (i >= 0) items.value.splice(i, 1)
  pics.filter((p) => p.status === 'error').forEach((p) => p.release())
  const left = { ...temp.outgoing, pics: pics.filter((p) => p.status !== 'error') }
  if (chatClosed(temp)) return keepForLater(left, err.message)
  const tooMany = returnToBox(left)
  showToast(tooMany ? `${err.message} ${TOO_MANY_PHOTOS()}` : err.message)
}

function tryAgain(temp) {
  temp.failed = null
  temp.canRetry = false
  temp.pending = true
  // It goes out now, so it moves to the end, where the other person will see it too.
  temp.created_at = new Date().toISOString()
  items.value.splice(items.value.indexOf(temp), 1)
  items.value.push(temp)
  scrollToBottom(true)
  deliver(temp)
}

// Send stays in place for a moment after it's pressed, so a double tap can't land on the like button.
const holdSend = ref(false)
let holdSendTimer
function sendPressed() {
  send()
  holdSend.value = true
  clearTimeout(holdSendTimer)
  holdSendTimer = setTimeout(() => (holdSend.value = false), 1000)
}
onBeforeUnmount(() => clearTimeout(holdSendTimer))

// A double tap on the like button sends one like. A second like a moment later still goes.
let lastLike = 0
function sendLike() {
  if (Date.now() - lastLike < 1000) return
  lastLike = Date.now()
  draft.value = '👍'
  send()
}

// Phones, like Messenger: the return key starts a new line, and Send sends.
const touch = window.matchMedia('(pointer: coarse)')
function onKey(e) {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && !touch.matches) {
    e.preventDefault()
    send()
  } else if (e.key === 'Escape' && replyTo.value) {
    replyTo.value = null
  }
}

function insertEmoji(e) {
  if (draft.value.length + e.length <= MAX_MESSAGE) draft.value += e
  nextTick(() => input.value?.focus())
}

/* ---------- Message actions ---------- */

// The picker floats above the page (see ReactionPicker), anchored to the message's bubble.
function openReactions(m, e) {
  closeMore({ focus: false })
  if (menuFor.value === m.id) return closeReactions()
  const bubble = e?.currentTarget?.closest('.bubble-row')?.querySelector('.bubble-wrap')
  reactAt.value = bubble ? { rect: bubble.getBoundingClientRect(), side: m.mine ? 'end' : 'start' } : null
  menuFor.value = reactAt.value ? m.id : null
}
function closeReactions() {
  menuFor.value = null
  reactAt.value = null
}

function openMore(m, e) {
  menuFor.value = null
  if (more.value && moreFor.value !== m.id) closeMore({ focus: false })
  moreFor.value = m.id
  setTimeout(() => toggleMore(e))
}

async function react(m, type) {
  closeReactions()
  const removing = m.my_reaction === type
  const before = { reactions: m.reactions, my_reaction: m.my_reaction }
  m.reactions = removing ? m.reactions.filter((r) => r.user_id !== cfg.user.id) : [...m.reactions.filter((r) => r.user_id !== cfg.user.id), { user_id: cfg.user.id, type }]
  m.my_reaction = removing ? null : type
  try {
    Object.assign(m, removing ? await api.unreactMessage(m.id) : await api.reactMessage(m.id, type))
  } catch {
    Object.assign(m, before)
  }
}

function startReply(m) {
  menuFor.value = null
  replyTo.value = m
  nextTick(() => input.value?.focus())
}

async function unsend(m) {
  menuFor.value = null
  closeMore()
  if (!(await askConfirm({ title: t.__('Unsend this message for everyone?', 'membuild-community'), text: t.__('It disappears from the chat for everyone in it.', 'membuild-community'), confirm: t.__('Unsend', 'membuild-community'), danger: true }))) return
  try {
    Object.assign(m, await api.unsend(m.id))
  } catch (err) {
    showToast(err.message)
  }
}

const reactionSummary = (m) => {
  const counts = {}
  for (const r of m.reactions) counts[r.type] = (counts[r.type] || 0) + 1
  return Object.entries(counts).sort((a, b) => b[1] - a[1])
}

/* ---------- Group ---------- */

// Rename turns the name in the header into a box with Save and Cancel (no browser pop-up).
const renaming = ref(null) // the name being typed, or null
const renameBox = ref(null)
const savingName = ref(false)
async function rename() {
  closeHeaderMenu()
  renaming.value = chat.value.title || ''
  await nextTick()
  renameBox.value?.focus()
  renameBox.value?.select()
}
async function saveName() {
  if (savingName.value) return
  savingName.value = true
  try {
    chat.value = await api.renameChat(props.threadId, renaming.value.trim())
    renaming.value = null
    emit('renamed', chat.value)
  } catch (err) {
    showToast(err.message)
  } finally {
    savingName.value = false
  }
}

// Blocked or unblocked from their profile while this chat is open (the chat box on computers).
watch(() => messages.blocksChanged, async () => {
  const id = props.threadId
  const c = await api.chat(id).catch(() => null)
  if (c && alive && id === props.threadId) chat.value = c
})

// Not offered where it would be refused: with or as an admin or moderator.
const canBlock = computed(() => !!chat.value?.can_block && !chat.value.blocked_by_me)
// Blocking from a one-on-one chat, as in Messenger: the chat stays readable, but nobody can add to it.
async function blockOther() {
  closeHeaderMenu()
  const person = others.value[0]
  if (!person || !(await askConfirm({ title: t.sprintf(/* translators: %s: member's name */ t.__('Block %s?', 'membuild-community'), person.name), text: t.__('You won’t see each other’s posts, comments or stories, and you can’t message each other. They aren’t told.', 'membuild-community'), confirm: t.__('Block', 'membuild-community'), danger: true }))) return
  try {
    await api.block(person.id)
    chat.value = { ...chat.value, blocked_by_me: true }
  } catch (err) {
    showToast(err.message)
  }
}

// Muted chats stay in the list, but send no emails and don't count towards the Messages badge.
async function toggleMute() {
  closeHeaderMenu()
  const on = !chat.value.muted
  try {
    const res = await api.muteChat(props.threadId, on)
    chat.value = { ...chat.value, muted: res.muted }
    messages.unread = res.unread
    emit('muted', res.muted)
    showToast(res.muted ? t.__('Chat muted. You won’t get emails about it.', 'membuild-community') : t.__('Chat unmuted.', 'membuild-community'), '', { icon: res.muted ? 'bellOff' : 'bell' })
  } catch (err) {
    showToast(err.message)
  }
}

async function leave() {
  closeHeaderMenu()
  if (!(await askConfirm({ title: t.__('Leave this group?', 'membuild-community'), text: t.__('You will stop getting its messages.', 'membuild-community'), confirm: t.__('Leave group', 'membuild-community'), danger: true }))) return
  try {
    await api.leaveChat(props.threadId)
    emit('left')
  } catch (err) {
    showToast(err.message)
  }
}

// "Mei, Tyler, Danica and you" under a group's name; a long group ends "and 12 more".
const groupNames = computed(() => {
  const first = others.value.map((u) => u.name.split(' ')[0])
  if (first.length > 4) return t.sprintf(/* translators: 1: three first names, 2: how many more people */ t.__('%1$s and %2$d more', 'membuild-community'), first.slice(0, 3).join(', ') + ', ' + t.__('you', 'membuild-community'), first.length - 3)
  return listNames([...first, t.__('you', 'membuild-community')])
})
const notSent = (reason) => t.sprintf(/* translators: %s: why the message wasn't sent */ t.__('Not sent · %s', 'membuild-community'), reason)
const typingLabel = (people) => t.sprintf(/* translators: %s: the names of the people typing */ t.__('%s typing', 'membuild-community'), listNames(people.map((u) => u.name)))
const replyingTo = (name) => t.sprintf(/* translators: %s: the name of the person being replied to */ t.__('Replying to %s', 'membuild-community'), name)
</script>

<template>
  <section class="chat" :class="{ docked }">
    <header v-if="docked" class="head" role="none">
      <template v-if="chat">
        <div :ref="headerMenuRoot" class="menu-wrap name-wrap">
          <button :ref="headerMenuTrigger" class="name-btn" aria-haspopup="menu" :aria-expanded="headerMenu" @click="toggleHeaderMenu">
            <span class="faces" :class="{ group: isGroup }">
              <Avatar v-for="u in others.slice(0, 2)" :key="u.id" :user="u" :size="isGroup ? 26 : 32" :online="!isGroup" />
              <Avatar v-if="gone" :size="32" decorative />
            </span>
            <strong>{{ title }}</strong>
            <Icon name="chevronDown" :size="16" />
          </button>
          <div v-if="headerMenu" :ref="headerMenuList" class="menu left" role="menu" @keydown="onHeaderMenuKey">
            <button role="menuitem" @click="closeHeaderMenu(); emit('expand')"><Icon name="expand" :size="20" /> {{ t.__('Open in Messages', 'membuild-community') }}</button>
            <template v-if="isGroup">
              <button role="menuitem" @click="rename"><Icon name="pencil" :size="20" /> {{ t.__('Rename group', 'membuild-community') }}</button>
              <button role="menuitem" @click="toggleMute"><Icon :name="chat.muted ? 'bell' : 'bellOff'" :size="20" /> {{ chat.muted ? t.__('Unmute this chat', 'membuild-community') : t.__('Mute this chat', 'membuild-community') }}</button>
              <hr class="sep" /><button role="menuitem" class="danger" @click="leave"><Icon name="logout" :size="20" /> {{ t.__('Leave group', 'membuild-community') }}</button>
            </template>
            <template v-else-if="others[0]">
              <RouterLink role="menuitem" :to="{ name: 'member', params: { id: others[0].id } }" @click="closeHeaderMenu"><Icon name="user" :size="20" /> {{ t.__('View profile', 'membuild-community') }}</RouterLink>
              <button role="menuitem" @click="toggleMute"><Icon :name="chat.muted ? 'bell' : 'bellOff'" :size="20" /> {{ chat.muted ? t.__('Unmute this chat', 'membuild-community') : t.__('Mute this chat', 'membuild-community') }}</button>
              <hr v-if="canBlock" class="sep" /><button v-if="canBlock" role="menuitem" class="danger" @click="blockOther"><Icon name="block" :size="20" /> {{ t.__('Block', 'membuild-community') }}</button>
            </template>
          </div>
        </div>
      </template>
      <span v-else class="who" />
      <button class="icon small" :aria-label="t.__('Minimize chat', 'membuild-community')" :title="t.__('Minimize chat', 'membuild-community')" @click="emit('minimize')"><Icon name="minus" :size="20" /></button>
      <button class="icon small" :aria-label="t.__('Close chat', 'membuild-community')" :title="t.__('Close chat', 'membuild-community')" @click="emit('close')"><Icon name="close" :size="20" /></button>
    </header>
    <div v-if="docked && renaming !== null" class="rename-dock">
      <form v-if="renaming !== null" class="rename" @submit.prevent="saveName" @keydown.esc.stop="renaming = null">
        <div class="rename-row">
          <input ref="renameBox" v-model="renaming" maxlength="80" :aria-label="t.__('Group name', 'membuild-community')" :placeholder="others.map((u) => u.name.split(' ')[0]).join(', ')" />
          <button type="submit" class="btn btn-lg btn-primary" :disabled="savingName">{{ t.__('Save', 'membuild-community') }}</button>
          <button type="button" class="btn btn-lg btn-ghost" @click="renaming = null">{{ t.__('Cancel', 'membuild-community') }}</button>
        </div>
        <small>{{ t.__('Everyone in the group sees the new name. Leave it empty to use the members’ names.', 'membuild-community') }}</small>
      </form>
    </div>
    <header v-if="!docked" class="head">
      <button class="icon back tap-44" :aria-label="t.__('Back to chats', 'membuild-community')" @click="emit('back')"><Icon name="chevronLeft" :size="22" /></button>
      <template v-if="chat">
        <span class="faces" :class="{ group: isGroup }">
          <Avatar v-for="u in others.slice(0, 2)" :key="u.id" :user="u" :size="isGroup ? 30 : 40" :online="!isGroup" />
          <Avatar v-if="gone" :size="40" decorative />
        </span>
        <form v-if="renaming !== null" class="rename" @submit.prevent="saveName" @keydown.esc.stop="renaming = null">
          <div class="rename-row">
            <input ref="renameBox" v-model="renaming" maxlength="80" :aria-label="t.__('Group name', 'membuild-community')" :placeholder="others.map((u) => u.name.split(' ')[0]).join(', ')" />
            <button type="submit" class="btn btn-lg btn-primary" :disabled="savingName">{{ t.__('Save', 'membuild-community') }}</button>
            <button type="button" class="btn btn-lg btn-ghost" @click="renaming = null">{{ t.__('Cancel', 'membuild-community') }}</button>
          </div>
          <small>{{ t.__('Everyone in the group sees the new name. Leave it empty to use the members’ names.', 'membuild-community') }}</small>
        </form>
        <div v-else class="who">
          <strong>{{ title }}</strong>
          <span v-if="isGroup">{{ groupNames }}</span>
          <span v-else-if="others[0] && activeLabel(others[0])" :class="{ now: isOnline(others[0]) }">{{ activeLabel(others[0]) }}</span>
          <span v-else-if="others[0]">{{ t.sprintf(t.__('Level %d', 'membuild-community'), others[0].level) }}</span>
        </div>
        <div v-if="renaming === null && (isGroup || others[0])" :ref="headerMenuRoot" class="menu-wrap">
          <button :ref="headerMenuTrigger" class="icon" :aria-label="t.__('Chat options', 'membuild-community')" aria-haspopup="menu" :aria-expanded="headerMenu" @click="toggleHeaderMenu"><Icon name="more" :size="22" /></button>
          <div v-if="headerMenu" :ref="headerMenuList" class="menu" role="menu" @keydown="onHeaderMenuKey">
            <template v-if="isGroup">
              <button role="menuitem" @click="rename"><Icon name="pencil" :size="20" /> {{ t.__('Rename group', 'membuild-community') }}</button>
              <button role="menuitem" @click="toggleMute"><Icon :name="chat.muted ? 'bell' : 'bellOff'" :size="20" /> {{ chat.muted ? t.__('Unmute this chat', 'membuild-community') : t.__('Mute this chat', 'membuild-community') }}</button>
              <hr class="sep" /><button role="menuitem" class="danger" @click="leave"><Icon name="logout" :size="20" /> {{ t.__('Leave group', 'membuild-community') }}</button>
            </template>
            <template v-else>
              <RouterLink role="menuitem" :to="{ name: 'member', params: { id: others[0].id } }" @click="closeHeaderMenu"><Icon name="user" :size="20" /> {{ t.__('View profile', 'membuild-community') }}</RouterLink>
              <button role="menuitem" @click="toggleMute"><Icon :name="chat.muted ? 'bell' : 'bellOff'" :size="20" /> {{ chat.muted ? t.__('Unmute this chat', 'membuild-community') : t.__('Mute this chat', 'membuild-community') }}</button>
              <hr v-if="canBlock" class="sep" /><button v-if="canBlock" role="menuitem" class="danger" @click="blockOther"><Icon name="block" :size="20" /> {{ t.__('Block', 'membuild-community') }}</button>
            </template>
          </div>
        </div>
      </template>
    </header>

    <div ref="scroller" class="scroll" @wheel.passive="unpin" @touchstart.passive="unpin" @mousedown="unpin" @keydown="unpin" @scroll.passive="onScroll" @click="menuFor = null">
      <p v-if="error" class="state">{{ error }}</p>
      <div v-else-if="!chat" class="state"><div class="spinner" role="status" :aria-label="t.__('Loading', 'membuild-community')" /></div>
      <template v-else>
        <div v-if="!hasMore" class="intro">
          <span class="faces big"><Avatar v-for="u in others.slice(0, 3)" :key="u.id" :user="u" :size="64" badge /><Avatar v-if="gone" :size="64" decorative /></span>
          <strong>{{ title }}</strong>
          <span>{{ isGroup ? t.__('Group chat', 'membuild-community') : gone ? t.__('This member has left the community.', 'membuild-community') : t.__('You’re both members of this community', 'membuild-community') }}</span>
        </div>
        <div v-else-if="loadingOlder" class="state small"><div class="spinner" role="status" :aria-label="t.__('Loading', 'membuild-community')" /></div>

        <template v-for="row in rows" :key="row.m.id">
          <div v-if="row.showTime" class="time">{{ stamp(row.m.created_at) }}</div>
          <div class="msg" :class="{ mine: row.m.mine, first: row.first, last: row.last, pending: row.m.pending }">
            <span class="side">
              <Avatar v-if="!row.m.mine && row.last" :user="userById[row.m.user_id]" :size="28" />
            </span>
            <div class="stack">
              <span v-if="isGroup && !row.m.mine && row.first" class="sender">{{ userById[row.m.user_id]?.name }}</span>

              <div v-if="row.m.reply_to" class="quoted">
                <span>{{ row.m.reply_to.user_id === cfg.user.id ? t.__('You', 'membuild-community') : userById[row.m.reply_to.user_id]?.name }}</span>
                {{ row.m.reply_to.content || t.__('Message unsent', 'membuild-community') }}
              </div>

              <div v-if="row.m.story" class="story-card">
                <span class="story-thumb" :style="row.m.story.thumb ? null : storyBg(row.m.story.background)">
                  <img v-if="row.m.story.thumb" :src="row.m.story.thumb" alt="" />
                  <small v-else :style="tileWords(row.m.story.text)">{{ row.m.story.text }}</small>
                </span>
                <span class="story-label">{{ row.m.mine ? t.__('You replied to their story', 'membuild-community') : t.__('Replied to your story', 'membuild-community') }}</span>
              </div>

              <div class="bubble-row">
                <div v-if="row.m.unsent" class="bubble unsent">{{ row.m.mine ? t.__('You unsent a message', 'membuild-community') : t.__('Message unsent', 'membuild-community') }}</div>
                <div v-else class="bubble-wrap">
                  <div v-if="row.m.media.length" class="photos" :class="[`n${Math.min(row.m.media.length, 3)}`, { gif: row.m.media.length === 1 && row.m.media[0].mp4 }]" :style="row.m.media.length === 1 && row.m.media[0].mp4 ? gifBox(row.m.media[0]) : null">
                    <a v-for="(p, i) in row.m.media" :key="i" :href="p.url" target="_blank" rel="noopener"><GifMedia v-if="p.mp4" :src="p.url" :mp4="p.mp4" :width="p.width || 0" :height="p.height || 0" /><img v-else :src="p.url" alt="" loading="lazy" /></a>
                  </div>
                  <!-- A link into this community shows as a preview card in place of the URL; any words around it follow in a bubble. -->
                  <SharedPost v-if="sharedIn(row.m.content)" :post="sharedIn(row.m.content).post" :comment="sharedIn(row.m.content).comment" class="card" @ready="(ok) => (row.m.sharedOk = ok)" />
                  <div v-if="textBesideCard(row.m)" class="bubble"><RichText :text="textBesideCard(row.m)" /></div>
                  <span v-if="row.m.reactions.length" class="reacts">
                    <span v-for="[type, n] in reactionSummary(row.m)" :key="type">{{ emojiFor(type) }}<b v-if="n > 1">{{ n }}</b></span>
                  </span>
                </div>

                <!-- Like Messenger: react, reply, and ⋮ (Unsend) on your own; the smiley sits nearest the bubble. -->
                <div v-if="!row.m.unsent && !row.m.pending && !row.m.failed" class="actions" :class="{ open: menuFor === row.m.id || moreFor === row.m.id }">
                  <button class="tap-44" :class="{ on: menuFor === row.m.id }" :aria-label="t.__('React', 'membuild-community')" :aria-expanded="menuFor === row.m.id" @click.stop="openReactions(row.m, $event)"><Icon name="smile" :size="17" /></button>
                  <button class="tap-44" :aria-label="t.__('Reply', 'membuild-community')" @click.stop="startReply(row.m)"><Icon name="share" :size="16" class="flip" /></button>
                  <span v-if="row.m.mine" :ref="(el) => moreFor === row.m.id && moreRoot(el)" class="more-wrap">
                    <button :ref="(el) => moreFor === row.m.id && moreTrigger(el)" class="tap-44" :class="{ on: more && moreFor === row.m.id }" :aria-label="t.__('More', 'membuild-community')" aria-haspopup="menu" :aria-expanded="more && moreFor === row.m.id" @click.stop="openMore(row.m, $event)"><Icon name="more" :size="18" class="vertical" /></button>
                    <span v-if="more && moreFor === row.m.id" :ref="moreList" class="more-menu card" role="menu" @click.stop @keydown="onMoreKey">
                      <button role="menuitem" @click="unsend(row.m)"><Icon name="trash" :size="16" /> {{ t.__('Unsend', 'membuild-community') }}</button>
                    </span>
                  </span>
                </div>
                <ReactionPicker v-if="menuFor === row.m.id && reactAt" :anchor="reactAt.rect" :side="reactAt.side" :current="row.m.my_reaction" @pick="(type) => react(row.m, type)" @close="closeReactions" />
              </div>

              <span v-if="row.m.failed" class="failed">
                {{ row.m.failed }}
                <button v-if="row.m.canRetry" type="button" class="try-again tap-44" @click="tryAgain(row.m)">{{ t.__('Try again', 'membuild-community') }}</button>
              </span>
              <span v-else-if="row.m.pending" class="status">{{ t.__('Sending…', 'membuild-community') }}</span>
              <span v-else-if="row.m.id === seenBy.id && seenBy.users.length" class="seen">
                <template v-if="isGroup">
                  <Avatar v-for="u in seenBy.users.slice(0, 5)" :key="u.id" :user="u" :size="14" />
                </template>
                <template v-else>{{ t.__('Seen', 'membuild-community') }}</template>
              </span>
            </div>
          </div>
        </template>

        <div v-if="typing.length" class="msg typing-row">
          <span class="side"><Avatar :user="typing[0]" :size="28" /></span>
          <div class="bubble typing" :aria-label="typingLabel(typing)"><i /><i /><i /></div>
        </div>
      </template>
    </div>

    <p v-if="chat && cfg.community.restriction" class="composer muted-note">{{ t.__("You're muted, so you can't send messages right now.", 'membuild-community') }}</p>
    <p v-else-if="chat && gone" class="composer muted-note">{{ t.__('This member has left the community, so you can’t reply.', 'membuild-community') }}</p>
    <p v-else-if="chat?.blocked_by_me" class="composer muted-note">{{ t.__('You blocked this person. Unblock them from their profile to message again.', 'membuild-community') }}</p>
    <form v-else-if="chat" class="composer" @submit.prevent="sendPressed">
      <div v-if="replyTo" class="replying">
        <div>
          <strong>{{ replyTo.mine ? t.__('Replying to yourself', 'membuild-community') : replyingTo(userById[replyTo.user_id]?.name) }}</strong>
          <span>{{ replyTo.content || t.__('Photo', 'membuild-community') }}</span>
        </div>
        <button type="button" class="tap-44" :aria-label="t.__('Cancel reply', 'membuild-community')" @click="replyTo = null"><Icon name="close" :size="16" /></button>
      </div>
      <div v-if="photos.length" class="pending-photos">
        <span v-for="(p, i) in photos" :key="p.key" class="pp" :class="{ failed: p.status === 'error' }">
          <img :src="p.previewUrl" alt="" />
          <i v-if="p.status === 'working'" :style="{ transform: `scaleX(${p.progress})` }" />
          <button type="button" :class="{ 'tap-44': p.status === 'error' }" :aria-label="t.__('Remove photo', 'membuild-community')" @click="p.cancel(); photos.splice(i, 1)"><Icon name="close" :size="p.status === 'error' ? 14 : 12" /></button>
        </span>
      </div>
      <!-- A photo that failed is marked as soon as it fails, not after Send (#146). One line, however many failed. -->
      <p v-if="photoFailed" class="error-text photo-failed" role="status">{{ t.__('A photo failed to upload.', 'membuild-community') }}</p>
      <p v-if="draft.length >= MAX_MESSAGE" class="limit-note" role="status">{{ t.sprintf(/* translators: %s: the number of characters, e.g. 4,000 */ t.__('You’ve reached the limit of %s characters.', 'membuild-community'), MAX_MESSAGE.toLocaleString()) }}</p>
      <div class="bar">
        <button type="button" class="icon tool" :aria-label="t.__('Add photo', 'membuild-community')" @click="photoInput.click()"><Icon name="image" :size="22" /></button>
        <input ref="photoInput" class="sr-only" type="file" tabindex="-1" aria-hidden="true" accept="image/*" multiple @change="pickPhotos" />
        <button v-if="giphyOn()" type="button" class="icon tool" :aria-label="t.__('Add a GIF', 'membuild-community')" data-pop-trigger @click="showGifs = !showGifs"><span class="gif-badge" aria-hidden="true"><b>GIF</b></span></button>
        <!-- Computers: a small box above the message bar (like Facebook); phones: the sheet. -->
        <GifPicker v-if="showGifs" :pop="popGifs" @pick="addGif" @close="showGifs = false" />
        <div class="field">
          <textarea ref="input" v-auto-grow v-model="draft" rows="1" :maxlength="MAX_MESSAGE" :placeholder="t.__('Aa', 'membuild-community')" :aria-label="t.__('Write a message', 'membuild-community')" @input="onInput" @keydown="onKey" />
          <div class="emoji-wrap">
            <button type="button" class="icon" :aria-label="t.__('Emoji', 'membuild-community')" :aria-expanded="showEmoji" @click="toggleEmoji">😊</button>
            <ReactionPicker v-if="showEmoji && emojiBtn" mode="emoji" side="center" :anchor="emojiBtn.getBoundingClientRect()" :ignore="emojiBtn" @pick="insertEmoji" @close="showEmoji = false" />
          </div>
        </div>
        <!-- Pressing Send keeps the typing where it was, so the phone's keyboard stays up for the next message. -->
        <button v-if="draft.trim() || photos.length || holdSend" type="submit" class="icon send" :aria-label="t.__('Send', 'membuild-community')" @pointerdown.prevent><Icon name="send" :size="22" /></button>
        <button v-else type="button" class="icon send like" :aria-label="t.__('Send a like', 'membuild-community')" @pointerdown.prevent @click="sendLike">👍</button>
      </div>
    </form>
  </section>
</template>

<style scoped>
/* "Active now" in green under the name (Settings › Features › Show who's online). */
.who .now {
  color: var(--ok-text);
  font-weight: 650;
}

.muted-note {
  margin: 0;
  text-align: center;
  color: var(--text-3);
  font-size: var(--fs-md);
}

/* Docked window: a compact header and tighter spacing. */
.docked .head {
  gap: 2px;
  padding: 6px 6px 6px 8px;
  box-shadow: var(--shadow-sm);
}

.name-wrap {
  flex: 1;
  min-width: 0;
}

.name-btn {
  display: flex;
  align-items: center;
  gap: 8px;
  max-width: 100%;
  padding: 4px 6px 4px 4px;
  border-radius: var(--radius-xs);
  color: var(--text);
}

.name-btn:hover {
  background: var(--surface-2);
}

.name-btn strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-size: var(--fs-base);
}

.icon.small {
  width: 32px;
  height: 32px;
}

.menu.left {
  left: 0;
  right: auto;
}

.docked .scroll {
  padding: 8px 8px 2px;
}

.chat {
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
  background: var(--surface);
}

.head {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 14px;
  border-bottom: 1px solid var(--border);
  flex: none;
}

.icon {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  color: var(--accent-text);
  flex: none;
}

.icon:hover {
  background: var(--surface-2);
}

.back {
  display: none;
}

.faces {
  display: flex;
  flex: none;
}

.faces.group :deep(.avatar-wrap + .avatar-wrap) {
  margin-left: -12px;
  box-shadow: 0 0 0 2px var(--surface);
  border-radius: 50%;
}

.rename {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.rename-row {
  display: flex;
  gap: 10px;
  align-items: center;
}

.rename input {
  flex: 1;
  min-width: 0;
  height: 52px;
  padding: 0 16px;
  border: 2px solid var(--accent-text);
  border-radius: var(--radius-md);
  background: var(--surface);
  font: inherit;
  font-size: var(--fs-xl);
}

.rename input:focus {
  outline: none;
  box-shadow: 0 0 0 3px var(--accent-soft);
}

.rename .btn {
  flex: none;
  border-radius: var(--radius-pill);
  padding: 0 24px;
}

.rename small {
  font-size: var(--fs-sm);
  color: var(--text-2);
}

.rename-dock {
  padding: 10px 12px;
  border-bottom: 1px solid var(--border);
}

.rename-dock .rename-row {
  flex-wrap: wrap;
}

.rename-dock input {
  flex-basis: 100%;
}

/* Phones: the box on its own line, Save and Cancel under it. */
@media (max-width: 600px) {
  .rename-row {
    flex-wrap: wrap;
  }

  .rename input {
    flex-basis: 100%;
  }

  .rename .btn {
    flex: 1;
  }
}

.who {
  display: flex;
  flex-direction: column;
  min-width: 0;
  line-height: 1.25;
  flex: 1;
}

.who strong {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.who span {
  font-size: var(--fs-xs);
  color: var(--text-3);
}

.menu-wrap {
  position: relative;
}

.menu {
  position: absolute;
  right: 0;
  top: 100%;
  z-index: 5;
  min-width: 170px;
  padding: 6px;
  border-radius: var(--radius-sm);
  background: var(--surface);
  border: 1px solid var(--border);
  box-shadow: var(--shadow-pop);
}

/* Like the chat menu on the canvas: an icon on every row, the red action under a line. */
.menu {
  min-width: 220px;
  padding: 8px;
  border-radius: var(--radius);
}

.menu [role='menuitem'] {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 48px;
  padding: 0 14px;
  border-radius: var(--radius-sm);
  color: var(--text);
  font: inherit;
  font-size: var(--fs-lg);
  font-weight: 600;
  text-align: left;
  text-decoration: none;
  white-space: nowrap;
}

.menu [role='menuitem'] :deep(svg) {
  flex: none;
}

.menu [role='menuitem']:hover,
.menu [role='menuitem']:focus-visible {
  background: var(--surface-2);
}

.menu .danger {
  color: var(--danger-text);
}

.sep {
  margin: 6px 4px;
  border: 0;
  border-top: 1px solid var(--border);
}

.danger {
  color: var(--danger-text);
}

.scroll {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding: 12px 12px 4px;
}

.state {
  display: grid;
  place-items: center;
  padding: 40px 0;
  color: var(--text-3);
}

.state.small {
  padding: 8px 0;
}

.spinner {
  width: 28px;
  height: 28px;
  border: 3px solid var(--border);
  border-top-color: var(--accent-text);
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.intro {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 24px 0 18px;
  text-align: center;
}

.intro strong {
  max-width: 100%;
  margin-top: 8px;
  font-size: var(--fs-2xl);
  overflow-wrap: anywhere; /* a long group name with no spaces wraps instead of running off both sides */
}

.intro span {
  color: var(--text-3);
  font-size: var(--fs-sm);
}

.faces.big :deep(.avatar-wrap + .avatar-wrap) {
  margin-left: -18px;
}

.time {
  margin: 14px 0 8px;
  text-align: center;
  font-size: var(--fs-xs);
  font-weight: 600;
  color: var(--text-3);
}

.msg {
  display: flex;
  align-items: flex-end;
  gap: 8px;
  margin-top: 2px;
}

.msg.first {
  margin-top: 8px;
}

.msg.mine {
  flex-direction: row-reverse;
}

.msg.pending {
  opacity: 0.7;
}

.side {
  width: 28px;
  flex: none;
}

.mine .side {
  display: none;
}

.stack {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  /* Room beside the bubble for its buttons (smiley and reply: 4 + 2 × 28, after the 36px avatar column),
     so they never run off a narrow screen or chat window. */
  max-width: min(80%, 560px, calc(100% - 96px));
  min-width: 0;
}

.mine .stack {
  align-items: flex-end;
  max-width: min(80%, 560px, calc(100% - 92px)); /* yours: smiley, reply and ⋮ (4 + 3 × 28) */
}

.sender {
  margin: 0 0 2px 12px;
  font-size: var(--fs-xs);
  color: var(--text-3);
}

.bubble-row {
  display: flex;
  align-items: center;
  gap: 4px;
}

.mine .bubble-row {
  flex-direction: row-reverse;
}

.bubble-wrap {
  position: relative;
  min-width: 0;
  display: flex;
  flex-direction: column;
  align-items: inherit;
  gap: 2px;
}

.mine .bubble-wrap {
  align-items: flex-end;
}

.bubble {
  padding: 8px 12px;
  border-radius: var(--radius-xl);
  background: var(--surface-2);
  font-size: var(--fs-base);
  line-height: 1.35;
  overflow-wrap: anywhere;
}

.card {
  margin-top: 4px;
}

.card + .bubble {
  margin-top: 4px;
}

.mine .bubble {
  background: var(--accent);
  color: var(--accent-ink);
}

.mine .bubble :deep(a) {
  color: inherit;
  text-decoration: underline;
}

/* Messenger-style corners: runs of bubbles from one person hug each other. */
.msg:not(.mine):not(.first) .bubble {
  border-top-left-radius: 6px;
}

.msg:not(.mine):not(.last) .bubble {
  border-bottom-left-radius: 6px;
}

.mine:not(.first) .bubble {
  border-top-right-radius: 6px;
}

.mine:not(.last) .bubble {
  border-bottom-right-radius: 6px;
}

.bubble.unsent {
  background: transparent;
  border: 1px solid var(--border);
  color: var(--text-3);
  font-style: italic;
}

.photos {
  display: grid;
  gap: 2px;
  border-radius: var(--radius-lg);
  overflow: hidden;
  max-width: 320px;
}

/* A lone GIF keeps the comment size (gifBox), not the photo width. */
.photos.gif {
  max-width: 100%;
}

.photos.n2 {
  grid-template-columns: 1fr 1fr;
}

.photos.n3 {
  grid-template-columns: 1fr 1fr 1fr;
}

.photos img {
  display: block;
  width: 100%;
  max-height: 320px;
  object-fit: cover;
}

.photos.n2 img,
.photos.n3 img {
  aspect-ratio: 1;
}

.reacts {
  position: relative;
  align-self: flex-end; /* on the bubble's bottom-right corner, as in Messenger */
  margin: -8px 6px 0 0;
  z-index: 1;
  display: inline-flex;
  gap: 2px;
  padding: 1px 6px;
  border-radius: var(--radius-pill);
  background: var(--surface);
  border: 1px solid var(--border);
  font-size: var(--fs-sm);
}

.reacts b {
  font-size: var(--fs-2xs);
  margin-left: 1px;
  color: var(--text-2);
}

/* Like Messenger, the buttons float in the empty space beside the bubble, so
   they never take width from the message itself. */
.actions {
  position: absolute;
  top: 50%;
  left: 100%;
  margin-left: 4px;
  transform: translateY(-50%);
  z-index: 2;
  display: flex;
  opacity: 0;
  transition: opacity 0.1s ease;
}

.bubble-row:hover .actions,
.actions:focus-within {
  opacity: 1;
}

/* Touch screens have no hover, so the actions stay visible there. */
@media (hover: none) {
  .actions {
    opacity: 1;
  }
}

.actions button {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  border-radius: 50%;
  color: var(--text-3);
}

.actions button:hover {
  background: var(--surface-2);
  color: var(--text);
}

.flip {
  transform: scaleX(-1);
}

.bubble-row {
  position: relative;
}

/* Yours: the smiley nearest the bubble, then reply, then ⋮. */
.mine .actions {
  flex-direction: row-reverse;
  left: auto;
  right: 100%;
  margin-left: 0;
  margin-right: 4px;
}

.actions.open {
  opacity: 1;
}

.actions button.on {
  background: var(--surface-2);
  color: var(--text);
}

.vertical {
  transform: rotate(90deg);
}

.more-wrap {
  position: relative;
}

.more-menu {
  position: absolute;
  bottom: calc(100% + 4px);
  right: 0;
  z-index: 6;
  padding: 4px;
  min-width: 140px;
}

.more-menu button {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  height: auto;
  padding: 8px 10px;
  border-radius: var(--radius-xs);
  color: var(--text);
  font-weight: 600;
  white-space: nowrap;
}

.mine .more-menu {
  right: auto;
  left: 0;
}

.quoted {
  margin-bottom: -10px;
  padding: 6px 12px 14px;
  border-radius: var(--radius);
  background: var(--surface-2);
  opacity: 0.7;
  font-size: var(--fs-sm);
  max-width: 100%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.quoted span {
  display: block;
  font-weight: 650;
  font-size: var(--fs-2xs);
}

.story-card {
  display: flex;
  flex-direction: column;
  align-items: inherit;
  gap: 4px;
  margin-bottom: 4px;
}

.story-thumb {
  display: grid;
  place-items: center;
  width: 96px;
  aspect-ratio: 9 / 16;
  border-radius: var(--radius-md);
  overflow: hidden;
  background: var(--player-surface);
}

.story-thumb img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.story-thumb small {
  max-width: 100%;
  padding: 6px;
  color: var(--on-color);
  font-size: calc(var(--fs-3xs) * var(--word, 1));
  font-weight: 700;
  text-align: center;
  overflow-wrap: anywhere;
}

.story-label {
  font-size: var(--fs-xs);
  color: var(--text-3);
}

.status,
.failed,
.seen {
  margin-top: 3px;
  font-size: var(--fs-2xs);
  color: var(--text-3);
}

.failed {
  color: var(--danger-text);
}

.try-again {
  padding: 0;
  border: 0;
  background: none;
  color: inherit;
  font: inherit;
  font-weight: 600;
  text-decoration: underline;
  cursor: pointer;
}

.seen {
  display: flex;
  gap: 2px;
}

.typing {
  display: flex;
  gap: 4px;
  padding: 12px 14px;
}

.typing i {
  width: 7px;
  height: 7px;
  border-radius: 50%;
  background: var(--text-3);
  animation: dot 1.2s infinite ease-in-out;
}

.typing i:nth-child(2) {
  animation-delay: 0.15s;
}

.typing i:nth-child(3) {
  animation-delay: 0.3s;
}

@keyframes dot {
  0%,
  60%,
  100% {
    transform: translateY(0);
    opacity: 0.5;
  }
  30% {
    transform: translateY(-4px);
    opacity: 1;
  }
}

.composer {
  position: relative; /* the GIF box pops up from here */
  flex: none;
  padding: 8px 10px 10px;
  border-top: 1px solid var(--border);
}

.replying {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 8px 8px;
  font-size: var(--fs-sm);
}

.replying div {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
}

.replying span {
  color: var(--text-3);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.replying button {
  color: var(--text-3);
}

.limit-note {
  margin: 0;
  padding: 0 4px 6px;
  font-size: var(--fs-2xs);
  color: var(--text-3);
}

.pending-photos {
  display: flex;
  gap: 6px;
  /* 8px more room above and right, taken back with the margin, so a failed photo's 44px
     tap area on its x isn't cut off by the scrolling row (#146). */
  margin-top: -8px;
  padding: 8px 8px 8px 4px;
  overflow-x: auto;
}

.pp {
  position: relative;
  flex: none;
  width: 64px;
  height: 64px;
  border-radius: var(--radius-sm);
  overflow: hidden;
}

.pp img {
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.pp i {
  position: absolute;
  inset: auto 0 0;
  height: 3px;
  background: var(--accent);
  transform-origin: left;
}

/* A photo that failed to upload (#146): red outline, dimmed, a bigger red x. Not clipped,
   so the x keeps its 44px tap area. */
.pp.failed {
  overflow: visible;
  outline: 2px solid var(--danger-text);
  outline-offset: -2px;
}

.pp.failed img {
  border-radius: inherit;
  opacity: 0.55;
}

.pp.failed button {
  width: 24px;
  height: 24px;
  background: var(--danger-strong);
}

.photo-failed {
  padding: 0 4px 8px;
  font-size: var(--fs-md);
}

.pp button {
  position: absolute;
  top: 3px;
  right: 3px;
  display: grid;
  place-items: center;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--scrim) 60%, transparent);
  color: var(--on-color);
}

.bar {
  display: flex;
  align-items: flex-end;
  gap: 4px;
}

.field {
  flex: 1;
  display: flex;
  align-items: flex-end;
  border-radius: var(--radius-xl);
  background: var(--surface-2);
  padding-left: 14px;
}

.field textarea {
  flex: 1;
  min-width: 0;
  overflow-wrap: anywhere; /* a long link wraps instead of pushing the page sideways */
  border: 0;
  resize: none;
  background: transparent;
  min-height: 38px;
  max-height: 140px;
  padding: 9px 0;
  field-sizing: content;
}

.field textarea:focus {
  outline: none;
}

/* The textarea has no box of its own, so the rounded field shows focus. */
.field:focus-within {
  box-shadow: 0 0 0 1.5px var(--accent);
}

.emoji-wrap {
  position: relative;
}

.emoji-wrap .icon {
  font-size: var(--fs-3xl);
}

.emoji-pop {
  position: absolute;
  right: 0;
  bottom: calc(100% + 6px);
  z-index: 10;
}

.send.like {
  font-size: var(--fs-4xl);
}

@media (max-width: 767px) {
  /* 13px: the smallest text on a phone (times, Seen, Sending…). */
  .time,
  .status,
  .failed,
  .seen {
    font-size: var(--fs-sm);
  }

  .back {
    display: grid;
  }

  .actions {
    opacity: 1;
  }

  /* Room to tap (#98): Chat options, Add photo, Add a GIF, Emoji, Send and Send a like are
     44px buttons, edge to edge in the message bar so a tap never falls into a gap. Icons keep
     their size. Back already has a 44px tap area. */
  .icon:not(.back, .small) {
    width: 44px;
    height: 44px;
  }

  .bar {
    gap: 0;
  }

  .field textarea {
    min-height: 44px;
    padding: 10px 0;
  }
}
</style>
