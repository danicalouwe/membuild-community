<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { answered, api, timeLimit } from '../api.js'
import { feature } from '../config.js'
import Icon from '../components/Icon.vue'
import { t } from '../lib/i18n.js'
import { showToast, showToastUnlessSeen } from '../lib/toast.js'

// Emails you get: its own page (from the profile menu, Edit profile and every email's
// footer). How often as three choices, then what to email about. Saves by itself.
const prefs = ref(null)
const status = ref('') // '' | 'saving' | 'saved' | 'error'
const error = ref('')
const errorLine = ref(null)

let saved = null // the choices as the server has them

onMounted(async () => {
  try {
    saved = answered(await api.emailPrefs())
    prefs.value = { ...saved }
  } catch (e) {
    error.value = e.message
  }
})

// One save at a time: a choice made during a save goes in the next one. When a save fails, the
// page goes back to what is saved, so nobody thinks their emails are off while they keep coming.
let saving = false
let changed = false // another choice was made while a save was on its way
let left = false
onBeforeUnmount(() => (left = true))
const choices = ({ frequency, messages, activity, events }) => ({ frequency, messages, activity, events })
async function save(patch) {
  Object.assign(prefs.value, patch)
  if (saving) {
    changed = true
    return
  }
  saving = true
  status.value = 'saving'
  error.value = ''
  do {
    changed = false
    const sent = choices(prefs.value)
    try {
      saved = await send(sent)
      if (changed) continue
      prefs.value = { ...saved }
      status.value = 'saved'
    } catch (e) {
      if (changed) continue // the newer choices are sent next, and hold this one too
      prefs.value = { ...saved }
      status.value = 'error'
      const back = t.__('Your email choices were put back.', 'membuild-community')
      error.value = `${e.message} ${back}`
      if (left) showToast(error.value)
      else showToastUnlessSeen(() => errorLine.value, back) // on a phone the message at the top can be out of sight
    }
  } while (changed)
  saving = false
}
// When the answer got lost, the save may still have worked: ask the server before saying it didn't.
async function send(sent) {
  try {
    return answered(await api.saveEmailPrefs(sent))
  } catch (e) {
    if (e.code !== 'no_answer') throw e
    const now = await api.emailPrefs({ signal: timeLimit(8000) }).catch(() => null)
    if (!now) throw e
    saved = now
    if (JSON.stringify(choices(now)) !== JSON.stringify(sent)) throw e
    return now
  }
}

const OFTEN = [
  { key: 'instant', label: t.__('As it happens', 'membuild-community'), hint: t.__('An email soon after something happens. Never while you’re using the community.', 'membuild-community') },
  { key: 'daily', label: t.__('Once a day', 'membuild-community'), hint: t.__('One short summary each day, only on days something happened.', 'membuild-community') },
  { key: 'off', label: t.__('No emails', 'membuild-community'), hint: t.__('You’ll still see everything under the bell in the community.', 'membuild-community') },
]
const ABOUT = [
  { key: 'messages', label: t.__('Messages', 'membuild-community'), hint: t.__('When someone sends you a private message.', 'membuild-community'), feature: 'messages' },
  { key: 'activity', label: t.__('Comments and replies', 'membuild-community'), hint: t.__('When someone comments on your post or replies to your comment.', 'membuild-community') },
  { key: 'events', label: t.__('Event reminders', 'membuild-community'), hint: t.__('A reminder the day before and an hour before events you said you’re going to.', 'membuild-community'), feature: 'events' },
].filter((a) => !a.feature || feature(a.feature))
</script>

<template>
  <div class="emails">
    <RouterLink :to="{ name: 'profile-edit' }" class="back-link"><Icon name="chevronLeft" :size="18" /> {{ t.__('Edit profile', 'membuild-community') }}</RouterLink>
    <div class="head">
      <h1 class="page-title">{{ t.__('Emails you get', 'membuild-community') }}</h1>
      <span v-if="status === 'saved'" class="status-tag lg ok"><Icon name="check" :size="16" /> {{ t.__('Saved', 'membuild-community') }}</span>
      <span v-else-if="status === 'saving'" class="status-tag lg">{{ t.__('Saving…', 'membuild-community') }}</span>
    </div>
    <p v-if="prefs" class="page-intro">{{ t.sprintf(/* translators: %s: email address */ t.__('Sent to %s. Changes save by themselves.', 'membuild-community'), prefs.email) }}</p>
    <p v-if="error" ref="errorLine" class="error-text" role="alert">{{ error }}</p>

    <template v-if="prefs">
      <p v-if="!prefs.enabled" class="note warn"><Icon name="bell" :size="18" /> {{ t.__('This community doesn’t send emails right now. Your choices are kept for when it does.', 'membuild-community') }}</p>

      <section class="card box">
        <h2>{{ t.__('How often', 'membuild-community') }}</h2>
        <label v-for="o in OFTEN" :key="o.key" class="choice pick-card" :class="{ on: prefs.frequency === o.key }">
          <input type="radio" name="often" :value="o.key" :checked="prefs.frequency === o.key" @change="save({ frequency: o.key })" />
          <span><strong>{{ o.label }}</strong><small>{{ o.hint }}</small></span>
        </label>
      </section>

      <section class="card box">
        <h2>{{ t.__('What to email you about', 'membuild-community') }}</h2>
        <label v-for="a in ABOUT" :key="a.key" class="toggle" :class="{ dim: prefs.frequency === 'off' }">
          <span><strong>{{ a.label }}</strong><small>{{ a.hint }}</small></span>
          <input type="checkbox" class="switch" role="switch" :checked="prefs.frequency !== 'off' && prefs[a.key]" :disabled="prefs.frequency === 'off'" @change="save({ [a.key]: $event.target.checked })" />
        </label>
        <p v-if="prefs.frequency === 'off'" class="note warn"><Icon name="bell" :size="18" /> {{ t.__('Emails are off. Pick “As it happens” or “Once a day” to choose these again.', 'membuild-community') }}</p>
      </section>

      <p class="note"><Icon name="info" :size="18" /> {{ t.__('Password resets and sign-in emails always arrive, even with emails off. Every email also has a link at the bottom to change this.', 'membuild-community') }}</p>
    </template>
  </div>
</template>

<style scoped>
.emails {
  max-width: 760px;
  margin: 0 auto;
  padding: 24px 16px 40px;
}

.head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.box {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-bottom: 20px;
  padding: 28px 30px;
  border-radius: var(--radius-lg);
}

h2 {
  margin: 0 0 8px;
  font-size: var(--fs-3xl);
}

.choice {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 16px 18px;
  border-radius: var(--radius-md);
}

.choice input {
  width: 22px;
  height: 22px;
  margin: 2px 0 0;
  accent-color: var(--accent-text);
}

.choice span,
.toggle span {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.choice strong,
.toggle strong {
  font-size: var(--fs-xl);
}

.choice small,
.toggle small {
  color: var(--text-2);
  font-size: var(--fs-base);
}

.toggle {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 20px;
  padding: 14px 0;
  border-top: 1px solid var(--border);
  cursor: pointer;
}

.toggle:first-of-type {
  border-top: 0;
}

.toggle.dim {
  opacity: 0.5;
  cursor: default;
}






.note {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  margin: 0;
  padding: 14px 18px;
  border-radius: var(--radius-md);
  background: var(--surface-2);
  color: var(--text-2);
  line-height: 1.5;
}

.note :deep(svg) {
  flex: none;
  margin-top: 2px;
}

.note.warn {
  margin: 6px 0 0;
  background: var(--warn-soft);
  color: var(--warn-text);
}

.emails > .note.warn {
  margin-bottom: 20px;
}

@media (max-width: 600px) {
  .box {
    padding: 22px 18px;
  }
}
</style>
