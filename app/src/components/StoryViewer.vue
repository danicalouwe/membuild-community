<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { askConfirm } from '../lib/confirm.js'
import { answered, api } from '../api.js'
import { stories, markSeen, removeStory } from '../stores/stories.js'
import { timeAgo } from '../lib/time.js'
import { storyBg } from '../lib/postStyle.js'
import { showToast } from '../lib/toast.js'
import { REACTIONS } from '../lib/reactions.js'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import ReactionBadge from './ReactionBadge.vue'
import { t } from '../lib/i18n.js'
import { isTopLayer, pushLayer } from '../lib/layers.js'
import { onTabbedButton } from '../lib/tabbed.js'
import { chooseSound, soundChoice, storyPlayer } from '../lib/sound.js'

/**
 * Full-screen story viewer. Tap right = next, tap left = previous, hold = pause.
 * Runs through each person's stories, then moves on to the next person.
 */
const props = defineProps({ startGroup: { type: Number, default: 0 } })
const emit = defineEmits(['close'])

const gi = ref(props.startGroup)
const si = ref(0)
const paused = ref(false)
const ready = ref(false)
// Muted when the member turned sound off, or when the browser refused sound this time (the first tap
// anywhere in the viewer turns it back on, since a tap is allowed to start sound).
const refused = ref(false)
const muted = computed(() => soundChoice.value === 'off' || refused.value)
const showViewers = ref(false)
const viewers = ref(null)
const viewersError = ref('') // why the list couldn't load
const burst = ref(null)
const menu = ref(false)
const bars = [] // progress bar elements, written directly each frame (not reactive)
const replyText = ref('')
const replyBox = ref(null)
const replying = ref(false) // the reply box has focus: pause until it's sent or left
const sent = ref(false)
const video = ref(storyPlayer()) // the shared story player, see lib/sound.js (ready before the first render places it)

const group = computed(() => stories.groups[gi.value])
const story = computed(() => group.value?.stories[si.value])
const isVideo = computed(() => story.value?.kind === 'video')
const duration = computed(() => (story.value?.duration || 5) * 1000)

let raf = 0
let lastTs = 0
let elapsed = 0
let holdTimer = null
let holding = false

/* ---------- Navigation ---------- */

function firstUnseen(g) {
  const i = g.stories.findIndex((s) => !s.seen)
  return i === -1 ? 0 : i
}

let startedFor = null // the story whose video was already asked to play
const drafts = new Map() // story id → a reply written to it and not sent
let movingCursor = false
let boxFor = null // the story the words in the reply box were written to

function show(g, s) {
  startedFor = null
  gi.value = g
  si.value = s
  const id = story.value?.id
  if (id !== boxFor) {
    // A reply stays with the story it was written to: the next one, often someone else's, starts with an
    // empty box and plays. Going back finds the words again, and the story plays until the box is used.
    const held = !replying.value && !!replyBox.value && document.activeElement === replyBox.value
    drafts.set(boxFor, replyText.value)
    replyText.value = drafts.get(id) || ''
    replying.value = false
    boxFor = id
    // The cursor was still in the box after a reply was sent: it goes along to the new story's box.
    if (held) {
      nextTick(() => {
        movingCursor = true
        replyBox.value?.focus({ preventScroll: true })
        movingCursor = false
      })
    }
  }
  elapsed = 0
  ready.value = story.value?.kind === 'text'
  paintProgress(0)
  if (menu.value) paused.value = false // the story waited for its ⋯ menu, which closes here
  menu.value = false
  showViewers.value = false // the Seen by list was the last story's (an arrow key moves on with it open)
  if (story.value) markSeen(group.value, story.value)
  preloadNext()
  const v = video.value
  if (story.value?.kind !== 'video') return v?.pause()
  // The same <video> plays every story, so an iPhone that allowed sound once keeps allowing it.
  v.poster = story.value.poster || ''
  if (v.getAttribute('src') !== story.value.url) v.src = story.value.url
  else v.currentTime = 0
  // iPhones don't load a video until something asks it to play, so waiting for "can play" waits
  // forever there: ask straight away (the spinner stays until it really plays). Right away, not after
  // the screen updates, so a tap to the next story still counts as a tap for sound.
  startVideo()
}

// Puts the shared player where the story's video goes, with this component's styles.
function placeVideo(slot) {
  const v = video.value
  if (!slot || !v || v.parentNode === slot) return
  for (const a of slot.attributes) if (a.name.startsWith('data-v-')) v.setAttribute(a.name, '')
  v.className = 'photo'
  slot.appendChild(v)
}

// A tap anywhere in the viewer brings back sound the browser refused (taps are allowed to start sound).
function soundFromTap() {
  if (!refused.value || soundChoice.value === 'off') return
  refused.value = false
  if (video.value && isVideo.value) video.value.muted = false
}

function next() {
  if (!group.value) return emit('close')
  if (si.value < group.value.stories.length - 1) show(gi.value, si.value + 1)
  else if (gi.value < stories.groups.length - 1) show(gi.value + 1, firstUnseen(stories.groups[gi.value + 1]))
  else emit('close')
}

function prev() {
  if (si.value > 0) show(gi.value, si.value - 1)
  else if (gi.value > 0) show(gi.value - 1, stories.groups[gi.value - 1].stories.length - 1)
  else show(gi.value, 0) // restart the first story
}

function nextGroup(delta) {
  const target = gi.value + delta
  if (target < 0) return
  if (target >= stories.groups.length) return emit('close')
  show(target, delta > 0 ? firstUnseen(stories.groups[target]) : 0)
}

function preloadNext() {
  const g = group.value
  const upcoming = g?.stories[si.value + 1] || stories.groups[gi.value + 1]?.stories[0]
  if (upcoming?.kind === 'photo' && upcoming.url) new Image().src = upcoming.url
  if (upcoming?.kind === 'video' && upcoming.poster) new Image().src = upcoming.poster
}

/* ---------- Timing ---------- */

// The current bar is written directly each frame, so progress is smooth
// without re-rendering Vue 60 times a second.
function paintProgress(p) {
  const el = bars[si.value]
  if (el) el.style.transform = `scaleX(${Math.min(1, p)})`
}

function tick(ts) {
  const dt = lastTs ? ts - lastTs : 0
  lastTs = ts
  const running = !paused.value && ready.value && !showViewers.value && !replying.value && !document.hidden
  if (story.value && running) {
    if (isVideo.value && video.value?.duration) {
      paintProgress(video.value.currentTime / Math.min(video.value.duration, story.value.duration || video.value.duration))
    } else if (!isVideo.value) {
      elapsed += dt
      paintProgress(elapsed / duration.value)
      if (elapsed >= duration.value) next()
    }
  }
  raf = requestAnimationFrame(tick)
}

watch([paused, showViewers, ready, replying], () => {
  const v = video.value
  if (!v || !isVideo.value) return
  if (paused.value || showViewers.value || replying.value) {
    v.pause()
    if (!ready.value) startedFor = null // stopped before it began, so it has to be asked to play again (#247)
  } else if (ready.value) v.play().catch(() => {})
  else startVideo()
})

function startVideo() {
  const v = video.value
  // Only for a video story: the shared player may still finish loading after a move to a photo.
  if (!v || !isVideo.value || startedFor === story.value.id) return
  const id = story.value.id
  startedFor = id
  const still = () => startedFor === id && story.value?.id === id // not moved on to another story meanwhile
  v.muted = muted.value
  v.play()
    .then(() => still() && (ready.value = true))
    .catch((err) => {
      // Only a refusal of sound counts: a play cut short by moving to the next story isn't one.
      if (!still() || err?.name !== 'NotAllowedError') return
      // Sound was refused: play muted, which is always allowed. The member's choice stays as it was.
      refused.value = true
      v.muted = true
      v.play().then(() => still() && (ready.value = true)).catch(() => {})
    })
}

function onVideoTime() {
  const v = video.value
  if (v && story.value && v.currentTime >= Math.min(v.duration || Infinity, story.value.duration || Infinity) - 0.05) next()
}

/* ---------- Gestures ---------- */

function onPointerDown() {
  holding = false
  holdTimer = setTimeout(() => {
    holding = true
    paused.value = true
  }, 200)
}

function onPointerUp(e) {
  clearTimeout(holdTimer)
  if (holding) {
    holding = false
    paused.value = false
    return
  }
  const rect = e.currentTarget.getBoundingClientRect()
  if (e.clientX - rect.left < rect.width * 0.3) prev()
  else next()
}

// A modal layer: Escape (closes the Seen by list first, then the viewer) and Tab staying inside
// come from layers.js. Focus moves in on open and goes back to what opened it on close.
const panel = ref(null)
const layer = { root: () => panel.value, close: () => (showViewers.value ? (showViewers.value = false) : emit('close')), trap: true }
let removeLayer = null
let opener = null

function onKey(e) {
  if (!isTopLayer(layer)) return // a dialog or menu on top handles its own keys
  // Typing a reply: arrows and space belong to the text box. The box can keep the keyboard after a reply
  // is sent, when "replying" is already off, so the box itself is checked too.
  if (replying.value || (e.target instanceof Element && e.target.closest('input, textarea'))) return
  if (e.key === 'ArrowRight') next()
  else if (e.key === 'ArrowLeft') prev()
  else if (e.key === ' ') {
    // Space presses the button someone walked to with Tab (Close stories, a reaction, Next person)
    // instead of pausing. After a click on a button, Space still pauses.
    if (onTabbedButton(e.target)) return
    e.preventDefault()
    paused.value = !paused.value
  }
}

/* ---------- Actions ---------- */

const reactions = new Map() // story id → { saved: the reaction the server has, at: which try saved it, waiting, tries }
async function react(type) {
  const s = story.value
  if (!reactions.has(s.id)) reactions.set(s.id, { saved: s.my_reaction, at: 0, waiting: 0, tries: 0 })
  const r = reactions.get(s.id)
  const n = ++r.tries
  r.waiting++
  s.my_reaction = type
  burst.value = { type, key: Date.now() }
  setTimeout(() => (burst.value = null), 900)
  navigator.vibrate?.(8)
  let ok = true
  await api.reactStory(s.id, type).catch(() => (ok = false))
  if (ok && n > r.at) Object.assign(r, { saved: type, at: n })
  if (!--r.waiting) s.my_reaction = r.saved // quick taps: once all have answered, what the server has
  if (!ok && n === r.tries) showToast(t.__('Your reaction couldn’t be sent.', 'membuild-community'))
}

// Not v-model: it waits while a phone's keyboard is still composing a word, and would then write the words
// into the next story's box. Each story has its own box (its key), which says which story it belongs to.
function typed(e) {
  const id = Number(e.target.dataset.story)
  if (id !== story.value?.id) return drafts.set(id, e.target.value)
  replyText.value = e.target.value
  replying.value = true
}
function leftBox(e) {
  if (Number(e.target.dataset.story) === story.value?.id) replying.value = !!replyText.value.trim()
}

/** A private reply goes to the story's author in Messages, with a thumbnail of the story. */
async function sendReply() {
  const text = replyText.value.trim()
  if (!text) return
  const s = story.value
  replyText.value = ''
  replying.value = false
  sent.value = true
  const hide = setTimeout(() => (sent.value = false), 1800)
  api.storyReply(s.id, text).catch(() => {
    // Not sent: "Sent ✓" goes, and the words are back in the box, unless the member has moved on or typed again.
    clearTimeout(hide)
    sent.value = false
    if (story.value?.id === s.id && !replyText.value) {
      replyText.value = text
      replying.value = true // the story waits, as it does while a reply is being typed
      nextTick(() => replyBox.value?.focus()) // back in the box, so leaving it lets the story play on
    } else if (story.value?.id !== s.id && !drafts.get(s.id)) drafts.set(s.id, text) // there when they go back
    showToast(t.__('Your reply could not be sent.', 'membuild-community'))
  })
}

async function openViewers() {
  showViewers.value = true
  viewers.value = null
  viewersError.value = ''
  const id = story.value.id
  try {
    const res = answered(await api.storyViewers(id))
    if (story.value?.id === id) viewers.value = res
  } catch (err) {
    if (story.value?.id === id) viewersError.value = err.message
  }
}

async function remove() {
  menu.value = false
  paused.value = true
  const yes = await askConfirm({
    title: t.__('Delete this story?', 'membuild-community'),
    text: t.__('It disappears now instead of after 24 hours. Replies people sent you stay in your messages.', 'membuild-community'),
    confirm: t.__('Delete story', 'membuild-community'),
    danger: true,
  })
  paused.value = false
  if (!yes) return
  const g = group.value
  const s = story.value
  const wasLast = g.stories.length === 1
  removeStory(g, s)
  if (wasLast) {
    if (!stories.groups.length || gi.value >= stories.groups.length) return emit('close')
    show(gi.value, firstUnseen(stories.groups[gi.value]))
  } else show(gi.value, Math.min(si.value, g.stories.length - 1))
}

const playerEvents = { canplay: () => startVideo(), timeupdate: () => isVideo.value && onVideoTime(), ended: () => isVideo.value && next() }

onMounted(() => {
  for (const [name, fn] of Object.entries(playerEvents)) video.value.addEventListener(name, fn)
  show(gi.value, group.value ? firstUnseen(group.value) : 0)
  raf = requestAnimationFrame(tick)
  opener = document.activeElement
  removeLayer = pushLayer(layer)
  window.addEventListener('keydown', onKey)
  document.documentElement.style.overflow = 'hidden'
  nextTick(() => panel.value?.focus({ preventScroll: true }))
})
onBeforeUnmount(() => {
  const v = video.value
  if (v) {
    for (const [name, fn] of Object.entries(playerEvents)) v.removeEventListener(name, fn)
    v.pause()
    v.remove()
    v.removeAttribute('src') // stops the download; the player itself is kept for next time
    v.removeAttribute('poster')
    v.load()
  }
  cancelAnimationFrame(raf)
  clearTimeout(holdTimer)
  window.removeEventListener('keydown', onKey)
  removeLayer?.()
  document.documentElement.style.overflow = ''
  if (opener?.isConnected) opener.focus({ preventScroll: true })
})
const storyLabel = (name) => t.sprintf(/* translators: %s: the name of the person who posted the story */ t.__('%s\'s story', 'membuild-community'), name)
const seenBy = (n) => t.sprintf(/* translators: %d: number of people who saw the story */ t.__('Seen by %d', 'membuild-community'), n)
// "2h ago" in the Seen by list ("now" stays as it is).
function seenAt(iso) {
  const ago = timeAgo(iso)
  return Date.now() - new Date(iso).getTime() < 60000 ? ago : t.sprintf(/* translators: %s: a short time, e.g. 2h */ t.__('%s ago', 'membuild-community'), ago)
}
const firstName = (u) => (u?.name || '').split(' ')[0]
function setSound(on) {
  chooseSound(on)
  refused.value = false
  if (video.value) video.value.muted = !on
}
</script>

<template>
  <Teleport to="body">
    <div ref="panel" class="viewer" role="dialog" @pointerup.capture="soundFromTap" aria-modal="true" tabindex="-1" :aria-label="storyLabel(group?.author.name)">
      <button class="close-x" :aria-label="t.__('Close stories', 'membuild-community')" @click="emit('close')"><Icon name="close" :size="26" /></button>
      <button v-if="gi > 0" class="side left" :aria-label="t.__('Previous person', 'membuild-community')" @click="nextGroup(-1)"><Icon name="chevronLeft" :size="28" /></button>
      <button v-if="gi < stories.groups.length - 1" class="side right" :aria-label="t.__('Next person', 'membuild-community')" @click="nextGroup(1)"><Icon name="chevronRight" :size="28" /></button>

      <div v-if="story" class="frame">
        <!-- Media -->
        <div class="media" :style="story.kind === 'text' ? storyBg(story.background) : null">
          <template v-if="story.kind === 'photo'">
            <img class="blur" :src="story.url" alt="" aria-hidden="true" />
            <img :key="story.id" class="photo" :src="story.url" alt="" @load="ready = true" @error="ready = true" />
          </template>
          <template v-else-if="story.kind === 'video'">
            <img v-if="story.poster" class="blur" :src="story.poster" alt="" aria-hidden="true" />
            <div :ref="placeVideo" class="video-slot" />
          </template>
          <p v-if="story.kind === 'text'" class="text-story">{{ story.text }}</p>
          <p v-else-if="story.text" class="caption" :class="{ mine: group.is_me }">{{ story.text }}</p>
        </div>

        <!-- Tap zones: left 30% previous, the rest next; hold anywhere to pause -->
        <div class="tap" @pointerdown="onPointerDown" @pointerup="onPointerUp" @pointercancel="paused = false" @contextmenu.prevent />

        <!-- Top: progress, author, controls -->
        <div class="top">
          <div class="bars">
            <span v-for="(s, i) in group.stories" :key="s.id" class="bar">
              <i :ref="(el) => (bars[i] = el)" :style="{ transform: i < si ? 'scaleX(1)' : 'scaleX(0)' }" />
            </span>
          </div>
          <div class="head">
            <Avatar :user="group.author" :size="38" />
            <strong>{{ group.is_me ? t.__('Your story', 'membuild-community') : group.author.name }}</strong>
            <span class="time">{{ timeAgo(story.created_at) }}</span>
            <div class="controls">
              <button :aria-label="paused ? t.__('Play', 'membuild-community') : t.__('Pause', 'membuild-community')" @click="paused = !paused">
                <Icon :name="paused ? 'play' : 'pause'" :size="22" />
              </button>
              <button v-if="isVideo" :aria-label="muted ? t.__('Turn sound on', 'membuild-community') : t.__('Mute', 'membuild-community')" @click="setSound(muted)">
                <Icon :name="muted ? 'mute' : 'volume'" :size="22" />
              </button>
              <div v-if="group.is_me" class="menu-wrap">
                <button :aria-label="t.__('Story options', 'membuild-community')" @click="menu = !menu; paused = menu"><Icon name="more" :size="22" /></button>
                <div v-if="menu" class="menu"><button @click="remove"><Icon name="trash" :size="18" /> {{ t.__('Delete story', 'membuild-community') }}</button></div>
              </div>
              <button class="phone-close" :aria-label="t.__('Close stories', 'membuild-community')" @click="emit('close')"><Icon name="close" :size="22" /></button>
            </div>
          </div>
          <button v-if="isVideo && muted && ready" class="sound-pill" @click="setSound(true)"><Icon name="mute" :size="18" /> {{ t.__('Tap for sound', 'membuild-community') }}</button>
        </div>

        <div v-if="!ready" class="spinner" role="status" :aria-label="t.__('Loading', 'membuild-community')" />
        <span v-if="burst" :key="burst.key" class="burst"><ReactionBadge :type="burst.type" :size="88" /></span>

        <!-- Bottom: viewers for your own story, quick reactions for others -->
        <div class="bottom">
          <button v-if="group.is_me" class="seen-bar" @click="openViewers">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z" /><circle cx="12" cy="12" r="3" /></svg>
            <span v-if="story.seen_faces?.length" class="faces"><Avatar v-for="u in story.seen_faces" :key="u.id" :user="u" :size="28" /></span>
            <strong>{{ story.views_count ? seenBy(story.views_count) : t.__('No one has seen it yet', 'membuild-community') }}</strong>
            <Icon name="chevronRight" :size="18" class="chev" />
          </button>
          <div v-else class="others">
            <form class="reply" @submit.prevent="sendReply">
              <input
                :key="story.id"
                ref="replyBox"
                :value="replyText"
                :data-story="story.id"
                maxlength="1000"
                :placeholder="t.sprintf(t.__('Reply to %s…', 'membuild-community'), group.author.name.split(' ')[0])"
                :aria-label="t.__('Reply privately', 'membuild-community')"
                @focus="replying = !movingCursor"
                @input="typed"
                @blur="leftBox"
              />
              <button v-if="replyText.trim()" type="submit" :aria-label="t.__('Send reply', 'membuild-community')"><Icon name="send" :size="20" /></button>
            </form>
            <span class="only" :class="{ sent }" aria-live="polite">{{ sent ? t.__('Sent ✓', 'membuild-community') : t.sprintf(/* translators: %s: a first name */ t.__('Only %s sees your reply.', 'membuild-community'), firstName(group.author)) }}</span>
            <div class="quick" role="group" :aria-label="t.__('React to story', 'membuild-community')">
              <button v-for="r in REACTIONS" :key="r.type" :class="{ on: story.my_reaction === r.type }" :aria-pressed="story.my_reaction === r.type" :aria-label="r.label" @click="react(r.type)">
                <ReactionBadge :type="r.type" :size="30" />
              </button>
            </div>
          </div>
        </div>

      </div>

      <!-- Seen by: who saw your story, when, and how they reacted. A card beside the story; a sheet on phones. -->
      <Transition name="sheet">
        <div v-if="showViewers" class="sheet-backdrop" @click.self="showViewers = false">
          <div class="sheet" role="dialog" :aria-label="viewers ? seenBy(viewers.count) : t.__('Seen by', 'membuild-community')">
            <header role="none">
              <strong>{{ viewers ? seenBy(viewers.count) : t.__('Seen by', 'membuild-community') }}</strong>
              <button :aria-label="t.__('Close', 'membuild-community')" @click="showViewers = false"><Icon name="close" :size="20" /></button>
            </header>
            <p class="sheet-note">{{ t.__('Only you can see this list.', 'membuild-community') }}</p>
            <ul class="seen-list">
              <template v-if="!viewers && !viewersError">
                <li v-for="n in 4" :key="`sk${n}`" class="viewer-row"><span class="skeleton" style="width: 44px; height: 44px; border-radius: 50%" /><span style="flex: 1"><span class="skeleton" style="display: block; width: 50%; height: 15px" /><span class="skeleton" style="display: block; width: 30%; height: 12px; margin-top: 6px" /></span></li>
              </template>
              <li v-for="v in viewers?.items || []" :key="v.user.id" class="viewer-row">
                <Avatar :user="v.user" :size="44" />
                <span class="v-who"><strong>{{ v.user.name }}</strong><small>{{ seenAt(v.viewed_at) }}</small></span>
                <ReactionBadge v-if="v.reaction" :type="v.reaction" :size="26" />
              </li>
            </ul>
            <p v-if="viewersError || (viewers && !viewers.items.length)" class="sheet-empty">{{ viewersError || t.__('No one has seen it yet.', 'membuild-community') }}</p>
          </div>
        </div>
      </Transition>
    </div>
  </Teleport>
</template>

<style scoped>
.viewer {
  position: fixed;
  inset: 0;
  z-index: 100;
  display: grid;
  place-items: center;
  background: var(--player-bg);
  color: var(--on-color);
  user-select: none;
  -webkit-user-select: none;
}

.frame {
  position: relative;
  height: min(100dvh - 32px, 920px);
  aspect-ratio: 9 / 16;
  max-width: 100vw;
  border-radius: var(--radius-md);
  overflow: hidden;
  background: var(--player-bg);
}

.media {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
}

.blur {
  position: absolute;
  inset: -40px;
  width: calc(100% + 80px);
  height: calc(100% + 80px);
  object-fit: cover;
  filter: blur(30px) brightness(0.6);
}

.video-slot {
  display: contents;
}

.photo {
  position: relative;
  width: 100%;
  height: 100%;
  object-fit: contain;
}

.text-story {
  margin: 0;
  padding: 0 28px;
  text-align: center;
  font-size: var(--fs-8xl);
  font-weight: 750;
  line-height: 1.3;
  text-shadow: 0 1px 3px color-mix(in srgb, var(--scrim) 20%, transparent);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

/* Above the reply box and reactions (or Seen by, on your own). */
.caption {
  position: absolute;
  left: 16px;
  right: 16px;
  bottom: 186px;
  margin: 0;
  padding: 8px 12px;
  text-align: center;
  font-size: var(--fs-xl);
  font-weight: 650;
  overflow-wrap: anywhere; /* a long word or link wraps instead of running off the story */
  background: color-mix(in srgb, var(--scrim) 45%, transparent);
  border-radius: var(--radius-sm);
}

.caption.mine {
  bottom: 92px;
}

.tap {
  position: absolute;
  inset: 0;
  cursor: pointer;
}

.top {
  position: absolute;
  inset: 0 0 auto;
  padding: 10px 10px 30px;
  background: linear-gradient(color-mix(in srgb, var(--scrim) 55%, transparent), transparent);
  pointer-events: none;
}

.bars {
  display: flex;
  gap: 4px;
}

.bar {
  flex: 1;
  height: 3px;
  border-radius: 2px;
  background: color-mix(in srgb, var(--on-color) 35%, transparent);
  overflow: hidden;
}

.bar i {
  display: block;
  height: 100%;
  background: var(--on-color);
  transform-origin: left;
}

.head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 10px;
  pointer-events: auto;
}

.head strong {
  font-size: var(--fs-base);
}

.time {
  color: color-mix(in srgb, var(--on-color) 75%, transparent);
  font-size: var(--fs-md);
}

.controls {
  display: flex;
  gap: 8px;
  margin-left: auto;
}

/* 44px circles that stay visible on any photo or colour. */
.controls button {
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  border-radius: 50%;
  color: var(--on-color);
  background: color-mix(in srgb, var(--scrim) 24%, transparent);
}

.controls button:hover {
  background: color-mix(in srgb, var(--scrim) 38%, transparent);
}

.controls .phone-close {
  display: none;
}

/* A muted video story: one tap turns the sound on (like Reels). */
.sound-pill {
  position: absolute;
  top: 82px;
  left: 50%;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 44px;
  padding: 0 18px;
  border-radius: var(--radius-pill);
  color: var(--on-color);
  background: color-mix(in srgb, var(--player-surface) 72%, transparent);
  font-size: var(--fs-lg);
  font-weight: 700;
  transform: translateX(-50%);
  pointer-events: auto;
}

.controls :deep(path) {
  filter: drop-shadow(0 1px 2px color-mix(in srgb, var(--scrim) 40%, transparent));
}

.menu-wrap {
  position: relative;
}

.menu {
  position: absolute;
  right: 0;
  top: 100%;
  z-index: 3;
  min-width: 170px;
  padding: 6px;
  border-radius: var(--radius-sm);
  background: var(--player-surface);
  box-shadow: var(--shadow-pop);
}

.menu button {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  height: auto;
  padding: 8px 10px;
  border-radius: var(--radius-xs);
  color: #ff7676;
  font-weight: 600;
}

.spinner {
  position: absolute;
  top: 50%;
  left: 50%;
  width: 40px;
  height: 40px;
  margin: -20px 0 0 -20px;
  border: 3px solid color-mix(in srgb, var(--on-color) 25%, transparent);
  border-top-color: var(--on-color);
  border-radius: 50%;
  animation: spin 0.8s linear infinite;
  pointer-events: none;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}

.burst {
  position: absolute;
  top: 50%;
  left: 50%;
  pointer-events: none;
  animation: burst 0.9s cubic-bezier(0.2, 1.4, 0.4, 1) forwards;
}

@keyframes burst {
  0% {
    transform: translate(-50%, -30%) scale(0.3);
    opacity: 0;
  }
  25% {
    transform: translate(-50%, -50%) scale(1.1);
    opacity: 1;
  }
  100% {
    transform: translate(-50%, -150%) scale(0.9);
    opacity: 0;
  }
}

.bottom {
  position: absolute;
  inset: auto 0 0;
  display: flex;
  justify-content: center;
  padding: 40px 12px 16px;
  background: linear-gradient(transparent, color-mix(in srgb, var(--scrim) 50%, transparent));
}

.others {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 10px;
  width: 100%;
}

.reply {
  display: flex;
  align-items: center;
  width: 100%;
  border: 1.5px solid color-mix(in srgb, var(--on-color) 70%, transparent);
  border-radius: var(--radius-pill);
  background: color-mix(in srgb, var(--scrim) 25%, transparent);
  backdrop-filter: blur(6px);
}

/* The field inside has no outline of its own, so the pill shows focus. */
.reply:focus-within {
  border-color: var(--on-color);
}

.reply input {
  flex: 1;
  min-width: 0;
  height: 49px;
  padding: 0 18px;
  font-size: var(--fs-lg);
  border: 0;
  background: transparent;
  color: var(--on-color);
}

.reply input::placeholder {
  color: color-mix(in srgb, var(--on-color) 80%, transparent);
}

.reply input:focus {
  outline: none;
}

.reply button {
  display: grid;
  place-items: center;
  width: 48px;
  height: 48px;
  color: var(--on-color);
}

.only {
  margin-top: -2px;
  color: color-mix(in srgb, var(--on-color) 85%, transparent);
  font-size: var(--fs-sm);
}

.only.sent {
  color: var(--on-color);
  font-weight: 700;
}

.quick {
  display: flex;
  gap: 6px;
  padding: 6px 10px;
  border-radius: var(--radius-pill);
  background: color-mix(in srgb, var(--scrim) 35%, transparent);
  backdrop-filter: blur(8px);
}

.quick button {
  display: grid;
  place-items: center;
  border-radius: 50%;
  transition: transform 0.15s ease;
}

.quick button:hover,
.quick button.on {
  transform: scale(1.18);
}

/* Room to tap on phones (#98): each face stays 30px inside a 44px button, with no gap
   between them. The pill grows to 320px; on the narrowest phones (320px) the pill and the bar
   lose a little side padding so the buttons keep their full 44px. */
@media (max-width: 767px) {
  .quick {
    gap: 0;
    padding: 0 6px;
  }

  .quick button {
    flex: none;
    width: 44px;
    height: 44px;
  }
}

@media (max-width: 343px) {
  .bottom {
    padding-left: 6px;
    padding-right: 6px;
  }

  .quick {
    padding: 0;
  }
}

/* Your own story: Seen by, with the last few faces. */
.seen-bar {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  height: 56px;
  padding: 0 18px;
  border-radius: var(--radius-pill);
  color: var(--on-color);
  font-size: var(--fs-lg);
  background: color-mix(in srgb, var(--scrim) 30%, transparent);
  backdrop-filter: blur(8px);
}

.seen-bar:hover {
  background: color-mix(in srgb, var(--scrim) 42%, transparent);
}

.faces {
  display: flex;
}

.faces > * {
  border-radius: 50%;
  box-shadow: 0 0 0 2px color-mix(in srgb, var(--shadow-color) 45%, transparent);
}

.faces > * + * {
  margin-left: -8px;
}

.seen-bar .chev {
  margin-left: auto;
  opacity: 0.8;
}

.close-x,
.side {
  position: absolute;
  z-index: 2;
  display: grid;
  place-items: center;
  border-radius: 50%;
  color: var(--on-color);
  background: color-mix(in srgb, var(--on-color) 12%, transparent);
}

.close-x {
  top: 18px;
  right: 22px;
  width: 52px;
  height: 52px;
}

.side {
  top: 50%;
  width: 52px;
  height: 52px;
  margin-top: -26px;
}

.side.left {
  left: calc(50% - min(100dvh - 32px, 920px) * 9 / 32 - 72px);
}

.side.right {
  right: calc(50% - min(100dvh - 32px, 920px) * 9 / 32 - 72px);
}

.close-x:hover,
.side:hover {
  background: color-mix(in srgb, var(--on-color) 22%, transparent);
}

.sheet-backdrop {
  position: absolute;
  inset: 0;
  z-index: 4;
}

/* Computers: a card beside the story. */
.sheet {
  position: absolute;
  top: 200px;
  left: min(calc(50% + min(100dvh - 32px, 920px) * 9 / 32 - 132px), calc(100% - 376px));
  width: 360px;
  max-height: min(520px, calc(100dvh - 240px));
  overflow-y: auto;
  border-radius: var(--radius-lg);
  color: var(--text);
  background: var(--surface);
  box-shadow: var(--shadow-lift);
  user-select: text;
  -webkit-user-select: text;
}

.sheet header {
  position: sticky;
  top: 0;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 16px 20px 6px;
  background: var(--surface);
}

.sheet header strong {
  font-size: var(--fs-3xl);
}

.sheet header button {
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  border-radius: 50%;
  color: var(--text);
  background: var(--surface-2);
}

.sheet-note,
.sheet-empty {
  margin: 0;
  padding: 0 20px 14px;
  color: var(--text-2);
  font-size: var(--fs-base);
}

.sheet-empty {
  padding-top: 14px;
  border-top: 1px solid var(--border);
}

.seen-list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.viewer-row {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 20px;
  border-top: 1px solid var(--border);
}

.v-who {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
}

.v-who strong {
  font-size: var(--fs-lg);
}

.v-who small {
  color: var(--text-2);
  font-size: var(--fs-md);
}

.sheet-enter-active,
.sheet-leave-active {
  transition: opacity 0.2s ease;
}

.sheet-enter-active .sheet,
.sheet-leave-active .sheet {
  transition: transform 0.25s cubic-bezier(0.2, 0.9, 0.3, 1);
}

.sheet-enter-from,
.sheet-leave-to {
  opacity: 0;
}

.sheet-enter-from .sheet,
.sheet-leave-to .sheet {
  transform: translateY(10px);
}

@media (max-width: 767px) {
  .frame {
    width: 100vw;
    height: 100dvh;
    aspect-ratio: auto;
    border-radius: 0;
  }

  .side {
    display: none;
  }

  /* Phones: the close button sits with the other controls. */
  .close-x {
    display: none;
  }

  .controls .phone-close {
    display: grid;
  }

  .sheet-backdrop {
    background: color-mix(in srgb, var(--scrim) 40%, transparent);
  }

  .sheet {
    top: auto;
    bottom: 0;
    left: 0;
    width: 100%;
    max-height: 70%;
    border-radius: var(--radius-lg) var(--radius-lg) 0 0;
    padding-bottom: env(safe-area-inset-bottom);
  }

  .sheet-enter-from .sheet,
  .sheet-leave-to .sheet {
    transform: translateY(100%);
  }

  .top {
    padding-top: calc(10px + env(safe-area-inset-top));
  }

  .bottom {
    padding-bottom: calc(16px + env(safe-area-inset-bottom));
  }
}
</style>
