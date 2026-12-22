<script setup>
import { isProcessing, videoFailure } from '../lib/stream.js'
import { computed, defineAsyncComponent, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api.js'
import { lists, loadMore, insertPost, setReaction, takePost } from '../stores/feed.js'
import { askConfirm } from '../lib/confirm.js'
import { showToast } from '../lib/toast.js'
import { cfg } from '../config.js'
import ReelCreator from '../components/ReelCreator.vue'
import { pendingReelFile } from '../lib/pending.js'
import { compactNumber } from '../lib/time.js'
import Avatar from '../components/Avatar.vue'
import Icon from '../components/Icon.vue'
import ThemeSlot from '../components/ThemeSlot.vue'
import RichText from '../components/RichText.vue'
import CommentThread from '../components/CommentThread.vue'
import YouTubeReel from '../components/YouTubeReel.vue'
import { mayLeaveReply } from '../lib/replyBox.js'
import { t } from '../lib/i18n.js'
import { useDialog } from '../lib/useDialog.js'
import { onTabbedButton } from '../lib/tabbed.js'
import { useMenu } from '../lib/useMenu.js'
import { showCopyBox } from '../lib/copyBox.js'
import { chooseSound, soundChoice } from '../lib/sound.js'

const ReportDialog = defineAsyncComponent(() => import('../components/ReportDialog.vue'))

const route = useRoute()
const router = useRouter()
const list = lists.reels

const scroller = ref(null)
const active = ref(0)
// Starts muted until the member turns sound on; that choice is kept on this device (lib/sound.js).
const muted = ref(soundChoice.value !== 'on')
let refused = false // the browser refused sound this time; the next tap brings it back
function setMuted(m) {
  muted.value = m
  refused = false
  chooseSound(!m)
}
// Taps are allowed to start sound, so the first tap after a refusal turns the remembered sound back on.
function soundFromTap() {
  if (!refused || soundChoice.value !== 'on') return
  refused = false
  muted.value = false
  videos.forEach((v) => (v.muted = false)) // now, inside the tap, not when the screen next updates
}
// Reduced motion on: each reel waits for a tap (the play button shows) instead of playing by itself.
const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches
const paused = ref(calm)
const buffering = ref(false)
const bar = ref(null)
const commentsFor = ref(null)
const hearts = ref([])

const videos = new Map() // index -> <video>, at most 3 exist at once
let raf
let tapTimer = null
let heartId = 0

const current = computed(() => list.items[active.value])
const isEmbed = (post) => post?.media[0]?.kind === 'embed'
const activeIsEmbed = computed(() => isEmbed(current.value))

// Like Facebook on desktop, each reel's frame takes its video's shape: a 16:9 video fills
// the width, a vertical one stays a tall column. Kept between 9:16 and a little wider than 21:9.
function ratioOf(post) {
  const m = post?.media?.[0]
  const r = m?.width && m?.height ? m.width / m.height : 9 / 16
  return Math.min(2.4, Math.max(9 / 16, r))
}
const activeRatio = computed(() => (activeIsEmbed.value ? 9 / 16 : ratioOf(current.value)))

// Only the previous, current and next reels get a <video>. Everything else
// is just a poster image, which keeps memory low and avoids iOS limits on
// how many videos a page may hold.
const inWindow = (i) => Math.abs(i - active.value) <= 1
// Posters further away than this aren't rendered at all, so a long list stays light.
const nearby = (i) => Math.abs(i - active.value) <= 5

function setVideo(i, el) {
  if (el) videos.set(i, el)
  else videos.delete(i)
}

// Every reel is exactly one screen tall, so the current reel follows directly
// from the scroll position. Reading it on scroll (once per frame) is simpler
// and more reliable than per-slide observers.
let scrollRaf = 0
function onScroll() {
  if (scrollRaf) return
  scrollRaf = requestAnimationFrame(() => {
    scrollRaf = 0
    const el = scroller.value
    if (!el || !el.clientHeight) return
    const i = Math.round(el.scrollTop / el.clientHeight)
    if (i !== active.value && i >= 0 && i < list.items.length) active.value = i
  })
}

// Pause when the tab is hidden; resume when the member comes back.
function onVisibility() {
  if (document.hidden) videos.forEach((v) => v.pause())
  else playCurrent()
}

watch(active, async (i, prev) => {
  stopScrub() // a drag on the bar belongs to the reel it started on
  paused.value = calm
  buffering.value = false
  const old = videos.get(prev)
  if (old) {
    old.pause()
    old.currentTime = 0
  }
  await nextTick()
  playCurrent()
  if (i >= list.items.length - 3) loadMore(list)
  router.replace({ query: current.value && typeof current.value.id === 'number' ? { id: current.value.id } : {} })
})

watch(muted, (m) => {
  videos.forEach((v) => (v.muted = m))
})

function playCurrent() {
  videos.forEach((v, i) => i !== active.value && v.pause())
  const v = videos.get(active.value)
  if (!v || paused.value) return
  v.muted = muted.value
  v.play().catch((err) => {
    if (err?.name !== 'NotAllowedError') return // cut short by scrolling on, not a refusal of sound
    // Autoplay with sound was blocked: fall back to muted, which is always allowed. The member's choice stays.
    refused = true
    muted.value = true
    v.muted = true
    v.play().catch(() => {})
  })
}

// Progress bar runs on requestAnimationFrame and writes the style directly,
// so it moves smoothly without re-rendering Vue every frame.
function tick() {
  const v = activeVideo()
  if (v && bar.value && Number.isFinite(v.duration) && v.duration > 0) {
    const at = scrubbing.value ? scrubAt : v.currentTime / v.duration
    bar.value.style.transform = `scaleX(${at})`
    if (knob.value) knob.value.style.left = `${at * 100}%`
    paintTime(Math.floor(at * v.duration), Math.floor(v.duration))
  } else if (bar.value) {
    // Not ready yet (or a YouTube reel): an empty bar, not the last reel's place and time.
    bar.value.style.transform = 'scaleX(0)'
    if (knob.value) knob.value.style.left = '0%'
    paintTime(0, 0)
  }
  raf = requestAnimationFrame(tick)
}

/* ---------- The timeline: tap or drag the bar to skip (uploaded reels only) ---------- */

// YouTube reels keep YouTube's own controls. The bar is the thin line on the video's bottom edge,
// with a taller invisible strip around it to catch the tap. Only a press that starts on the bar
// moves the time; a swipe anywhere else still changes reels, and a tap on the video still pauses.
// The place and the times change many times a second, so they are written straight onto the elements
// (like the bar's width); only "dragging" and "pointing at it" are Vue state, and those change rarely.
const knob = ref(null)
const progressEl = ref(null)
const hoverTimeEl = ref(null)
const scrubTimeEl = ref(null)
const scrubbing = ref(false) // a finger or the mouse is down on the bar
const hovering = ref(false) // computers: the pointer is over the bar
let scrubPointer = null // the pointer dragging the bar
let scrubAt = 0 // where along the bar, 0 to 1, while scrubbing
let scrubRect = null
let scrubWasPaused = false
let seekQueued = 0
let touchStart = null // phones: a finger is down on the bar, not yet a drag (it may be a swipe to the next reel)
let shownNow = -1
let shownTotal = -1

const activeVideo = () => (activeIsEmbed.value ? null : videos.get(active.value))
// A length the bar can use: some recordings say "endless" (Infinity) until they're fully read.
const playable = (v) => !!v && Number.isFinite(v.duration) && v.duration > 0
const clock = (sec) => {
  const s = Math.max(0, Math.floor(sec || 0))
  return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`
}
const along = (e, rect) => Math.min(1, Math.max(0, (e.clientX - rect.left) / (rect.width || 1)))
const durationNow = () => (Number.isFinite(activeVideo()?.duration) ? activeVideo().duration : 0)

// Whole seconds only: the slider's numbers and words, and the big time while dragging.
function paintTime(now, total) {
  if (now === shownNow && total === shownTotal) return
  shownNow = now
  shownTotal = total
  const el = progressEl.value
  if (el) {
    el.setAttribute('aria-valuenow', String(now))
    el.setAttribute('aria-valuemax', String(total))
    el.setAttribute('aria-valuetext', t.sprintf(/* translators: 1: time in the video like 0:16, 2: its length like 0:21 */ t.__('%1$s of %2$s', 'membuild-community'), clock(now), clock(total)))
  }
  if (scrubTimeEl.value) scrubTimeEl.value.textContent = `${clock(now)} / ${clock(total)}`
}
function paintHover(at) {
  const el = hoverTimeEl.value
  if (!el) return
  el.style.left = `${at * 100}%`
  el.textContent = clock(at * durationNow())
}

// While dragging, the video follows the finger at most once a frame.
function seekSoon() {
  if (seekQueued) return
  seekQueued = requestAnimationFrame(() => {
    seekQueued = 0
    const v = activeVideo()
    if (playable(v)) v.currentTime = scrubAt * v.duration
  })
}

function beginScrub(e, el) {
  const v = activeVideo()
  if (!playable(v)) return
  el.setPointerCapture?.(e.pointerId)
  scrubPointer = e.pointerId
  scrubRect = el.getBoundingClientRect()
  scrubWasPaused = paused.value
  scrubbing.value = true
  hovering.value = false
  v.pause()
  scrubAt = along(e, scrubRect)
  seekSoon()
}
function scrubStart(e) {
  if (e.button > 0) return
  if (e.pointerType === 'touch') {
    // A finger: wait to see whether it slides along the bar (drag the time), lifts (tap to jump),
    // or goes up or down (the next or previous reel, as a swipe anywhere else on the video does).
    touchStart = { id: e.pointerId, x: e.clientX, y: e.clientY }
    return
  }
  if (!playable(activeVideo())) return
  e.preventDefault()
  beginScrub(e, e.currentTarget)
}
// The bar is a slider for the keyboard too: its own keys, kept from the page's (where Up and Down change reels).
function sliderKey(e) {
  const v = activeVideo()
  const step = { ArrowLeft: -5, ArrowDown: -5, ArrowRight: 5, ArrowUp: 5, PageDown: -15, PageUp: 15 }[e.key]
  if (!step && e.key !== 'Home' && e.key !== 'End') return
  e.preventDefault()
  e.stopPropagation()
  if (!playable(v)) return
  if (e.key === 'Home') v.currentTime = 0
  else if (e.key === 'End') v.currentTime = Math.max(0, v.duration - 0.1)
  else skip(step)
}
function scrubMove(e) {
  if (touchStart && e.pointerId === touchStart.id && !scrubbing.value) {
    const dx = Math.abs(e.clientX - touchStart.x)
    const dy = Math.abs(e.clientY - touchStart.y)
    if (dx > 8 && dx > dy) {
      touchStart = null
      beginScrub(e, e.currentTarget)
    } else if (dy > 24 && dy > dx) {
      // The bar sits over the reels, not inside their scroll, so the swipe is passed on by hand.
      const up = e.clientY < touchStart.y
      touchStart = null
      go(up ? 1 : -1)
    }
    return
  }
  if (scrubbing.value) {
    scrubAt = along(e, scrubRect)
    seekSoon()
  } else if (e.pointerType === 'mouse') {
    hovering.value = true
    paintHover(along(e, e.currentTarget.getBoundingClientRect()))
  }
}
function scrubEnd(e) {
  if (touchStart) {
    // A tap on the bar: jump there, and keep playing or paused as it was.
    const tap = touchStart
    touchStart = null
    const v = activeVideo()
    if (e?.type === 'pointerup' && e.pointerId === tap.id && playable(v)) v.currentTime = along(e, e.currentTarget.getBoundingClientRect()) * v.duration
    return
  }
  if (!scrubbing.value) return
  if (e?.type === 'pointerup') scrubAt = along(e, scrubRect)
  cancelAnimationFrame(seekQueued)
  seekQueued = 0
  const v = activeVideo()
  if (playable(v)) v.currentTime = scrubAt * v.duration
  scrubbing.value = false
  if (!scrubWasPaused) playCurrent() // let go: it plays on from there
}
function skip(seconds) {
  const v = activeVideo()
  if (!playable(v)) return
  v.currentTime = Math.min(Math.max(0, v.currentTime + seconds), Math.max(0, v.duration - 0.1))
}
// The reel changed while the bar was in use (the wheel, a key, the next reel loading): the drag
// ends without seeking anything, so the next reel starts from the beginning.
watch(() => current.value?.id, stopScrub) // the same place in the list, but another reel (the list reloaded)
function stopScrub() {
  cancelAnimationFrame(seekQueued)
  seekQueued = 0
  const pointer = scrubbing.value ? scrubPointer : null
  scrubPointer = null
  scrubbing.value = false // first, so the lost capture below doesn't seek the new reel
  if (pointer !== null && progressEl.value?.hasPointerCapture?.(pointer)) progressEl.value.releasePointerCapture(pointer)
  hovering.value = false
  touchStart = null
}

function onTap(e) {
  if (tapTimer) {
    clearTimeout(tapTimer)
    tapTimer = null
    doubleTap(e)
    return
  }
  tapTimer = setTimeout(() => {
    tapTimer = null
    togglePause()
  }, 240)
}

function togglePause() {
  const v = videos.get(active.value)
  if (!v) return
  paused.value = !paused.value
  if (paused.value) v.pause()
  else playCurrent()
}

function doubleTap(e) {
  const rect = e.currentTarget.getBoundingClientRect()
  const heart = { id: ++heartId, x: e.clientX - rect.left, y: e.clientY - rect.top }
  hearts.value.push(heart)
  setTimeout(() => (hearts.value = hearts.value.filter((h) => h !== heart)), 800)
  navigator.vibrate?.(8)
  if (current.value && !current.value.my_reaction) setReaction(current.value, 'love')
}

function toggleLike() {
  const post = current.value
  if (!post) return
  setReaction(post, post.my_reaction ? null : 'love')
}

function go(delta) {
  const el = scroller.value
  if (!el) return
  const next = Math.min(list.items.length - 1, Math.max(0, active.value + delta))
  el.scrollTo({ top: next * el.clientHeight, behavior: 'smooth' })
}

// Escape for the sheets comes from useDialog; these keys only drive the reels themselves.
function onKey(e) {
  if (e.defaultPrevented) return // a menu or a button on the page has already used this key (a comment's options, its Like)
  const el = e.target instanceof Element ? e.target : null
  const typing = el?.closest('input, textarea, [contenteditable]')
  if ((commentsFor.value && !wide.value) || composer.value || typing) return
  // A window on top (Report reel, Delete this reel?) keeps its own keys. The comments panel beside the reel is not one.
  const dialog = el?.closest('[role="dialog"]')
  if (reporting.value || (dialog && dialog !== commentsSheet.value)) return
  // Space presses the button someone walked to with Tab (Like, Comments, Close) instead of pausing the reel.
  // After a click on a button, Space still pauses, and so it does when that button is on a reel that has scrolled away.
  const reel = el?.closest('.reel[data-index]') // not the page with Try again or Create a reel
  if (e.key === ' ' && onTabbedButton(el) && !(reel && Number(reel.dataset.index) !== active.value)) return
  if (e.key === 'ArrowDown' || e.key === 'j') (e.preventDefault(), go(1))
  else if (e.key === 'ArrowUp' || e.key === 'k') (e.preventDefault(), go(-1))
  // Left and right skip 5 seconds on an uploaded reel, unless a menu or the comments panel has the keys.
  else if ((e.key === 'ArrowLeft' || e.key === 'ArrowRight') && !e.target.closest?.('[role="menu"], .sheet') && activeVideo()) (e.preventDefault(), skip(e.key === 'ArrowLeft' ? -5 : 5))
  else if (e.key === ' ') (e.preventDefault(), togglePause())
  else if (e.key === 'm') setMuted(!muted.value)
}

async function share(post) {
  // Names this reel, even the first one, whose address has no ?id yet.
  const url = `${location.origin}${cfg.basePath}/reels?id=${post.id}`
  if (navigator.share) {
    try {
      await navigator.share({ url })
      return
    } catch (err) {
      if (err.name === 'AbortError') return // dismissed
    }
  }
  try {
    await navigator.clipboard.writeText(url)
    showToast(t.__('Link copied.', 'membuild-community'))
  } catch {
    showCopyBox(url, t.__('Copy this link', 'membuild-community')) // no clipboard here, as on a plain http site: our own box (#147)
  }
}

/* ---------- Create a reel ---------- */

// "New reel" opens the full-screen Create a reel (ReelCreator): a video, or a YouTube Short link.
const composer = ref(null) // { file } while it's open

const commentsSheet = ref(null)
// Computers: comments open as a panel on the right and the reel keeps playing; moving to
// another reel shows its comments. Phones: a sheet from the bottom, and the reel waits.
const wideQuery = window.matchMedia('(min-width: 768px)')
const wide = ref(wideQuery.matches)
const onWide = (e) => (wide.value = e.matches)
wideQuery.addEventListener('change', onWide)
onBeforeUnmount(() => wideQuery.removeEventListener('change', onWide))
// By the reel, not its place in the list: deleting one puts the next reel in the same place.
watch(() => current.value?.id, async (id) => {
  closeMore({ focus: false })
  const on = commentsFor.value
  if (!on || !wide.value) return
  // With a reply half written, the panel asks first; Keep writing goes back to that reel.
  if (id && id !== on.id && !(await mayLeaveReply(commentsSheet.value))) {
    const at = list.items.findIndex((p) => p.id === on.id)
    if (at !== -1) scroller.value?.scrollTo({ top: at * scroller.value.clientHeight })
    return
  }
  if (!commentsFor.value) return
  if (current.value) commentsFor.value = current.value
  else if (!list.items.length) commentsFor.value = null
})
async function closeComments() {
  if (await mayLeaveReply(commentsSheet.value)) commentsFor.value = null
}
useDialog(commentsSheet, { open: () => !!commentsFor.value, onClose: closeComments })
let alive = true

function startCreate(file = null) {
  videos.forEach((v) => v.pause())
  composer.value = { file: file instanceof File ? file : null }
}

function closeComposer() {
  composer.value = null
  playCurrent()
}

async function posted(saved) {
  insertPost(saved)
  composer.value = null
  await nextTick()
  if (!alive || !scroller.value) return
  scroller.value.scrollTop = 0
  active.value = 0
  router.replace({ query: { id: saved.id } })
  playCurrent()
}

/* ---------- More (⋯): Report, Remove reel ---------- */

const { open: moreOpen, root: moreRoot, trigger: moreTrigger, list: moreList, toggle: toggleMore, close: closeMore, onKeydown: onMoreKey } = useMenu()
const reporting = ref(null) // the reel being reported
const isMine = (post) => post.author?.id === cfg.user.id

function report(post) {
  closeMore()
  reporting.value = post
}
function reported(res) {
  if (res?.hidden) dropReel(reporting.value.id) // hidden for review: it leaves Reels now
}

function dropReel(id) {
  const i = list.items.findIndex((p) => p.id === id)
  takePost(id)
  if (i !== -1 && active.value >= list.items.length) active.value = Math.max(0, list.items.length - 1)
  nextTick(playCurrent)
}

async function removeReel(post) {
  closeMore()
  const mine = isMine(post)
  const ok = await askConfirm({
    title: mine ? t.__('Delete this reel?', 'membuild-community') : t.__('Remove this reel?', 'membuild-community'),
    text: mine
      ? t.__('It disappears from Reels and Home for everyone, with its likes and comments.', 'membuild-community')
      : t.sprintf(/* translators: %s: the member's first name */ t.__('It disappears from Reels and Home for everyone, with its likes and comments. %s isn’t told who removed it.', 'membuild-community'), (post.author?.name || '').split(' ')[0] || t.__('The member', 'membuild-community')),
    confirm: mine ? t.__('Delete reel', 'membuild-community') : t.__('Remove reel', 'membuild-community'),
    danger: true,
  })
  if (!ok) return
  const restore = takePost(post.id)
  try {
    await api.deletePost(post.id)
    showToast(mine ? t.__('Reel deleted.', 'membuild-community') : t.__('Reel removed.', 'membuild-community'))
    if (active.value >= list.items.length) active.value = Math.max(0, list.items.length - 1)
    nextTick(playCurrent)
  } catch (err) {
    restore()
    showToast(err.message)
  }
}

/* ---------- Lifecycle ---------- */


onMounted(async () => {
  window.scrollTo(0, 0) // Reels fills the screen: a page left scrolled would leave a gap at the bottom
  document.documentElement.style.overflow = 'hidden'
  window.addEventListener('keydown', onKey)
  document.addEventListener('visibilitychange', onVisibility)
  raf = requestAnimationFrame(tick)

  // A video picked from the feed bar's camera button: open the upload sheet with it.
  if (pendingReelFile.value) {
    startCreate(pendingReelFile.value)
    pendingReelFile.value = null
  }

  await start()
})

/** Loads the reels and goes to the one in the address. Also Try again, when they couldn't load. */
async function start() {
  if (!list.loaded) await loadMore(list)
  if (!alive) return

  // Deep link (?id=123): make sure that reel is in the list, then jump to it.
  const wanted = Number(route.query.id)
  if (wanted) {
    let index = list.items.findIndex((p) => p.id === wanted)
    if (index === -1) {
      const post = await api.post(wanted).catch(() => null)
      if (!alive) return
      if (post?.type === 'reel') {
        list.items.unshift(post)
        index = 0
      }
    }
    if (index > 0) {
      await nextTick()
      if (!alive || !scroller.value) return
      scroller.value.scrollTop = index * scroller.value.clientHeight
      active.value = index
    }
  }

  await nextTick()
  if (!alive) return
  onScroll() // after Try again, the reel now on screen may not be the first
  playCurrent()
}

onBeforeUnmount(() => {
  alive = false
  document.documentElement.style.overflow = ''
  window.removeEventListener('keydown', onKey)
  document.removeEventListener('visibilitychange', onVisibility)
  cancelAnimationFrame(raf)
  cancelAnimationFrame(scrollRaf)
  cancelAnimationFrame(seekQueued)
  videos.forEach((v) => v.pause())
})
const commentCount = (n) => t.sprintf(/* translators: %d: number of comments */ t._n('%d comment', '%d comments', n, 'membuild-community'), n)
</script>

<template>
  <div class="stage" @pointerup.capture="soundFromTap" :class="{ 'comments-open': commentsFor && wide, 'on-youtube': activeIsEmbed, scrubbing, 'seek-hover': hovering }" :style="{ '--active-ar': activeRatio }">
    <h1 class="sr-only">{{ t.__('Reels', 'membuild-community') }}</h1>
    <div ref="scroller" class="reels" @scroll.passive="onScroll">
      <section v-for="(post, i) in list.items" :key="post.localKey || post.id" class="reel" :class="{ embed: isEmbed(post) }" :data-index="i">
        <!-- YouTube: their player on top, our caption and buttons below it (never over it). -->
        <template v-if="isEmbed(post)">
          <div class="yt-area">
            <YouTubeReel
              v-if="inWindow(i)"
              :embed="post.media[0].embed"
              :active="i === active && !composer && !(commentsFor && !wide)"
              :muted="muted"
              @unmuted="setMuted(false)"
            />
            <img v-else-if="nearby(i)" class="poster" :src="post.media[0].poster" alt="" loading="lazy" decoding="async" />
          </div>
          <div class="yt-info">
            <div class="yt-text">
              <div class="author">
                <Avatar :user="post.author" :size="30" />
                <strong>{{ post.author?.name }}</strong>
              </div>
              <RichText v-if="post.content" :text="post.content" :clamp="90" />
              <a class="credit" :href="post.media[0].embed.source_url" target="_blank" rel="noopener">
                <svg width="16" height="12" viewBox="0 0 16 12" aria-hidden="true"><rect width="16" height="12" rx="3" fill="#ff0033" /><path d="M6.4 3.4v5.2L10.8 6z" fill="#fff" /></svg>
                YouTube · {{ post.media[0].embed.author || 'YouTube' }}
              </a>
            </div>
            <div class="rail row">
              <button class="rail-btn tap-44" :class="{ liked: post.my_reaction }" :aria-label="t.__('Like', 'membuild-community')" :aria-pressed="!!post.my_reaction" @click="toggleLike">
                <span class="ic"><Icon name="heart" :size="24" /></span><span>{{ compactNumber(post.reactions_count) }}</span>
              </button>
              <button class="rail-btn tap-44" :aria-label="t.__('Comments', 'membuild-community')" @click="commentsFor = post">
                <span class="ic"><Icon name="comment" :size="23" /></span><span>{{ compactNumber(post.comments_count) }}</span>
              </button>
              <button class="rail-btn tap-44" :aria-label="t._x('Share', 'verb', 'membuild-community')" @click="share(post)"><span class="ic"><Icon name="share" :size="23" /></span></button>
              <div :ref="(el) => i === active && moreRoot(el)" class="more-wrap">
                  <button :ref="(el) => i === active && moreTrigger(el)" class="rail-btn tap-44" :aria-label="t.__('More', 'membuild-community')" aria-haspopup="menu" :aria-expanded="moreOpen && i === active" @click.stop="toggleMore"><span class="ic"><Icon name="more" :size="23" /></span></button>
                  <div v-if="moreOpen && i === active" :ref="moreList" class="more-menu" role="menu" @click.stop @keydown="onMoreKey">
                    <button v-if="!isMine(post)" role="menuitem" @click="report(post)"><Icon name="flag" :size="20" /> {{ t.__('Report', 'membuild-community') }}</button>
                    <button v-if="post.can_delete" role="menuitem" class="danger" @click="removeReel(post)"><Icon name="trash" :size="20" /> {{ isMine(post) ? t.__('Delete reel…', 'membuild-community') : t.__('Remove reel…', 'membuild-community') }}</button>
                  </div>
                </div>
              <button class="rail-btn tap-44" :aria-label="t.__('Search', 'membuild-community')" @click="router.push({ name: 'search' })"><span class="ic"><Icon name="search" :size="23" /></span></button>
              <!-- Phones only: the round + at the top would sit on YouTube's own buttons. -->
              <button class="rail-btn tap-44 phone-new" :aria-label="t.__('New reel', 'membuild-community')" @click="startCreate()"><span class="ic"><Icon name="plus" :size="23" /></span><span>{{ t.__('New reel', 'membuild-community') }}</span></button>
            </div>
          </div>
        </template>

        <template v-else>
        <div class="box" :style="{ '--ar': ratioOf(post) }">
        <div class="frame" @click="onTap">
          <img v-if="post.media[0]?.poster && nearby(i)" class="poster" :class="{ landscape: post.media[0].width > post.media[0].height }" :src="post.media[0].poster" alt="" loading="lazy" decoding="async" />
          <video
            v-if="inWindow(i) && post.media[0]"
            :ref="(el) => setVideo(i, el)"
            v-stream="post.media[0]"
            :poster="post.media[0].poster || undefined"
            :class="{ landscape: post.media[0].width > post.media[0].height }"
            :preload="i === active ? 'auto' : i === active + 1 ? 'auto' : 'metadata'"
            muted
            playsinline
            loop
            disablepictureinpicture
            @waiting="i === active && (buffering = true)"
            @playing="i === active && (buffering = false)"
          />

          <div v-if="isProcessing(post.media[0])" class="processing" role="status">
            <span class="ring" aria-hidden="true" />
            <strong>{{ t.__('Getting your video ready', 'membuild-community') }}</strong>
            <span>{{ t.__('This usually takes under a minute. You can keep browsing; we’ll put it in Reels as soon as it’s ready.', 'membuild-community') }}</span>
          </div>
          <div v-else-if="videoFailure(post.media[0])" class="processing" role="status">
            <strong>{{ videoFailure(post.media[0]).title }}</strong>
            <span>{{ videoFailure(post.media[0]).text }}</span>
          </div>
          <div v-if="i === active && paused" class="center-icon"><Icon name="play" :size="56" /></div>
          <div v-if="i === active && buffering && !paused && !isProcessing(post.media[0])" class="spinner" role="status" :aria-label="t.__('Loading', 'membuild-community')" />
          <!-- Sound and search as round buttons on the video, like Facebook. -->
          <button class="on-video sound" :aria-label="muted ? t.__('Turn sound on', 'membuild-community') : t.__('Mute', 'membuild-community')" :title="muted ? t.__('Turn sound on', 'membuild-community') : t.__('Mute', 'membuild-community')" @click.stop="setMuted(!muted)"><Icon :name="muted ? 'mute' : 'volume'" :size="24" /></button>
          <button class="on-video find" :aria-label="t.__('Search', 'membuild-community')" :title="t.__('Search', 'membuild-community')" @click.stop="router.push({ name: 'search' })"><Icon name="search" :size="24" /></button>
          <span v-for="h in i === active ? hearts : []" :key="h.id" class="burst" :style="{ left: `${h.x}px`, top: `${h.y}px` }">❤️</span>
        </div>

        <div class="overlay">
          <div class="caption">
            <div class="author">
              <Avatar :user="post.author" :size="34" />
              <strong>{{ post.author?.name }}</strong>
            </div>
            <RichText v-if="post.content" :text="post.content" :clamp="120" />
          </div>

          <div class="rail">
            <button class="rail-btn tap-44" :class="{ liked: post.my_reaction }" :aria-label="t.__('Like', 'membuild-community')" :aria-pressed="!!post.my_reaction" @click="toggleLike">
              <span class="ic"><Icon name="heart" :size="28" /></span>
              <span>{{ compactNumber(post.reactions_count) }}</span>
            </button>
            <button class="rail-btn tap-44" :aria-label="t.__('Comments', 'membuild-community')" @click="commentsFor = post">
              <span class="ic"><Icon name="comment" :size="27" /></span>
              <span>{{ compactNumber(post.comments_count) }}</span>
            </button>
            <button class="rail-btn tap-44" :aria-label="t._x('Share', 'verb', 'membuild-community')" @click="share(post)">
              <span class="ic"><Icon name="share" :size="26" /></span>
              <span>{{ t._x('Share', 'verb', 'membuild-community') }}</span>
            </button>
  <div :ref="(el) => i === active && moreRoot(el)" class="more-wrap">
              <button :ref="(el) => i === active && moreTrigger(el)" class="rail-btn tap-44" :aria-label="t.__('More', 'membuild-community')" aria-haspopup="menu" :aria-expanded="moreOpen && i === active" @click.stop="toggleMore"><span class="ic"><Icon name="more" :size="28" /></span></button>
              <div v-if="moreOpen && i === active" :ref="moreList" class="more-menu" role="menu" @click.stop @keydown="onMoreKey">
                <button v-if="!isMine(post)" role="menuitem" @click="report(post)"><Icon name="flag" :size="20" /> {{ t.__('Report', 'membuild-community') }}</button>
                <button v-if="post.can_delete" role="menuitem" class="danger" @click="removeReel(post)"><Icon name="trash" :size="20" /> {{ isMine(post) ? t.__('Delete reel…', 'membuild-community') : t.__('Remove reel…', 'membuild-community') }}</button>
              </div>
            </div>
          </div>
        </div>
        </div>
        </template>
      </section>

      <ThemeSlot v-if="list.loaded && !list.items.length" name="app.empty-state" :data="{ page: 'reels', icon: 'film', title: t.__('No reels yet', 'membuild-community'), text: t.__('Share a short video, up to 60 seconds.', 'membuild-community') }">
      <section class="reel empty empty-state">
        <span class="empty-state-icon" aria-hidden="true"><Icon name="film" :size="28" /></span>
        <h2 class="empty-state-title">{{ t.__('No reels yet', 'membuild-community') }}</h2>
        <p class="empty-state-text">{{ t.__('Share a short video, up to 60 seconds.', 'membuild-community') }}</p>
        <button class="btn btn-lg btn-primary" @click="startCreate()"><Icon name="plus" :size="18" /> {{ t.__('Create a reel', 'membuild-community') }}</button>
      </section>
      </ThemeSlot>
      <!-- Loading: a reel's shape in dark grey (video, name and caption, the buttons down the side). -->
      <section v-else-if="!list.loaded && !list.error" class="reel" aria-busy="true">
        <div class="box reel-sk sk-wait" style="--ar: 9 / 16">
          <div class="sk-dark frame-sk" />
          <div class="sk-cap">
            <div class="sk-row sk-wait"><span class="sk-dark sk-face" /><span class="sk-dark" style="width: 120px; height: 14px" /></div>
            <span class="sk-dark" style="width: 78%; height: 12px" />
            <span class="sk-dark" style="width: 52%; height: 12px" />
          </div>
          <div class="sk-rail sk-wait"><span v-for="n in 4" :key="n" class="sk-dark" /></div>
        </div>
      </section>
      <section v-else-if="!list.loaded" class="reel empty empty-state">
        <p class="empty-state-text">{{ list.error }}</p>
        <button class="btn btn-lg btn-ghost" @click="start">{{ t.__('Try again', 'membuild-community') }}</button>
      </section>
    </div>

    <!-- The timeline: thin until you reach for it; bigger, with the time, while you use it. -->
    <div
      v-show="current && !activeIsEmbed"
      ref="progressEl"
      class="progress"
      :class="{ hover: hovering, scrubbing }"
      role="slider"
      tabindex="0"
      :aria-label="t.__('Video position', 'membuild-community')"
      aria-valuemin="0"
      aria-valuemax="0"
      aria-valuenow="0"
      @pointerdown="scrubStart"
      @keydown="sliderKey"
      @pointermove="scrubMove"
      @pointerup="scrubEnd"
      @pointercancel="scrubEnd"
      @lostpointercapture.self="scrubEnd"
      @pointerleave="hovering = false"
    >
      <span class="track"><i ref="bar" /></span>
      <span ref="knob" class="knob" />
      <span v-show="hovering && !scrubbing" ref="hoverTimeEl" class="hover-time" />
      <span v-show="scrubbing" ref="scrubTimeEl" class="scrub-time" aria-hidden="true" />
    </div>

    <!-- Computers: previous and next reel, big round buttons at the far right (like Facebook). -->
    <div v-if="list.items.length > 1" class="nav">
      <button :aria-label="t.__('Previous reel', 'membuild-community')" :title="t.__('Previous reel', 'membuild-community')" :disabled="active === 0" @click="go(-1)"><Icon name="chevronUp" :size="30" /></button>
      <button :aria-label="t.__('Next reel', 'membuild-community')" :title="t.__('Next reel', 'membuild-community')" :disabled="active >= list.items.length - 1" @click="go(1)"><Icon name="chevronDown" :size="30" /></button>
    </div>

    <!-- One place to add a reel, the same for every reel: "+ New reel" top right (a round + on phones). -->
    <button class="create btn btn-lg btn-primary" :aria-label="t.__('New reel', 'membuild-community')" @click="startCreate()"><Icon name="plus" :size="20" /> <span class="create-label">{{ t.__('New reel', 'membuild-community') }}</span></button>
    
    <!-- Comments sheet -->
    <Transition name="sheet">
      <div v-if="commentsFor" class="sheet-backdrop" :class="{ side: wide }" @click.self="closeComments">
        <div ref="commentsSheet" class="sheet" role="dialog" aria-modal="true" :aria-label="t.__('Comments', 'membuild-community')">
          <header>
            <strong>{{ commentCount(commentsFor.comments_count) }}</strong>
            <button class="tap-44" :aria-label="t.__('Close', 'membuild-community')" @click="closeComments"><Icon name="close" /></button>
          </header>
          <div class="sheet-body"><CommentThread :key="commentsFor.id" :post="commentsFor" dark autofocus /></div>
        </div>
      </div>
    </Transition>

    <ReelCreator v-if="composer" :file="composer.file" @close="closeComposer" @posted="posted" />
    <ReportDialog v-if="reporting" type="post" reel :id="reporting.id" @close="reporting = null" @reported="reported" />
  </div>
</template>

<style scoped>
/* The empty state on the black reel area: light words. */
.empty .empty-state-title {
  color: var(--on-color);
}

.empty .empty-state-text {
  color: color-mix(in srgb, var(--on-color) 60%, transparent);
}

.processing {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 12px;
  padding: 0 40px;
  background: var(--player-surface);
  text-align: center;
  pointer-events: none;
}

.processing .ring {
  width: 56px;
  height: 56px;
  margin-bottom: 6px;
  border: 4px solid color-mix(in srgb, var(--on-color) 22%, transparent);
  border-top-color: var(--accent);
  border-radius: 50%;
  animation: spin 0.9s linear infinite;
}

.processing strong {
  font-size: var(--fs-3xl);
}

.processing span:last-child {
  max-width: 380px;
  font-size: var(--fs-base);
  line-height: 1.55;
  color: color-mix(in srgb, var(--on-color) 78%, transparent);
}

.stage {
  --reel-h: calc(100dvh - var(--header-h));
  container-type: size; /* lets the progress bar and + button measure the stage (cqw) */
  position: relative;
  height: var(--reel-h);
  background: var(--player-bg);
  color: var(--on-color);
}

.reels {
  height: 100%;
  margin: 0 auto;
  overflow-y: auto;
  scroll-snap-type: y mandatory;
  overscroll-behavior: contain;
  scrollbar-width: none;
}

.reels::-webkit-scrollbar {
  display: none;
}

.reel {
  position: relative;
  height: 100%;
  scroll-snap-align: start;
  scroll-snap-stop: always;
  overflow: hidden;
  background: var(--player-bg);
}

.reel:not(.embed):not(.empty) {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 12px 0;
  overflow: visible;
}

.box {
  position: relative;
  width: min(calc(100% - 168px), calc((var(--reel-h) - 24px) * var(--ar)));
  aspect-ratio: var(--ar);
}

.reel.embed {
  max-width: calc(var(--reel-h) * 9 / 16);
  margin: 0 auto;
}

.frame {
  position: absolute;
  inset: 0;
  border-radius: var(--radius-md);
  overflow: hidden;
  cursor: pointer;
  user-select: none;
  -webkit-user-select: none;
}

.poster,
.frame video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.frame video.landscape,
.frame .poster.landscape {
  /* A wide video keeps its shape with black bars above and below, like Facebook. */
  object-fit: contain;
  background: var(--player-bg);
}

.center-icon {
  position: absolute;
  inset: 0;
  display: grid;
  place-items: center;
  color: color-mix(in srgb, var(--on-color) 85%, transparent);
  pointer-events: none;
  filter: drop-shadow(0 2px 10px color-mix(in srgb, var(--scrim) 40%, transparent));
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
  font-size: 90px; /* exempt: the big emoji burst */
  transform: translate(-50%, -50%);
  pointer-events: none;
  animation: burst 0.8s cubic-bezier(0.2, 1.4, 0.4, 1) forwards;
}

@keyframes burst {
  0% {
    transform: translate(-50%, -50%) scale(0.3) rotate(-12deg);
    opacity: 0;
  }
  20% {
    transform: translate(-50%, -50%) scale(1.15) rotate(0);
    opacity: 1;
  }
  70% {
    transform: translate(-50%, -60%) scale(1);
    opacity: 1;
  }
  100% {
    transform: translate(-50%, -140%) scale(0.8);
    opacity: 0;
  }
}

.overlay {
  position: absolute;
  inset: auto 0 0;
  display: flex;
  align-items: flex-end;
  gap: 12px;
  padding: 80px 12px 22px 16px;
  background: linear-gradient(transparent, color-mix(in srgb, var(--scrim) 55%, transparent));
  pointer-events: none;
}

.caption {
  flex: 1;
  min-width: 0;
  pointer-events: auto;
  text-shadow: 0 1px 2px color-mix(in srgb, var(--scrim) 50%, transparent);
}

.caption :deep(a) {
  color: var(--on-color);
  text-decoration: underline;
}

.caption :deep(.more) {
  color: color-mix(in srgb, var(--on-color) 80%, transparent);
}

.author {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
}

.rail {
  display: flex;
  flex-direction: column;
  gap: 16px;
  pointer-events: auto;
}

.box .overlay {
  border-radius: 0 0 var(--radius-md) var(--radius-md);
}

/* On desktop the buttons sit just outside the frame, on the right (Facebook style). */
.box .rail {
  position: absolute;
  left: calc(100% + 16px);
  bottom: 18px;
}

.rail-btn {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 3px;
  color: var(--on-color);
  font-size: var(--fs-xs);
  font-weight: 650;
  filter: drop-shadow(0 1px 3px color-mix(in srgb, var(--scrim) 45%, transparent));
}

.rail-btn .ic {
  display: grid;
  place-items: center;
  transition: transform 0.15s ease;
}

.rail-btn:active .ic {
  transform: scale(0.85);
}

.rail-btn.liked {
  color: var(--love);
}

.rail-btn.liked :deep(path) {
  fill: currentColor;
}

.progress {
  --pw: min(calc(100cqw - 168px), calc((var(--reel-h) - 24px) * var(--active-ar)));
  --below: 10px; /* how far the tap strip reaches below the video's edge */
  --th: 3px; /* the bar's thickness */
  position: absolute;
  left: 50%;
  z-index: 2;
  /* The bar sits on the bottom edge of the current frame, which is centred in the stage;
     the strip around it (24px) is what catches the tap. */
  bottom: calc((var(--reel-h) - var(--pw) / var(--active-ar)) / 2 - var(--below));
  width: var(--pw);
  height: 24px;
  transform: translateX(-50%);
  cursor: pointer;
  touch-action: none; /* the timeline decides: sideways moves the time, up or down changes reels */
  -webkit-user-select: none;
  user-select: none;
}

.progress:focus-visible {
  outline: none;
}

.progress:focus-visible .track {
  box-shadow: 0 0 0 2px var(--accent);
}

.progress.hover {
  --th: 6px;
}

.progress.scrubbing {
  --th: 8px;
}

.progress .track {
  position: absolute;
  right: 0;
  bottom: var(--below);
  left: 0;
  height: var(--th);
  overflow: hidden;
  background: color-mix(in srgb, var(--on-color) 20%, transparent);
  transition: height 0.15s ease;
}

.progress i {
  display: block;
  height: 100%;
  background: var(--on-color);
  transform-origin: left;
  transform: scaleX(0);
}

/* The round handle shows while pointing at the bar or dragging it. */
.knob {
  position: absolute;
  bottom: calc(var(--below) + var(--th) / 2);
  left: 0;
  width: 12px;
  height: 12px;
  border-radius: 50%;
  background: var(--on-color);
  box-shadow: var(--shadow-sm);
  transform: translate(-50%, 50%) scale(0);
  transition: transform 0.15s ease;
  pointer-events: none;
}

.progress.hover .knob {
  transform: translate(-50%, 50%) scale(1);
}

.progress.scrubbing .knob {
  transform: translate(-50%, 50%) scale(1.35);
}

.hover-time,
.scrub-time {
  position: absolute;
  font-weight: 700;
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
  pointer-events: none;
}

/* Computers: a small time above the pointer. */
.hover-time {
  bottom: calc(var(--below) + 16px);
  padding: 2px 7px;
  border-radius: var(--radius-xs);
  background: color-mix(in srgb, var(--scrim) 70%, transparent);
  font-size: var(--fs-xs);
  transform: translateX(-50%);
}

/* While dragging: the time, large, over the video. */
.scrub-time {
  bottom: calc(var(--below) + 34px);
  left: 50%;
  font-size: var(--fs-7xl);
  text-shadow: 0 1px 8px color-mix(in srgb, var(--scrim) 60%, transparent);
  transform: translateX(-50%);
}

/* While dragging, the name, caption and buttons fade so the video shows; pointing at the
   bar moves the caption up a little to make room for the time. */
.overlay,
.on-video,
.create,
.nav,
.caption {
  transition: opacity 0.2s ease, transform 0.15s ease;
}

.stage.scrubbing .overlay,
.stage.scrubbing .on-video,
.stage.scrubbing .create,
.stage.scrubbing .nav,
.stage.scrubbing .center-icon {
  opacity: 0;
  pointer-events: none;
}

.stage.seek-hover .caption {
  transform: translateY(-14px);
}

@media (prefers-reduced-motion: reduce) {
  .progress .track,
  .knob,
  .overlay,
  .on-video,
  .create,
  .nav,
  .caption {
    transition: none;
  }
}

.create {
  position: absolute;
  top: 20px;
  right: 28px;
  z-index: 3;
  gap: 8px;
}

.empty {
  justify-content: center;
  color: color-mix(in srgb, var(--on-color) 85%, transparent);
}

.sheet-backdrop {
  position: fixed;
  inset: 0;
  z-index: 60;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  background: color-mix(in srgb, var(--scrim) 45%, transparent);
}

.sheet {
  width: min(100%, 560px);
  max-height: 75dvh;
  overflow-y: auto;
  background: var(--player-surface);
  color: var(--player-text);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
  padding-bottom: env(safe-area-inset-bottom);
}

.sheet header {
  position: sticky;
  top: 0;
  z-index: 5; /* above comments scrolling underneath it, like the comment box at the bottom */
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 14px 16px;
  background: var(--player-surface);
  border-bottom: 1px solid var(--player-line);
}

.sheet header button {
  color: var(--player-text);
}

.sheet :deep(.empty),
.sheet :deep(.meta),
.sheet :deep(.earlier) {
  color: var(--player-muted);
}

/* YouTube reels: player on top, info bar below (nothing drawn over the player). */
.reel.embed {
  display: flex;
  flex-direction: column;
}

.yt-area {
  position: relative;
  flex: 1;
  min-height: 0;
  background: var(--player-bg);
}

.yt-area .poster {
  object-fit: contain;
}

.yt-info {
  display: flex;
  align-items: flex-end;
  gap: 10px;
  padding: 10px 12px 14px 14px;
  background: var(--player-bg);
  border-top: 1px solid var(--player-line);
}

.yt-text {
  flex: 1;
  min-width: 0;
  font-size: var(--fs-md);
}

.yt-text .author {
  margin-bottom: 4px;
}

.credit {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-top: 6px;
  color: var(--player-text);
  font-size: var(--fs-sm);
  font-weight: 600;
}

.credit:hover {
  color: var(--on-color);
  text-decoration: underline;
}

.rail.row {
  flex-direction: row;
  gap: 14px;
}

/* Phones: under a YouTube reel the words get the full width, the buttons go in a row under them. */
@media (max-width: 767px) {
  .yt-info {
    flex-wrap: wrap;
  }

  .yt-text {
    flex-basis: 100%;
  }

  .yt-info .rail.row {
    width: 100%;
    justify-content: space-around;
  }
}












.sheet-body {
  padding: 14px 16px 16px;
}

.on-video {
  position: absolute;
  top: 14px;
  z-index: 3;
  display: grid;
  place-items: center;
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--scrim) 45%, transparent);
  color: var(--on-color);
}

.on-video:hover {
  background: color-mix(in srgb, var(--scrim) 62%, transparent);
}

.on-video.sound {
  left: 14px;
}

.on-video.find {
  right: 14px;
}

.more-wrap {
  position: relative;
}

.more-menu {
  position: absolute;
  right: -8px;
  bottom: calc(100% + 8px);
  z-index: 6;
  display: flex;
  flex-direction: column;
  min-width: 230px;
  padding: 8px;
  border-radius: var(--radius);
  background: var(--paper);
  color: var(--ink);
  box-shadow: var(--shadow-lift);
}

.more-menu button {
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 52px;
  padding: 0 14px;
  border-radius: var(--radius-sm);
  font-size: var(--fs-lg);
  font-weight: 650;
  text-align: left;
}

.more-menu button:hover {
  background: color-mix(in srgb, var(--ink) 6%, var(--paper));
}

.more-menu .danger {
  color: var(--danger-strong);
}

.sheet-enter-active,
.sheet-leave-active {
  transition: opacity 0.2s ease;
}

.sheet-enter-active .sheet,
.sheet-leave-active .sheet {
  transition: transform 0.28s cubic-bezier(0.2, 0.9, 0.3, 1);
}

.sheet-enter-from,
.sheet-leave-to {
  opacity: 0;
}

.sheet-enter-from .sheet,
.sheet-leave-to .sheet {
  transform: translateY(100%);
}

@media (max-width: 767px) {
  /* The counts under Like, Comments and Share: 13px, the smallest text on a phone. */
  .rail-btn {
    font-size: var(--fs-sm);
  }

  .stage {
    --reel-h: calc(100dvh - var(--tabbar-h) - env(safe-area-inset-bottom));
  }

  /* Phones: every reel is full screen; wide videos get black bars. */
  .reel:not(.embed):not(.empty) {
    display: block;
    padding: 0;
    overflow: hidden;
  }

  .box {
    position: absolute;
    inset: 0;
    width: auto;
    aspect-ratio: auto;
  }

  .frame {
    border-radius: 0;
  }

  .box .rail {
    position: static;
  }

  .reel.embed {
    max-width: none;
  }

  .create {
    right: 14px;
  }

  .progress {
    --below: 0px;
    width: 100%;
    bottom: 0;
  }

  .box .overlay {
    border-radius: 0;
  }

  /* Below the iPhone's clock and battery, where a tap reaches them. */
  .on-video {
    top: calc(14px + env(safe-area-inset-top));
  }

  /* Search sits left of the round + (top right), so both can be tapped. */
  .on-video.find {
    right: 66px;
  }

  /* YouTube's own buttons (sound among them) too: their player starts below the clock. */
  .reel.embed .yt-area {
    margin-top: env(safe-area-inset-top);
  }

  /* Phones: a small round + at the top instead of the word. */
  .create {
    right: 14px;
    top: calc(16px + env(safe-area-inset-top)); /* level with the 48px round buttons */
    width: 44px;
    height: 44px;
    padding: 0;
    border-radius: 50%;
    background: color-mix(in srgb, var(--on-color) 16%, transparent);
    color: var(--on-color);
    backdrop-filter: blur(10px);
  }

  .create-label {
    display: none;
  }

  .stage.on-youtube .create {
    display: none;
  }

  .overlay {
    padding-bottom: 24px; /* clear of the bar's tap strip */
  }

  .new-body {
    flex-direction: column;
    align-items: center;
  }

  .new-side {
    width: 100%;
  }
}
/* ---------- Computers: buttons beside the video, comments on the right, up and down ---------- */
.nav {
  display: none;
}

@media (min-width: 768px) {
  .phone-new {
    display: none;
  }
}

@media (min-width: 768px) {
  /* YouTube reels: Like, Comments, Share and + in a column right of the player, like uploads. */
  .reel.embed {
    overflow: visible;
  }

  .reel.embed .rail.row {
    position: absolute;
    left: calc(100% + 16px);
    bottom: 18px;
    flex-direction: column;
    gap: 18px;
  }

  .reel.embed .rail.row .rail-btn .ic :deep(svg) {
    width: 27px;
    height: 27px;
  }

  .nav {
    position: absolute;
    top: 50%;
    right: 28px;
    z-index: 3;
    display: flex;
    flex-direction: column;
    gap: 18px;
    transform: translateY(-50%);
    transition: right 0.2s, opacity 0.2s ease;
  }

  .nav button {
    display: grid;
    place-items: center;
    width: 60px;
    height: 60px;
    border: 3px solid var(--on-color);
    border-radius: 50%;
    background: color-mix(in srgb, var(--scrim) 35%, transparent);
    color: var(--on-color);
  }

  .nav button:hover:not(:disabled) {
    background: color-mix(in srgb, var(--on-color) 14%, transparent);
  }

  .nav button:disabled {
    opacity: 0.35;
    cursor: default;
  }

  /* The comments panel takes the right side; the reel and the arrows move over. */
  .stage {
    transition: padding 0.2s;
  }

  .stage.comments-open {
    padding-right: 440px;
  }

  .stage.comments-open .nav {
    right: 468px;
  }

  .stage.comments-open .create {
    display: none;
  }

  .sheet-backdrop.side {
    top: var(--header-h);
    left: auto;
    width: 440px;
    align-items: stretch;
    background: none;
  }

  .sheet-backdrop.side .sheet {
    display: flex;
    flex-direction: column;
    width: 100%;
    height: 100%;
    max-height: none;
    border-left: 1px solid var(--player-line);
    border-radius: 0;
  }

  .sheet-backdrop.side .sheet-body {
    display: flex;
    flex: 1;
    flex-direction: column;
    overflow-y: auto;
  }

  /* The comment box stays at the bottom of the panel. */
  .sheet-backdrop.side .sheet-body :deep(.thread) {
    display: flex;
    flex: 1;
    flex-direction: column;
  }

  .sheet-backdrop.side .sheet-body :deep(.composer) {
    margin-top: auto;
  }

  .sheet-enter-from.side .sheet,
  .sheet-leave-to.side .sheet {
    transform: translateX(100%);
  }
}

/* Loading a reel: dark grey shapes with a slow shine, like the light skeletons elsewhere. */
.sk-dark {
  display: block;
  background: linear-gradient(90deg, #1d2026 25%, #2b2f37 50%, #1d2026 75%);
  background-size: 200% 100%;
  animation: shimmer 1.4s infinite linear;
  border-radius: var(--radius-xs);
}

.frame-sk {
  position: absolute;
  inset: 0;
  border-radius: var(--radius-md);
}

.sk-cap {
  position: absolute;
  right: 72px;
  bottom: 22px;
  left: 16px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}

.sk-cap .sk-dark {
  background: linear-gradient(90deg, #343943 25%, #444a55 50%, #343943 75%);
  background-size: 200% 100%;
}

.sk-row {
  display: flex;
  align-items: center;
  gap: 10px;
}

.sk-face {
  width: 36px;
  height: 36px;
  border-radius: 50% !important;
}

.sk-rail {
  position: absolute;
  right: 12px;
  bottom: 22px;
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.sk-rail .sk-dark {
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: linear-gradient(90deg, #343943 25%, #444a55 50%, #343943 75%);
  background-size: 200% 100%;
}

@keyframes shimmer {
  to {
    background-position: -200% 0;
  }
}
</style>
