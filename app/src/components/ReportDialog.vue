<script setup>
import { nextTick, ref, useId } from 'vue'
import { api } from '../api.js'
import { cfg } from '../config.js'
import BaseDialog from './BaseDialog.vue'
import { t } from '../lib/i18n.js'

// "Report post" / "Report comment" / "Report profile": pick a reason, add a note if you like.
// Only admins and moderators see reports; the author is never told who reported.
const props = defineProps({
  type: { type: String, required: true }, // post | comment | member
  id: { type: Number, required: true },
  reel: Boolean, // a post that's a reel: it's reported as a post, and called a reel
})
const emit = defineEmits(['close', 'reported'])

const reasons = cfg.community.reportReasons || { spam: t.__('Spam', 'membuild-community'), other: t.__('Something else', 'membuild-community') }

// Whole sentences per type, so each language can word them its own way.
const TITLES = {
  post: t.__('Report post', 'membuild-community'),
  reel: t.__('Report reel', 'membuild-community'),
  comment: t.__('Report comment', 'membuild-community'),
  member: t.__('Report profile', 'membuild-community'),
}
const INTROS = {
  post: t.__('Why are you reporting this post? Only admins and moderators will see your report.', 'membuild-community'),
  reel: t.__('Why are you reporting this reel? Only admins and moderators will see your report.', 'membuild-community'),
  comment: t.__('Why are you reporting this comment? Only admins and moderators will see your report.', 'membuild-community'),
  member: t.__('Why are you reporting this person? Only admins and moderators will see your report.', 'membuild-community'),
}
const kind = props.reel ? 'reel' : props.type
const title = () => TITLES[kind] || TITLES.post
const intro = () => INTROS[kind] || INTROS.post
const reason = ref('')
const note = ref('')
const sending = ref(false)
const done = ref(null) // { hidden }
const error = ref('')
const thanks = ref(null)
const thanksNote = useId()
const sendBtn = ref(null)

async function send() {
  if (!reason.value || sending.value) return
  sending.value = true
  error.value = ''
  try {
    done.value = await api.report({ object_type: props.type, object_id: props.id, reason: reason.value, note: note.value.trim() || undefined })
    emit('reported', done.value)
    // The form and its Report button are gone: the keyboard carries on from the thanks, which reads it out (like a quiz's result, #172).
    nextTick(() => thanks.value?.focus({ preventScroll: true }))
  } catch (err) {
    error.value = err.message
    // Report was switched off while sending, which drops the keyboard: give it its place back (as a quiz's Check answer does).
    // Only when it was dropped: sent with Enter from a reason, the keyboard is still there.
    nextTick(() => {
      const on = document.activeElement
      if (!on || on === document.body || on === sendBtn.value) sendBtn.value?.focus({ preventScroll: true })
    })
  } finally {
    sending.value = false
  }
}

</script>

<template>
  <BaseDialog :title="title()" :width="480" @close="emit('close')">
    <div v-if="done" class="body thanks">
      <span class="ok" aria-hidden="true">✓</span>
      <h3 ref="thanks" tabindex="-1" :aria-describedby="thanksNote">{{ t.__('Thanks for letting us know', 'membuild-community') }}</h3>
      <p :id="thanksNote">{{ t.__('An admin or moderator will take a look.', 'membuild-community') }} {{ done.hidden ? (reel ? t.__('This reel is hidden until they do.', 'membuild-community') : t.__('This post is hidden until they do.', 'membuild-community')) : '' }}</p>
      <button class="btn btn-lg btn-primary" @click="emit('close')">{{ t.__('Done', 'membuild-community') }}</button>
    </div>

    <form v-else class="body" @submit.prevent="send">
      <p class="intro">{{ intro() }}</p>
      <div class="reasons" role="radiogroup" :aria-label="t.__('Reason', 'membuild-community')">
        <label v-for="(label, key) in reasons" :key="key" class="reason" :class="{ on: reason === key }">
          <input v-model="reason" type="radio" name="reason" :value="key" />
          {{ label }}
        </label>
      </div>
      <textarea v-if="reason" v-model="note" rows="2" maxlength="500" :placeholder="t.__('Anything else they should know? (optional)', 'membuild-community')" :aria-label="t.__('Note', 'membuild-community')" />
      <p v-if="error" class="error-text" role="alert">{{ error }}</p>
      <footer class="foot">
        <button type="button" class="btn btn-lg" @click="emit('close')">{{ t.__('Cancel', 'membuild-community') }}</button>
        <button ref="sendBtn" type="submit" class="btn btn-lg btn-primary" :disabled="!reason || sending">{{ sending ? t.__('Sending…', 'membuild-community') : t.__('Report', 'membuild-community') }}</button>
      </footer>
    </form>
  </BaseDialog>
</template>

<style scoped>
.body {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 16px 18px 18px;
}

.intro {
  margin: 0;
  color: var(--text-2);
}

.reasons {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.reason {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 12px;
  border-radius: var(--radius-sm);
  font-weight: 600;
  cursor: pointer;
}

.reason:hover,
.reason.on {
  background: var(--surface-2);
}

textarea {
  padding: 10px 12px;
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  background: var(--surface);
  color: var(--text);
  font: inherit;
  resize: vertical;
}

.foot {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.btn:not(.btn-primary) {
  background: var(--surface-2);
}

.thanks {
  align-items: center;
  text-align: center;
}

.thanks h3 {
  margin: 4px 0 0;
}

.thanks h3:focus {
  outline: none; /* focused after Report so the keyboard starts here, not something to press */
}

.thanks p {
  margin: 0 0 6px;
  color: var(--text-2);
}

.ok {
  display: grid;
  place-items: center;
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: var(--ok);
  color: var(--on-color);
  font-size: var(--fs-6xl);
  font-weight: 800;
}
</style>
