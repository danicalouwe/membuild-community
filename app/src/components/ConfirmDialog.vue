<script setup>
import { ref } from 'vue'
import BaseDialog from './BaseDialog.vue'
import Icon from './Icon.vue'
import { t } from '../lib/i18n.js'

/**
 * Our own "are you sure?" box, never the browser's. One plain question, what
 * happens, and two big buttons: the safe one first. A `tick` asks the owner to
 * confirm they understand before a permanent delete.
 */
const props = defineProps({
  title: { type: String, required: true },
  confirm: { type: String, required: true },
  cancel: { type: String, default: '' },
  danger: { type: Boolean, default: false },
  tick: { type: String, default: '' }, // e.g. "I understand this can't be undone"
  busy: { type: Boolean, default: false },
  z: { type: Number, default: 90 }, // above another dialog: the "ask first" box uses 210
  safe: { type: Boolean, default: false }, // staying is the main button (Leave without saving? → Keep editing)
})
const emit = defineEmits(['confirm', 'close'])
const ticked = ref(false)
</script>

<template>
  <BaseDialog :label="title" :width="520" :z="z" @close="emit('close')">
    <template #header>
      <span />
    </template>
    <div class="cd">
      <span v-if="danger" class="warn"><Icon name="flag" :size="24" /></span>
      <h2>{{ title }}</h2>
      <div class="text"><slot /></div>
      <label v-if="tick" class="tick">
        <input v-model="ticked" type="checkbox" />
        <span>{{ tick }}</span>
      </label>
      <div class="actions">
        <template v-if="safe">
          <button type="button" class="btn btn-lg btn-ghost" :disabled="busy" @click="emit('confirm')">{{ confirm }}</button>
          <button type="button" class="btn btn-lg btn-primary" @click="emit('close')">{{ cancel || t.__('Cancel', 'membuild-community') }}</button>
        </template>
        <template v-else>
          <button type="button" class="btn btn-lg btn-ghost" @click="emit('close')">{{ cancel || t.__('Cancel', 'membuild-community') }}</button>
          <button type="button" class="btn btn-lg" :class="danger ? 'red' : 'btn-primary'" :disabled="busy || (!!tick && !ticked)" @click="emit('confirm')">{{ confirm }}</button>
        </template>
      </div>
    </div>
  </BaseDialog>
</template>

<style scoped>
.cd {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 28px 28px 24px;
}

.warn {
  display: grid;
  place-items: center;
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: var(--danger-soft);
  color: var(--danger-text);
}

h2 {
  margin: 0;
  font-size: var(--fs-5xl);
  line-height: 1.25;
  overflow-wrap: anywhere;
}

.text {
  font-size: var(--fs-xl);
  line-height: 1.55;
  color: var(--text-2);
}

.text :deep(p) {
  margin: 0 0 10px;
}

.text :deep(.note) {
  padding: 12px 14px;
  border-radius: var(--radius-md);
  background: var(--danger-soft);
  color: var(--danger-ink);
}

/* Something to know before saying yes, not a danger in itself. */
.text :deep(.note.warn) {
  margin: 0;
  background: var(--warn-soft);
  color: var(--warn-text);
  font-size: var(--fs-lg);
}

/* A safe fact (the shared kit's grey note), sized like the yellow one. */
.text :deep(.info-note) {
  margin: 0;
  padding: 12px 14px;
  font-size: var(--fs-lg);
}

/* A few short lines in a grey box (askConfirm's points): what happens next, calmly. */
.text :deep(.points) {
  display: flex;
  flex-direction: column;
  gap: 8px;
  margin: 0;
  padding: 14px 16px;
  border-radius: var(--radius-md);
  background: var(--surface-2);
  color: var(--text);
  font-size: var(--fs-base);
  list-style: none;
}

.text :deep(.points li) {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  line-height: 1.45;
}

.text :deep(.points svg) {
  flex: none;
  margin-top: 3px;
  color: var(--text-2);
}

.tick {
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 44px;
  font-size: var(--fs-xl);
  font-weight: 600;
}

.tick input {
  width: 22px;
  height: 22px;
}

.actions {
  display: flex;
  justify-content: flex-end;
  flex-wrap: wrap;
  gap: 10px;
  margin-top: 4px;
}

.red {
  background: var(--danger-strong);
  color: var(--on-color);
}
</style>
