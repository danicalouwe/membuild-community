<script setup>
import { defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { askConfirm } from '../lib/confirm.js'
import { api } from '../api.js'
import { cfg } from '../config.js'
import { lists, loadMore, takePost } from '../stores/feed.js'
import Icon from './Icon.vue'
import { t } from '../lib/i18n.js'
import { showToast } from '../lib/toast.js'
import { showCopyBox } from '../lib/copyBox.js'
import { useMenu } from '../lib/useMenu.js'

const ReportDialog = defineAsyncComponent(() => import('./ReportDialog.vue'))

// Reels grouped into one horizontal tray inside the feed, like Facebook: tiles show
// the poster; on desktop, hovering plays the video silently with only a ⋯ button
// on top. Tapping opens Reels at that reel.
const reels = lists.reels
const track = ref(null)
const wrap = ref(null)
const canLeft = ref(false)
const canRight = ref(false)
const menu = ref(null) // { reel, top, left }
const { open: menuOpen, root: menuRoot, trigger: menuTrigger, list: menuList, toggle: toggleMenu, close: closeMenu, onKeydown: onMenuKey } = useMenu({ flip: false })
watch(menuOpen, (o) => !o && (menu.value = null), { flush: 'sync' }) // at once, as in the other row menus (#214)
// It sits outside the scrolling row, so "outside" is anything but the menu itself and the ⋯ buttons.
menuRoot({ contains: (el) => !!el.closest?.('.reel-menu, .dots') })
const reporting = ref(null) // reel id
const hideAfter = ref(false) // reported and now hidden for review: it leaves the tray when the dialog closes
const copied = ref(false)
let previewing = null

function update() {
  const el = track.value
  if (!el) return
  canLeft.value = el.scrollLeft > 4
  canRight.value = el.scrollLeft + el.clientWidth < el.scrollWidth - 4
  // Fetch more reels as the tray nears its end.
  if (el.scrollLeft + el.clientWidth > el.scrollWidth - el.clientWidth) loadMore(reels)
  closeMenu({ focus: false })
}

function page(direction) {
  const el = track.value
  el.scrollBy({ left: direction * (el.clientWidth - 120), behavior: 'smooth' })
}

function preview(e, on) {
  if (e.pointerType && e.pointerType !== 'mouse') return
  const v = e.currentTarget.querySelector('video')
  if (!v) return
  if (on) {
    previewing?.pause()
    previewing = v
    v.currentTime = 0
    v.play().catch(() => {})
  } else {
    v.pause()
  }
}

/* The ⋯ menu sits outside the scrolling row so it isn't clipped by the tile. */
function openMenu(e, reel) {
  if (menu.value?.reel === reel) return closeMenu()
  closeMenu({ focus: false })
  const b = e.currentTarget.getBoundingClientRect()
  const w = wrap.value.getBoundingClientRect()
  menuTrigger(e.currentTarget)
  menu.value = { reel, top: b.bottom - w.top + 6, left: Math.min(b.right - w.left - 200, w.width - 212) }
  copied.value = false
  toggleMenu(e)
}

async function copyLink(reel) {
  const url = `${location.origin}${cfg.basePath}/reels?id=${reel.id}`
  try {
    await navigator.clipboard.writeText(url)
    copied.value = true
    setTimeout(() => menu.value?.reel === reel && closeMenu({ focus: false }), 900)
  } catch {
    closeMenu() // so Done or Escape brings the keyboard back to ⋯
    showCopyBox(url, t.__('Copy this link', 'membuild-community')) // our own box, the link selected (#147)
  }
}

function closeReport() {
  if (hideAfter.value) takePost(reporting.value)
  hideAfter.value = false
  reporting.value = null
}

async function remove(reel) {
  closeMenu()
  if (!(await askConfirm({ title: t.__('Delete this reel?', 'membuild-community'), confirm: t.__('Delete reel', 'membuild-community'), danger: true }))) return
  const restore = takePost(reel.id)
  try {
    await api.deletePost(reel.id)
  } catch (err) {
    restore() // the server kept it, so it comes back where it was
    showToast(err.message)
  }
}

onMounted(async () => {
  if (!reels.loaded) await loadMore(reels)
  requestAnimationFrame(update)
  window.addEventListener('resize', update)
})
onBeforeUnmount(() => {
  window.removeEventListener('resize', update)
})
const optionsLabel = (name) => t.sprintf(/* translators: %s: the name of the person who posted the reel */ t.__('Options for reel by %s', 'membuild-community'), name)
const reelBy = (name) => t.sprintf(/* translators: %s: the name of the person who posted the reel */ t.__('Reel by %s', 'membuild-community'), name)
</script>

<template>
  <section v-if="reels.items.length" class="tray card" :aria-label="t.__('Reels', 'membuild-community')">
    <header role="none">
      <span class="title"><Icon name="reels" :size="22" /> {{ t.__('Reels', 'membuild-community') }}</span>
      <RouterLink to="/reels" class="see-all">{{ t.__('See all', 'membuild-community') }}</RouterLink>
    </header>

    <div ref="wrap" class="wrap">
      <div ref="track" class="track" @scroll.passive="update">
        <RouterLink
          v-for="r in reels.items"
          :key="r.localKey || r.id"
          class="tile"
          :class="{ open: menu?.reel === r }"
          :to="{ name: 'reels', query: { id: r.id } }"
          @pointerenter="preview($event, true)"
          @pointerleave="preview($event, false)"
        >
          <img v-if="r.media[0]?.poster" :src="r.media[0].poster" alt="" loading="lazy" decoding="async" />
          <video v-if="r.media[0]?.kind === 'video'" v-stream="r.media[0]" muted playsinline loop preload="none" />
          <button
            v-if="!r.pending"
            class="dots"
            :aria-label="optionsLabel(r.author?.name)"
            aria-haspopup="menu"
            :aria-expanded="menu?.reel === r"
            @click.prevent.stop="openMenu($event, r)"
          >
            <svg width="4" height="18" viewBox="0 0 4 18" aria-hidden="true"><circle cx="2" cy="2" r="2" /><circle cx="2" cy="9" r="2" /><circle cx="2" cy="16" r="2" /></svg>
          </button>
          <span class="sr-only">{{ r.content || reelBy(r.author?.name) }}</span>
        </RouterLink>
      </div>
      <div v-if="menu" :ref="menuList" class="reel-menu" role="menu" @keydown="onMenuKey" :style="{ top: `${menu.top}px`, left: `${menu.left}px` }">
        <button role="menuitem" @click="copyLink(menu.reel)"><Icon name="share" :size="18" /> {{ copied ? t.__('Link copied ✓', 'membuild-community') : t.__('Copy link', 'membuild-community') }}</button>
        <button v-if="menu.reel.author?.id !== cfg.user.id" role="menuitem" @click="reporting = menu.reel.id; closeMenu()"><Icon name="flag" :size="18" /> {{ t.__('Report reel', 'membuild-community') }}</button>
        <button v-if="menu.reel.can_delete" role="menuitem" class="danger" @click="remove(menu.reel)"><Icon name="trash" :size="18" /> {{ t.__('Delete reel', 'membuild-community') }}</button>
      </div>
      <button v-if="canLeft" class="arrow left" :aria-label="t.__('Previous reels', 'membuild-community')" @click="page(-1)"><Icon name="chevronLeft" :size="26" /></button>
      <button v-if="canRight" class="arrow right" :aria-label="t.__('More reels', 'membuild-community')" @click="page(1)"><Icon name="chevronRight" :size="26" /></button>
    </div>
    <ReportDialog v-if="reporting" type="post" reel :id="reporting" @reported="hideAfter = $event?.hidden" @close="closeReport" />
  </section>
</template>

<style scoped>
.tray {
  padding: 12px 0 12px;
  overflow: hidden;
}

header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 14px 12px;
}

.title {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  font-size: var(--fs-xl);
  font-weight: 650;
}

.see-all {
  font-weight: 600;
  font-size: var(--fs-md);
}

.wrap {
  position: relative;
}

.track {
  display: flex;
  gap: 8px;
  padding: 0 12px;
  overflow-x: auto;
  scroll-snap-type: x proximity;
  scroll-padding: 0 12px;
  scrollbar-width: none;
  overscroll-behavior-x: contain;
}

.track::-webkit-scrollbar {
  display: none;
}

.tile {
  position: relative;
  flex: none;
  width: 192px;
  aspect-ratio: 192 / 343;
  border-radius: var(--radius-sm);
  overflow: hidden;
  background: var(--player-bg);
  scroll-snap-align: start;
  transition: transform 0.15s ease;
}

.tile:active {
  transform: scale(0.98);
}

.tile img,
.tile video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.tile video {
  opacity: 0;
  transition: opacity 0.2s ease;
}

.tile:hover video {
  opacity: 1;
}

/* Like Facebook: nothing on the tile but the three dots, and only while hovering. */
.dots {
  position: absolute;
  top: 8px;
  right: 6px;
  z-index: 2;
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  color: var(--on-color);
  fill: currentColor;
  filter: drop-shadow(0 1px 2px color-mix(in srgb, var(--scrim) 55%, transparent));
  opacity: 0;
  transition: opacity 0.15s ease;
}

.tile:hover .dots,
.tile.open .dots,
.dots:focus-visible {
  opacity: 1;
}

.dots:hover {
  background: color-mix(in srgb, var(--scrim) 25%, transparent);
}

.reel-menu {
  position: absolute;
  z-index: 5;
  display: flex;
  flex-direction: column;
  width: 200px;
  padding: 6px;
  border-radius: var(--radius-sm);
  background: var(--surface);
  border: 1px solid var(--border);
  box-shadow: var(--shadow-pop);
}

.reel-menu button {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 9px 10px;
  border-radius: var(--radius-xs);
  font-weight: 600;
  text-align: left;
}

.reel-menu button:hover {
  background: var(--surface-2);
}

.reel-menu .danger {
  color: var(--danger-text);
}

.arrow {
  position: absolute;
  top: 50%;
  display: grid;
  place-items: center;
  width: 48px;
  height: 48px;
  margin-top: -24px;
  border-radius: 50%;
  color: var(--on-color);
  background: color-mix(in srgb, var(--player-surface) 92%, transparent);
  box-shadow: 0 2px 10px color-mix(in srgb, var(--shadow-color) 35%, transparent);
}

.arrow:hover {
  background: color-mix(in srgb, var(--player-line) 96%, transparent);
}

.arrow.left {
  left: 10px;
}

.arrow.right {
  right: 10px;
}

@media (max-width: 767px) {
  .tile {
    width: 132px;
  }

  .arrow {
    display: none;
  }
}
</style>
