<script setup>
import { computed, defineAsyncComponent, ref, shallowRef } from 'vue'
import { askConfirm } from '../lib/confirm.js'
import { api } from '../api.js'
import { closePoll, commentRemoved, forgetTopicLists, justPosted, removePost, setCoursePin, setPinned, setSaved, takePost, updatePost } from '../stores/feed.js'
import { topicById, topics, topicsShown } from '../lib/topics.js'
import { showToast } from '../lib/toast.js'
import BaseDialog from './BaseDialog.vue'
import { cfg } from '../config.js'
import { timeAgo } from '../lib/time.js'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import RichText from './RichText.vue'
import MediaGrid from './MediaGrid.vue'
import PostActions from './PostActions.vue'
import PollBlock from './PollBlock.vue'
import CommentItem from './CommentItem.vue'
import EventCard from './EventCard.vue'
import CourseLinkCard from './CourseLinkCard.vue'
import { useCourseLink } from '../lib/courseCards.js'
const PostDialog = defineAsyncComponent(() => import('./PostDialog.vue'))
const CreatePostDialog = defineAsyncComponent(() => import('./CreatePostDialog.vue'))
const ReportDialog = defineAsyncComponent(() => import('./ReportDialog.vue'))
import { BACKGROUNDS, FEELINGS } from '../lib/postStyle.js'
import { t } from '../lib/i18n.js'
import { useMenu } from '../lib/useMenu.js'

const props = defineProps({
  post: { type: Object, required: true },
  showPlace: { type: Boolean, default: false }, // a course post outside its lesson: say which lesson
  courseHeader: { type: Boolean, default: false }, // Home: lead with the course, author on its corner
})

// A course without a cover gets the same gradient the Classroom grid gives it.
const coverFallback = (id) => `linear-gradient(135deg, hsl(${(id * 67) % 360} 65% 55%), hsl(${(id * 67 + 50) % 360} 60% 38%))`

// A link to a course shows as a course card under the text, and the link leaves the
// text; the course's name in it is bold. A course this member can't see keeps the link.
const { course: linkedCourse, text: shownText } = useCourseLink(() => props.post.content)

const { open: menu, root: menuRoot, trigger: menuTrigger, list: menuList, toggle: toggleMenu, close: closeMenu, onKeydown: onMenuKey } = useMenu()
const editing = ref(false)
const reporting = ref(false)
const isMine = computed(() => props.post.author?.id === cfg.user.id)
const fresh = computed(() => justPosted.has(props.post.id)) // just put up by this member: “✓ Posted” and a ring for a moment
const canPin = computed(() => cfg.community.isStaff && props.post.type === 'post' && !props.post.pending)
// Moderators put a Home post in the right topic (its author is told). Not course posts or events.
const canMoveTopic = computed(() => cfg.community.isStaff && !props.post.pending && !props.post.course && !props.post.event && topics.items.length > 0)
const movingTopic = ref(null) // the topic id being chosen, while the box is open
const movingBusy = ref(false)
async function moveTopic() {
  movingBusy.value = true
  try {
    const from = topics.items.find((x) => x.id === props.post.topic?.id)
    const saved = await api.moveToTopic(props.post.id, movingTopic.value)
    const to = topics.items.find((x) => x.id === saved.topic?.id)
    if (from !== to) {
      if (from) from.posts = Math.max(0, (from.posts || 0) - 1)
      if (to) to.posts = (to.posts || 0) + 1
    }
    updatePost(props.post.id, { topic: saved.topic })
    forgetTopicLists(props.post.id, saved.topic?.id || 0)
    movingTopic.value = null
  } catch (e) {
    showToast(e.message)
  } finally {
    movingBusy.value = false
  }
}
const inCourse = computed(() => !!props.post.course)
const pinLabel = computed(() =>
  props.post.pin === 'lesson' ? t.__('Pinned to lesson', 'membuild-community') : props.post.pin === 'course' ? t.__('Pinned to course', 'membuild-community') : t.__('Pinned', 'membuild-community'),
)
const staffLabel = computed(() =>
  props.post.staff_role === 'instructor' ? t.__('Instructor', 'membuild-community') : props.post.staff_role === 'moderator' ? t.__('Moderator', 'membuild-community') : '',
)

// Course posts pin to their lesson or to the whole course, never to the feed.
async function pinInCourse(scope) {
  closeMenu()
  try {
    const res = scope ? await api.pinPost(props.post.id, scope) : await api.unpinPost(props.post.id)
    setCoursePin(props.post, scope ? res.pin : null)
  } catch (err) {
    showToast(err.message)
  }
}

async function togglePin() {
  closeMenu()
  const pin = !props.post.pinned
  try {
    await (pin ? api.pinPost(props.post.id) : api.unpinPost(props.post.id))
    setPinned(props.post, pin)
  } catch (err) {
    showToast(err.message)
  }
}

// Saving is private: the writer isn't told and no points move.
async function toggleSaved(on = !props.post.saved) {
  closeMenu()
  try {
    await setSaved(props.post, on)
    if (on) showToast(t.__('Saved', 'membuild-community'), '', { action: { label: t.__('See saved posts', 'membuild-community'), to: { name: 'saved' } } })
    else showToast(t.__('Removed from saved', 'membuild-community'), '', { action: { label: t.__('Undo', 'membuild-community'), run: () => toggleSaved(true) } })
  } catch {
    showToast(on ? t.__('Couldn’t save this post. Try again.', 'membuild-community') : t.__('Couldn’t remove this post from saved. Try again.', 'membuild-community'))
  }
}

async function askClosePoll() {
  closeMenu()
  if (!(await askConfirm({ title: t.__('Close this poll?', 'membuild-community'), text: t.__('Members can’t vote after this. The results stay, and it can’t be opened again.', 'membuild-community'), cancel: t.__('Keep it open', 'membuild-community'), confirm: t.__('Close poll', 'membuild-community') }))) return
  try {
    await closePoll(props.post)
  } catch (err) {
    showToast(err.message)
  }
}

// Hidden for review: it leaves the feed once the dialog closes, so the thank-you message can be read.
let hideAfterReport = false
function reported(res) {
  hideAfterReport = res.hidden
}
function closeReport() {
  reporting.value = false
  if (hideAfterReport) removePost(props.post.id)
}
const feeling = computed(() => FEELINGS[props.post.feeling] || null)
/**
 * "<name> is feeling <emoji> <feeling>." as one translatable sentence, split
 * around its placeholders so the name and the feeling can be styled:
 * [{ text }, { slot: 1 }, …] where slot 1 is the name, 2 the emoji, 3 the feeling.
 */
const nameParts = computed(() => {
  if (!feeling.value) return [{ slot: 1 }]
  const sentence = /* translators: 1: the person's name, 2: an emoji, 3: a feeling, e.g. "happy" */ t.__('%1$s is feeling %2$s %3$s.', 'membuild-community')
  return sentence
    .split(/(%\d\$s)/)
    .filter(Boolean)
    .map((p) => (/^%\d\$s$/.test(p) ? { slot: Number(p[1]) } : { text: p }))
})
const background = computed(() => (props.post.background && !props.post.media.length ? BACKGROUNDS[props.post.background] : null))
const dialog = ref(null) // null | { focusComment: boolean }

// Facebook-style preview under the post: the top comment and its first reply.
// While one of them is being answered it stays, even when a refresh brings another top comment: the
// reply box is under it.
const answered = shallowRef(null) // null | { preview, id }
const preview = computed(() => {
  const now = props.post.preview_comment
  const held = answered.value
  return held && ![now, ...(now?.replies || [])].some((c) => c?.id === held.id) ? held.preview : now
})
const hold = (c, on) => (answered.value = on ? { preview: preview.value, id: c.id } : null)
const previewCount = computed(() => (preview.value ? 1 + preview.value.replies.length : 0))
const moreComments = computed(() => props.post.comments_count > previewCount.value)
let freshRead = 0
// Delete (or, for staff, Remove) in the menu of a comment shown under the post: the same ask as in the opened post.
async function removePreview(c) {
  if (!(await askConfirm({ title: t.__('Delete this comment?', 'membuild-community'), text: t.__('Its replies go with it. This can’t be undone.', 'membuild-community'), confirm: t.__('Delete comment', 'membuild-community'), danger: true }))) return
  const isReply = c.id !== preview.value?.id
  answered.value = null
  const putBack = commentRemoved(props.post.id, c, isReply ? 1 : 1 + (c.replies_count || 0))
  try {
    await api.deleteComment(c.id)
  } catch (err) {
    putBack()
    return showToast(err.message)
  }
  // The card's numbers can be older than the opened post's (a reply added there since), so the
  // server's own count and next preview replace the estimate. If this fails, the estimate stays.
  // Only the newest read counts, so a late answer can't bring back a comment deleted after it.
  const mine = ++freshRead
  api.post(props.post.id).then((fresh) => {
    if (mine === freshRead) updatePost(props.post.id, { comments_count: fresh.comments_count, preview_comment: fresh.preview_comment })
  }).catch(() => {})
}

const open = (focusComment = false) => {
  if (!props.post.pending) dialog.value = { focusComment }
}

async function remove() {
  closeMenu()
  const question = props.post.poll
    ? { title: t.__('Delete this poll?', 'membuild-community'), text: t.__('It’s gone for everyone, with its votes, comments and reactions. This can’t be undone.', 'membuild-community'), confirm: t.__('Delete poll', 'membuild-community') }
    : { title: t.__('Delete this post?', 'membuild-community'), text: t.__('It’s gone for everyone, with its comments and reactions. This can’t be undone.', 'membuild-community'), confirm: t.__('Delete post', 'membuild-community') }
  if (!(await askConfirm({ ...question, danger: true }))) return
  const topicId = props.post.topic?.id
  const restore = takePost(props.post.id)
  try {
    await api.deletePost(props.post.id)
    const inTopic = topicId && topicById(topicId)
    if (inTopic) inTopic.posts = Math.max(0, (inTopic.posts || 0) - 1) // the topic's card counts it straight away
  } catch (err) {
    restore() // the server kept it, so it comes back where it was
    showToast(err.message)
  }
}
</script>

<template>
  <article class="post card" :class="{ pending: post.pending, 'just-posted': fresh, 'menu-open': menu }" :data-post-id="post.id">
    <!-- In Home, a course question leads with the course (its cover as the picture, the author
         tucked on its corner), the way a group post reads in a Facebook home feed. -->
    <header class="head">
      <template v-if="courseHeader && post.course">
      <RouterLink class="course-pic" :to="{ name: 'course', params: { courseId: post.course.id } }" :aria-label="post.course.title">
        <img v-if="post.course.cover" :src="post.course.cover" alt="" />
        <span v-else class="course-fallback" :style="{ background: coverFallback(post.course.id) }"><Icon name="cap" :size="18" /></span>
        <Avatar :user="post.author" :size="22" class="mini" />
      </RouterLink>
      <div class="who">
        <div class="name-line">
          <RouterLink class="name" :to="{ name: 'course', params: { courseId: post.course.id } }">{{ post.course.title }}</RouterLink>
        </div>
        <span class="byline">
          <template v-for="(p, i) in nameParts" :key="i">
            <template v-if="p.slot === 1">
              <RouterLink v-if="post.author" :to="{ name: 'member', params: { id: post.author.id } }" class="by">{{ post.author.name }}</RouterLink>
            </template>
            <span v-else class="feeling"
              ><template v-if="p.slot === 2">{{ feeling.emoji }}</template
              ><strong v-else-if="p.slot === 3">{{ feeling.label }}</strong
              ><template v-else>{{ p.text }}</template></span
            >
          </template>
          <em v-if="post.author?.level" class="lvl" :aria-label="t.sprintf(t.__('Level %d', 'membuild-community'), post.author.level)">{{ post.author.level }}</em>
          <em v-if="staffLabel" class="staff">{{ staffLabel }}</em>
          · <template v-if="post.pending">{{ t.__('Posting…', 'membuild-community') }}</template><strong v-else-if="fresh" class="posted">✓ {{ t.__('Posted', 'membuild-community') }}</strong><template v-else>{{ timeAgo(post.created_at) }}</template><template v-if="post.edited"> · {{ t.__('Edited', 'membuild-community') }}</template>
          <template v-if="post.lesson">
            · {{ t.__('in', 'membuild-community') }}
            <RouterLink class="in-lesson" :to="{ name: 'course', params: { courseId: post.course.id, lessonId: post.lesson.id } }">{{ post.lesson.title }}</RouterLink>
          </template>
        </span>
      </div>
      </template>
      <template v-else>
      <Avatar :user="post.author" :size="40" badge link />
      <div class="who">
        <div class="name-line">
          <template v-for="(p, i) in nameParts" :key="i">
            <template v-if="p.slot === 1">
              <RouterLink v-if="post.author" :to="{ name: 'member', params: { id: post.author.id } }" class="name">{{ post.author.name }}</RouterLink>
            </template>
            <span v-else class="feeling"
              ><template v-if="p.slot === 2">{{ feeling.emoji }}</template
              ><strong v-else-if="p.slot === 3">{{ feeling.label }}</strong
              ><template v-else>{{ p.text }}</template></span
            >
          </template>
        </div>
        <span>
          <em v-if="staffLabel" class="staff">{{ staffLabel }}</em>
          <template v-if="post.pending">{{ t.__('Posting…', 'membuild-community') }}</template><strong v-else-if="fresh" class="posted">✓ {{ t.__('Posted', 'membuild-community') }}</strong><template v-else>{{ timeAgo(post.created_at) }}</template><template v-if="post.edited"> · {{ t.__('Edited', 'membuild-community') }}</template
          ><template v-if="post.topic && topicsShown"> · <RouterLink class="topic-link" :to="{ name: 'feed', query: { topic: post.topic.id } }"><span class="topic-dot" :style="{ background: post.topic.color }" />{{ post.topic.name }}</RouterLink></template>
        </span>
      </div>
      </template>
      <span v-if="post.pinned" class="pin" :title="t.__('Pinned by an admin', 'membuild-community')"><Icon name="pin" :size="14" /> {{ pinLabel }}</span>
      <span v-if="post.saved" class="saved-word" :title="t.__('Saved', 'membuild-community')" :aria-label="t.__('Saved', 'membuild-community')"><Icon name="bookmarkOn" :size="14" /><template v-if="!post.pinned">{{ t.__('Saved', 'membuild-community') }}</template></span>
      <div v-if="!post.pending" :ref="menuRoot" class="menu-wrap">
        <button :ref="menuTrigger" class="icon-btn tap-44" :aria-label="t.__('Post options', 'membuild-community')" aria-haspopup="menu" :aria-expanded="menu" @click="toggleMenu"><Icon name="more" /></button>
        <div v-if="menu" :ref="menuList" class="menu" role="menu" @keydown="onMenuKey">
          <button role="menuitem" class="plain" @click="toggleSaved()"><Icon name="bookmark" :size="18" /> {{ post.saved ? t.__('Unsave', 'membuild-community') : t.__('Save post', 'membuild-community') }}</button>
          <template v-if="canPin && inCourse">
            <button v-if="post.lesson && post.pin !== 'lesson'" role="menuitem" class="plain" @click="pinInCourse('lesson')"><Icon name="pin" :size="18" /> {{ t.__('Pin to lesson', 'membuild-community') }}</button>
            <button v-if="post.pin !== 'course'" role="menuitem" class="plain" @click="pinInCourse('course')"><Icon name="pin" :size="18" /> {{ t.__('Pin to course', 'membuild-community') }}</button>
            <button v-if="post.pin" role="menuitem" class="plain" @click="pinInCourse(null)"><Icon name="pin" :size="18" /> {{ t.__('Unpin post', 'membuild-community') }}</button>
          </template>
          <button v-else-if="canPin" role="menuitem" class="plain" @click="togglePin"><Icon name="pin" :size="18" /> {{ post.pinned ? t.__('Unpin post', 'membuild-community') : t.__('Pin to top', 'membuild-community') }}</button>
          <button v-if="canMoveTopic" role="menuitem" class="plain" @click="closeMenu(); movingTopic = post.topic?.id || 0"><Icon name="hash" :size="18" /> {{ t.__('Change topic', 'membuild-community') }}</button>
          <button v-if="post.poll?.can_close" role="menuitem" class="plain" @click="askClosePoll"><Icon name="lock" :size="18" /> {{ t.__('Close poll', 'membuild-community') }}</button>
          <button v-if="post.can_edit" role="menuitem" class="plain" @click="closeMenu(); editing = true"><Icon name="compose" :size="18" /> {{ t.__('Edit post', 'membuild-community') }}</button>
          <button v-if="post.can_delete" role="menuitem" @click="remove"><Icon name="trash" :size="18" /> {{ t.__('Delete post', 'membuild-community') }}</button>
          <button v-if="!isMine" role="menuitem" class="plain" @click="closeMenu(); reporting = true"><Icon name="flag" :size="18" /> {{ post.type === 'reel' ? t.__('Report reel', 'membuild-community') : t.__('Report post', 'membuild-community') }}</button>
        </div>
      </div>
    </header>

    <!-- In a course's All posts: which lesson the post is about, so it can be opened there. -->
    <RouterLink v-if="showPlace && post.lesson" class="place" :to="{ name: 'course', params: { courseId: post.course.id, lessonId: post.lesson.id } }">
      <Icon name="video" :size="15" /> {{ t.sprintf(/* translators: %s: lesson title */ t.__('In: %s', 'membuild-community'), post.lesson.title) }}
    </RouterLink>
    <RouterLink v-else-if="showPlace && post.course" class="place" :to="{ name: 'course', params: { courseId: post.course.id } }">
      <Icon name="cap" :size="15" /> {{ t.sprintf(/* translators: %s: course title */ t.__('In: %s', 'membuild-community'), post.course.title) }}
    </RouterLink>

    <EventCard v-if="post.event" :post="post" compact />
    <div v-if="background" class="bg-post" :style="{ background }">
      <p>{{ post.content }}</p>
    </div>
    <RichText v-else-if="shownText" class="text" :text="shownText" :strong="linkedCourse?.title" :clamp="320" />
    <CourseLinkCard v-if="linkedCourse && !background" :course="linkedCourse" />

    <MediaGrid v-if="post.media.length && !post.event" class="media" :media="post.media" :reel-link="post.type === 'reel' ? { name: 'reels', query: { id: post.id } } : null" />

    <PollBlock v-if="post.poll" :post="post" />

    <PostActions :post="post" @comment="open(true)" />

    <div v-if="preview" class="preview">
      <button v-if="moreComments" class="more" @click="open(false)">{{ t.__('View more comments', 'membuild-community') }}</button>
      <CommentItem :key="preview.id" :comment="preview" :in-course="inCourse" @answering="hold(preview, $event)" @delete="removePreview" />
      <div v-if="preview.replies.length" class="preview-replies">
        <CommentItem v-for="r in preview.replies" :key="r.id" :comment="r" reply :in-course="inCourse" @answering="hold(r, $event)" @delete="removePreview" />
      </div>
    </div>

    <ReportDialog v-if="reporting" type="post" :reel="post.type === 'reel'" :id="post.id" @close="closeReport" @reported="reported" />
    <CreatePostDialog v-if="editing" :edit="post" @close="editing = false" />
    <BaseDialog v-if="movingTopic !== null" :title="t.__('Change topic', 'membuild-community')" :width="440" @close="movingTopic = null">
      <div class="move">
        <p>{{ t.__('The author is told where you moved it.', 'membuild-community') }}</p>
        <div class="move-list" role="radiogroup" :aria-label="t.__('Topic', 'membuild-community')">
          <label v-for="x in [...topics.items, { id: 0, name: t.__('No topic', 'membuild-community'), color: 'var(--border-strong)' }]" :key="x.id" class="move-choice pick-card" :class="{ on: movingTopic === x.id }">
            <input v-model="movingTopic" type="radio" name="move-topic" :value="x.id" class="sr-only" />
            <span class="topic-dot" :style="{ background: x.color }" />{{ x.name }}
          </label>
        </div>
        <div class="move-act">
          <button type="button" class="btn btn-lg btn-ghost" @click="movingTopic = null">{{ t.__('Cancel', 'membuild-community') }}</button>
          <button type="button" class="btn btn-lg btn-primary" :disabled="movingBusy || movingTopic === (post.topic?.id || 0)" @click="moveTopic">{{ t.__('Move post', 'membuild-community') }}</button>
        </div>
      </div>
    </BaseDialog>
    <PostDialog v-if="dialog" :post="post" :focus-comment="dialog.focusComment" @close="dialog = null" />
  </article>
</template>

<style scoped>
.staff {
  margin-right: 4px;
  padding: 1px 7px;
  border-radius: var(--radius-pill);
  background: var(--accent-soft);
  color: var(--accent-text);
  font-style: normal;
  font-size: var(--fs-xs);
  font-weight: 700;
}

.place {
  display: flex;
  width: fit-content;
  align-items: center;
  gap: 6px;
  max-width: calc(100% - 28px);
  margin: 2px 14px 12px;
  padding: 4px 12px;
  border-radius: var(--radius-pill);
  background: var(--surface-2);
  color: var(--text);
  font-size: var(--fs-md);
  font-weight: 650;
  text-decoration: none;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.place:hover {
  background: var(--border);
}

/* Home: the course is the picture, the author sits on its corner. */
.course-pic {
  position: relative;
  flex: none;
  width: 40px;
  height: 40px;
  border-radius: var(--radius-sm);
  overflow: visible;
}

.course-pic img,
.course-fallback {
  display: grid;
  place-items: center;
  width: 40px;
  height: 40px;
  border-radius: var(--radius-sm);
  object-fit: cover;
  color: var(--on-color);
}

.course-pic .mini {
  position: absolute;
  right: -6px;
  bottom: -5px;
  box-shadow: 0 0 0 2px var(--surface);
  border-radius: var(--radius-pill);
}

.byline {
  display: block;
  font-size: var(--fs-sm);
  color: var(--text-3);
  line-height: 1.35;
}

.byline .by {
  color: var(--text);
  font-weight: 650;
}

.byline .in-lesson {
  color: var(--text-2);
  font-weight: 650;
}

.byline .in-lesson:hover,
.byline .by:hover {
  text-decoration: underline;
}

.byline .lvl {
  display: inline-grid;
  place-items: center;
  min-width: 16px;
  height: 16px;
  margin: 0 2px 0 4px;
  padding: 0 4px;
  border-radius: var(--radius-pill);
  background: var(--accent);
  color: var(--accent-ink);
  font-style: normal;
  font-size: var(--fs-2xs);
  font-weight: 800;
  vertical-align: 1px;
}

.byline .staff {
  margin: 0 2px;
}

.pin {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-left: auto;
  font-size: var(--fs-sm);
  font-weight: 650;
  color: var(--text-3);
  white-space: nowrap;
}

.pin + .menu-wrap,
.saved-word + .menu-wrap,
.pin + .saved-word {
  margin-left: 0;
}

.saved-word {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-left: auto;
  font-size: var(--fs-sm);
  font-weight: 650;
  color: var(--accent-text);
  white-space: nowrap;
}

.name {
  display: inline-flex;
  align-items: center;
  min-height: 24px;
  font-weight: 700;
  color: var(--text);
}

.name:hover {
  text-decoration: underline;
}

.post {
  /* Off-screen posts skip layout and paint, which keeps long feeds smooth. */
  content-visibility: auto;
  contain-intrinsic-size: auto 520px;
}

/* That skipping also clips whatever sticks out, so an open menu turns it off and sits above the next post. */
.post.menu-open {
  content-visibility: visible;
  position: relative;
  z-index: 6;
}

.post.pending {
  opacity: 0.75;
}

/* Inset, because content-visibility clips anything drawn outside the card. */
.post.just-posted {
  box-shadow: inset 0 0 0 3px var(--accent), var(--shadow);
}

@media (prefers-reduced-motion: no-preference) {
  .post {
    transition: box-shadow 0.6s ease;
  }
}

.posted {
  color: var(--ok-text);
}

.head {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 12px 14px 8px;
}

.who {
  display: flex;
  flex-direction: column;
  min-width: 0;
  line-height: 1.25;
}

.who span {
  font-size: var(--fs-sm);
  color: var(--text-3);
}

.menu-wrap {
  position: relative;
  margin-left: auto;
}

.icon-btn {
  display: grid;
  place-items: center;
  width: 36px;
  height: 36px;
  border-radius: 50%;
  color: var(--text-2);
}

.icon-btn:hover {
  background: var(--surface-2);
}

.menu {
  position: absolute;
  right: 0;
  top: 100%;
  z-index: 5;
  width: max-content;
  min-width: 180px;
  max-width: calc(100vw - 32px);
  padding: 6px;
  background: var(--surface);
  border: 1px solid var(--border);
  border-radius: var(--radius-sm);
  box-shadow: var(--shadow-pop);
}

.menu button {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 8px 10px;
  border-radius: var(--radius-xs);
  color: var(--danger-text);
  font-weight: 600;
  text-align: left;
}

.menu button.plain {
  color: var(--text);
}

.menu button:hover {
  background: var(--surface-2);
}

.name-line {
  line-height: 1.3;
}

.feeling {
  color: var(--text-2);
}

.feeling strong {
  color: var(--text);
  font-weight: 650;
}

.text {
  padding: 0 14px 10px;
}

/* Short text on a colored background, big and centered. */
.bg-post {
  display: grid;
  place-items: center;
  min-height: 340px;
  padding: 32px 28px;
  text-align: center;
}

.bg-post p {
  margin: 0;
  color: var(--on-color);
  font-size: var(--fs-7xl);
  font-weight: 700;
  line-height: 1.3;
  text-shadow: 0 1px 2px color-mix(in srgb, var(--scrim) 15%, transparent);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.media {
  overflow: hidden;
}

.preview {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 4px 14px 14px;
}

.more {
  align-self: flex-start;
  font-weight: 650;
  font-size: var(--fs-base);
  color: var(--text-2);
}

.more:hover {
  text-decoration: underline;
}

/* Room to tap on phones (#68): See more and View more comments are 44px rows. */
@media (max-width: 767px) {
  .text :deep(.more) {
    display: flex;
    align-items: center;
    min-height: 44px;
    margin-left: 0;
  }

  .more {
    display: inline-flex;
    align-items: center;
    min-height: 44px;
  }
}

.preview-replies {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin-left: 46px;
}
.topic-link {
  display: inline-flex;
  max-width: 100%;
  overflow-wrap: anywhere; /* a very long topic name */
  align-items: center;
  gap: 5px;
  color: var(--text-2);
  font-weight: 600;
}

.topic-link:hover {
  text-decoration: underline;
}

.topic-dot {
  flex: none;
  width: 8px;
  height: 8px;
  border-radius: var(--radius-pill);
}

.move {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 0 20px 20px;
}

.move p {
  margin: 0;
  color: var(--text-2);
}

.move-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.move-choice {
  display: flex;
  align-items: center;
  gap: 10px;
  min-height: 48px;
  padding: 0 14px;
  border-radius: var(--radius-md);
  font-size: var(--fs-lg);
}

.move-choice .topic-dot {
  width: 10px;
  height: 10px;
}

.move-choice.on {
  font-weight: 700;
}

.move-choice:focus-within {
  outline: 3px solid var(--accent-text);
  outline-offset: 2px;
}

.move-act {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  margin-top: 6px;
}
</style>
