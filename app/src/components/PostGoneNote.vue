<script setup>
import Icon from './Icon.vue'
import { t } from '../lib/i18n.js'

/**
 * A link to a post that is gone (deleted or not found), or in a course or topic the member doesn't
 * have, says so at the top of the page it opened. Same look and words as gone posts in Saved posts.
 */
defineProps({ reason: { type: String, required: true } }) // 'deleted' | 'locked'
const emit = defineEmits(['close'])
</script>

<template>
  <div class="card post-gone" role="status">
    <span class="gone-icon"><Icon :name="reason === 'locked' ? 'lock' : 'trash'" :size="20" /></span>
    <div class="gone-words">
      <strong>{{ reason === 'locked' ? t.__('You can’t open this post right now', 'membuild-community') : t.__('This post is gone', 'membuild-community') }}</strong>
      <span>{{ reason === 'locked' ? t.__('It’s in a course or topic you don’t have now. If you get it back, so does this.', 'membuild-community') : t.__('The writer or a moderator deleted it.', 'membuild-community') }}</span>
    </div>
    <button type="button" class="gone-close" :aria-label="t.__('Close', 'membuild-community')" @click="emit('close')"><Icon name="close" :size="20" /></button>
  </div>
</template>

<style scoped>
.post-gone {
  display: flex;
  align-items: center;
  gap: 12px;
  max-width: 680px;
  margin: 0 auto 16px;
  padding: 14px 8px 14px 16px;
}

.gone-icon {
  display: grid;
  flex: none;
  place-items: center;
  width: 44px;
  height: 44px;
  border-radius: 50%;
  background: var(--surface-2);
  color: var(--text-2);
}

.gone-words {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
  color: var(--text-2);
  font-size: var(--fs-md);
}

.gone-words strong {
  color: var(--text);
}

.gone-close {
  display: grid;
  flex: none;
  place-items: center;
  width: 44px;
  height: 44px;
  padding: 0;
  border: 0;
  border-radius: 50%;
  background: none;
  color: var(--text-2);
  cursor: pointer;
}

.gone-close:hover {
  color: var(--text);
  background: var(--surface-2);
}

@media (max-width: 767px) {
  .post-gone {
    margin: 0 0 12px;
    border-radius: 0;
  }
}
</style>
