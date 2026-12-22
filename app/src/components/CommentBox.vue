<script setup>
import { computed, defineAsyncComponent, nextTick, onMounted, ref } from 'vue'
import { cfg } from '../config.js'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import ReactionPicker from './ReactionPicker.vue'
const GifPicker = defineAsyncComponent(() => import('./GifPicker.vue'))
import { startAttachment, startGif } from '../lib/attachments.js'
import { giphyOn } from '../lib/giphy.js'
import { t } from '../lib/i18n.js'

/**
 * Facebook's comment box: the words on top, emoji, photo, GIF and Send under them. Used for a new
 * comment (CommentThread) and for a reply under a comment (ReplyBox). It only holds what's typed:
 * `send` hands over { content, pic, named }, and the parent calls clear() once it has taken it.
 */
const props = defineProps({
  name: { type: String, default: '' }, // a reply: the person's name, at the start of the first line
  label: { type: String, required: true },
  placeholder: { type: String, default: '' },
  busy: { type: Boolean, default: false }, // being sent: the words stay, but can't be changed
})
const emit = defineEmits(['send', 'escape', 'changed'])

const draft = ref('')
const input = ref(null)
const photo = ref(null) // one photo per comment, uploading while you type
const photoInput = ref(null)
const showEmoji = ref(false)
const showGifs = ref(false)
// The emoji button opens the floating emoji panel (search, categories), anchored to it.
const emojiBtn = ref(null)

const canSend = computed(() => (draft.value.trim() || photo.value) && photo.value?.status !== 'working' && photo.value?.status !== 'error')

// The name sits over the start of the first line, and the words begin after it.
const named = ref(!!props.name)
const tag = ref(null)
const indent = ref(0)
const slid = ref(0) // a long reply scrolls inside the box, and the name with it
onMounted(() => {
  if (tag.value) indent.value = tag.value.offsetWidth + 6
})

function toggleEmoji(e) {
  emojiBtn.value = e.currentTarget
  showEmoji.value = !showEmoji.value
}

const focus = (options) => input.value?.focus(options)

function pickPhoto(e) {
  const file = e.target.files[0]
  e.target.value = ''
  if (!file?.type.startsWith('image/')) return
  photo.value?.cancel()
  photo.value = startAttachment(file)
  nextTick(focus)
}

function addGif(gif) {
  photo.value?.cancel()
  photo.value = startGif(gif)
  nextTick(focus)
}

function removePhoto() {
  photo.value?.cancel()
  photo.value = null
}

// Emoji go in where the cursor is, like typing them.
function insertEmoji(e) {
  const el = input.value
  const at = el ? el.selectionStart : draft.value.length
  draft.value = draft.value.slice(0, at) + e + draft.value.slice(el ? el.selectionEnd : at)
  nextTick(() => {
    el?.focus()
    el?.setSelectionRange(at + e.length, at + e.length)
  })
}

function submit() {
  if (canSend.value && !props.busy) emit('send', { content: draft.value.trim(), pic: photo.value, named: named.value })
}

function onKey(e) {
  if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) {
    e.preventDefault()
    submit()
  } else if (e.key === 'Backspace' && named.value && !props.busy && !e.isComposing && !input.value.selectionStart && !input.value.selectionEnd) {
    e.preventDefault()
    named.value = false
  } else if (e.key === 'Escape') {
    if (showEmoji.value) {
      e.stopPropagation()
      showEmoji.value = false
    } else emit('escape', e)
  }
}

function clear() {
  draft.value = ''
  photo.value = null
  showEmoji.value = false
}

defineExpose({ focus, clear, removePhoto, dirty: () => !!(draft.value.trim() || photo.value) })
</script>

<template>
  <form class="row" :class="{ busy }" :aria-busy="busy" @submit.prevent="submit">
    <Avatar :user="cfg.user" :size="32" />
    <div class="field">
      <div class="words">
        <span v-if="named" ref="tag" class="tag" aria-hidden="true" :style="{ translate: `0 ${-slid}px` }">{{ name }}</span>
        <textarea
          v-auto-grow
          ref="input"
          v-model="draft"
          rows="1"
          :style="named ? { textIndent: `${indent}px` } : null"
          :placeholder="placeholder"
          :aria-label="label"
          :readonly="busy"
          @keydown="onKey"
          @input="$emit('changed')"
          @scroll="slid = $event.target.scrollTop"
        />
      </div>
      <div v-if="photo" class="photo">
        <img :src="photo.previewUrl" alt="" />
        <i v-if="photo.status === 'working'" class="bar" :style="{ transform: `scaleX(${photo.progress})` }" />
        <button v-if="!busy" type="button" :aria-label="t.__('Remove photo', 'membuild-community')" @click="removePhoto"><Icon name="close" :size="14" /></button>
        <small v-if="photo.status === 'error'" class="photo-err">{{ photo.error }}</small>
      </div>
      <div class="tools">
        <button type="button" class="tool" :disabled="busy" :class="{ on: showEmoji }" :aria-label="t.__('Insert an emoji', 'membuild-community')" :title="t.__('Emoji', 'membuild-community')" :aria-expanded="showEmoji" @click="toggleEmoji">
          <Icon name="smile" :size="20" />
        </button>
        <ReactionPicker v-if="showEmoji && emojiBtn" mode="emoji" side="center" :anchor="emojiBtn.getBoundingClientRect()" :ignore="emojiBtn" @pick="insertEmoji" @close="showEmoji = false" />
        <button type="button" class="tool" :disabled="busy" :aria-label="t.__('Attach a photo', 'membuild-community')" :title="t.__('Photo', 'membuild-community')" @click="photoInput.click()"><Icon name="camera" :size="20" /></button>
        <input ref="photoInput" class="sr-only" type="file" tabindex="-1" aria-hidden="true" accept="image/*" @change="pickPhoto" />
        <button v-if="giphyOn()" type="button" class="tool" :disabled="busy" :aria-label="t.__('Add a GIF', 'membuild-community')" :title="t.__('GIF', 'membuild-community')" @click="showGifs = true"><span class="gif-badge" aria-hidden="true"><b>GIF</b></span></button>
        <GifPicker v-if="showGifs" @pick="addGif" @close="showGifs = false" />
        <button type="submit" class="send" :disabled="!canSend || busy" :aria-label="t.__('Send', 'membuild-community')"><Icon name="send" :size="18" /></button>
      </div>
    </div>
  </form>
</template>

<style scoped>
.row {
  display: flex;
  gap: 10px;
  align-items: flex-start;
}

/* Facebook's comment box: the text on top, a row of tools underneath. */
.field {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  background: var(--surface-2);
  border-radius: var(--radius-xl);
  padding: 2px 6px 4px 14px;
}

.field textarea {
  width: 100%;
  resize: none;
  border: 0;
  background: transparent;
  min-height: 36px;
  max-height: 140px;
  padding: 9px 8px 2px 0;
  field-sizing: content;
}

.tools {
  display: flex;
  align-items: center;
  gap: 2px;
  margin-left: -8px;
}

.tool {
  display: grid;
  place-items: center;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  color: var(--text-3);
}

.tool:hover,
.tool.on {
  background: color-mix(in srgb, var(--text) 8%, transparent);
  color: var(--text-2);
}

.photo {
  position: relative;
  align-self: flex-start;
  margin: 6px 0 4px;
  border-radius: var(--radius-sm);
  overflow: hidden;
}

.photo img {
  display: block;
  max-width: 160px;
  max-height: 120px;
  object-fit: cover;
}

.photo .bar {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 3px;
  background: var(--accent);
  transform-origin: left;
}

.photo button {
  position: absolute;
  top: 4px;
  right: 4px;
  display: grid;
  place-items: center;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  background: color-mix(in srgb, var(--scrim) 60%, transparent);
  color: var(--on-color);
}

.photo-err {
  display: block;
  min-height: 32px;
  padding: 4px 34px 4px 6px; /* clear of the x */
  color: var(--danger-text);
  font-size: var(--fs-xs);
}

.field textarea:focus {
  outline: none;
}

/* The textarea has no box of its own, so the rounded field shows focus. */
.field:focus-within {
  box-shadow: 0 0 0 1.5px var(--accent);
}

.send {
  margin-left: auto;
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  color: var(--accent-text);
}

.send:disabled {
  color: var(--text-3);
}

/* Room to tap on phones (#53): Emoji, Photo, GIF and Send are 44px buttons, edge to edge, so a
   tap between two still hits one of them. Icons keep their size and their place in the box. */
@media (max-width: 767px) {
  .tools {
    gap: 0;
    margin-left: -14px;
    margin-right: -4px;
  }

  .tool,
  .send {
    width: 44px;
    height: 44px;
  }
}

.words {
  position: relative;
  overflow: clip;
  overflow-clip-margin: 4px;
}

.tag {
  position: absolute;
  top: 8px;
  inset-inline-start: -3px;
  max-width: 60%;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  padding: 1px 3px;
  border-radius: 4px;
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: 600;
  line-height: 1.4;
  pointer-events: none; /* a tap on it lands in the box */
}

.busy .field {
  opacity: 0.6;
}
</style>
