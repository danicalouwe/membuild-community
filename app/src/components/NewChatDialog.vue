<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { answered, api } from '../api.js'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import BaseDialog from './BaseDialog.vue'
import DockWindow from './DockWindow.vue'
import { useLatest } from '../lib/useLatest.js'
import { t } from '../lib/i18n.js'

// Pick one person for a direct chat, or several for a group (with an optional name).
// `docked`: a chat window in the bottom-right dock (computers, like Facebook) instead of
// a box in the middle of the screen.
defineProps({ docked: { type: Boolean, default: false } })
const emit = defineEmits(['close', 'started'])

const query = ref('')
const results = ref([])
const picked = ref([])
const title = ref('')
const starting = ref(false)
const error = ref('')
const searchError = ref('') // why the list couldn't load
const input = ref(null)
let searchTimer = null

const isGroup = computed(() => picked.value.length > 1)

const latest = useLatest()
const listedFor = ref(null) // the words the list on screen answers; null before the first answer
async function search() {
  const current = latest() // a slow, older search never replaces a newer one
  const words = query.value.trim()
  try {
    const res = answered(await api.people(words))
    if (!current()) return
    results.value = res.items
    listedFor.value = words
    searchError.value = ''
  } catch (err) {
    if (!current()) return
    results.value = []
    listedFor.value = null
    searchError.value = err.message
  }
}
watch(query, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(search, 200)
})

function toggle(person) {
  const i = picked.value.findIndex((p) => p.id === person.id)
  if (i === -1) picked.value.push(person)
  else picked.value.splice(i, 1)
  query.value = ''
  nextTick(() => input.value?.focus())
}

// Enter picks the first person found. Pressed before the list has caught up with the words typed,
// it waits for that list, so it never picks whoever was first in the old one.
async function pickFirst() {
  const words = query.value.trim()
  if (words !== listedFor.value) {
    if (!words) return // someone was picked a moment ago, and the list is still theirs
    clearTimeout(searchTimer)
    await search()
    if (query.value.trim() !== words || listedFor.value !== words) return
  }
  if (results.value[0]) toggle(results.value[0])
}

async function start() {
  if (!picked.value.length || starting.value) return
  starting.value = true
  error.value = ''
  try {
    const chat = await api.startChat(picked.value.map((p) => p.id), isGroup.value ? title.value.trim() : undefined)
    emit('started', chat)
  } catch (err) {
    error.value = err.message
    starting.value = false
  }
}

onMounted(() => {
  search()
  nextTick(() => input.value?.focus())
})
const removeLabel = (name) => t.sprintf(/* translators: %s: member's name */ t.__('Remove %s', 'membuild-community'), name)
const startGroup = (n) => t.sprintf(/* translators: %d: number of people in the new group chat, including you */ t.__('Start group (%d)', 'membuild-community'), n)
</script>

<template>
  <component :is="docked ? DockWindow : BaseDialog" :title="t.__('New message', 'membuild-community')" v-bind="docked ? {} : { width: 480, maxHeight: '640px', phone: 'full' }" @close="emit('close')">
    <div class="to">
      <span class="label">{{ t.__('To:', 'membuild-community') }}</span>
      <!-- #185: a tap anywhere on the chip takes the person off (Danica, 3 Dec), with a 44px tap area on phones -->
      <button v-for="p in picked" :key="p.id" type="button" class="chip tap-44" :aria-label="removeLabel(p.name)" @click="toggle(p)">
        {{ p.name }}
        <Icon name="close" :size="12" />
      </button>
      <input ref="input" v-model="query" :placeholder="t.__('Search members', 'membuild-community')" :aria-label="t.__('Search members', 'membuild-community')" @keydown.enter.prevent="pickFirst" />
    </div>

    <input v-if="isGroup" v-model="title" class="title" maxlength="80" :placeholder="t.__('Group name (optional)', 'membuild-community')" :aria-label="t.__('Group name', 'membuild-community')" />

    <ul class="people">
      <li v-for="p in results" :key="p.id">
        <button :class="{ on: picked.some((x) => x.id === p.id) }" :aria-pressed="picked.some((x) => x.id === p.id)" @click="toggle(p)">
          <Avatar :user="p" :size="40" badge />
          <span>{{ p.name }}</span>
          <span class="check" aria-hidden="true">✓</span>
    </button>
  </li>
  <li v-if="!results.length && (searchError || listedFor !== null)" class="empty">{{ searchError || t.__('No members found.', 'membuild-community') }}</li>
    </ul>

    <p v-if="error" class="error-text">{{ error }}</p>
    <template #footer>
      <button class="btn btn-lg btn-primary start" :disabled="!picked.length || starting" @click="start">
        {{ starting ? t.__('Opening…', 'membuild-community') : isGroup ? startGroup(picked.length + 1) : t.__('Chat', 'membuild-community') }}
      </button>
    </template>
  </component>
</template>

<style scoped>
.to {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  padding: 10px 14px;
  border-bottom: 1px solid var(--border);
}

/* Phones: the chips' 44px tap areas reach 9px above and below them, so wrapped rows get room
   enough that a tap on the row below (another chip or the search box) never lands on a chip above. */
@media (max-width: 767px) {
  .to {
    row-gap: 18px;
  }
}

.label {
  color: var(--text-2);
  font-weight: 650;
}

.chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 4px 8px 4px 10px;
  border-radius: var(--radius-pill);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-weight: 650;
  font-size: var(--fs-sm);
  border: 0;
  cursor: pointer;
}

.chip:hover {
  background: color-mix(in srgb, var(--accent-soft) 80%, var(--accent));
}

.to input {
  flex: 1;
  min-width: 140px;
  border: 0;
  background: transparent;
  height: 32px;
}

.to input:focus {
  outline: none;
}

/* The field has no box of its own, so the row shows where focus is. */
.to:focus-within {
  box-shadow: inset 0 -2px 0 var(--accent);
}

.title {
  margin: 10px 14px 0;
  height: 38px;
  padding: 0 12px;
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--surface-2);
}

.people {
  list-style: none;
  margin: 0;
  padding: 8px;
}

.people button {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  padding: 8px;
  border-radius: var(--radius-sm);
  text-align: left;
  font-weight: 600;
}

.people button:hover {
  background: var(--surface-2);
}

.people button span:nth-child(2) {
  flex: 1;
}

.check {
  display: grid;
  place-items: center;
  width: 22px;
  height: 22px;
  border-radius: 50%;
  border: 2px solid var(--border);
  color: transparent;
  font-size: var(--fs-xs);
}

.on .check {
  background: var(--accent);
  border-color: var(--accent-text);
  color: var(--accent-ink);
}

.empty {
  padding: 16px;
  text-align: center;
  color: var(--text-3);
}

.error-text {
  margin: 0 14px;
  font-size: var(--fs-sm);
}

.start {
  width: 100%;
}
</style>
