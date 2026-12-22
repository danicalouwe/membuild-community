<script setup>
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { timeAgo } from '../lib/time.js'
import Avatar from './Avatar.vue'
import Icon from './Icon.vue'
import BaseDialog from './BaseDialog.vue'
import RichText from './RichText.vue'
import CourseLinkCard from './CourseLinkCard.vue'
import { useCourseLink } from '../lib/courseCards.js'
import MediaGrid from './MediaGrid.vue'
import PostActions from './PostActions.vue'
import PollBlock from './PollBlock.vue'
import CommentThread from './CommentThread.vue'
import { t } from '../lib/i18n.js'
import { mayLeaveReply } from '../lib/replyBox.js'

// "Name's Post": the post on top, then its full comment thread, with the
// comment box pinned to the bottom. Full-screen on phones.
const props = defineProps({
  post: { type: Object, required: true },
  focusComment: { type: Boolean, default: false },
  highlight: { type: Number, default: 0 }, // a comment to scroll to and flash (a shared link)
})
const emit = defineEmits(['close'])
// A link to a course shows as its card, as in the feed.
const { course: linkedCourse, text: shownText } = useCourseLink(() => props.post.content)

const thread = ref(null)
const body = ref(null)
async function close() {
  if (await mayLeaveReply(body.value)) emit('close')
}
const label = () => t.sprintf(/* translators: %s: the author's name */ t.__("%s's post", 'membuild-community'), props.post.author?.name)
const heading = () => t.sprintf(/* translators: %s: the author's first name. The dialog's heading. */ t.__("%s's Post", 'membuild-community'), props.post.author?.name?.split(' ')[0])

// Following a link to a profile closes the dialog (the page it sits on stays alive in the background).
const route = useRoute()
watch(() => route.path, () => emit('close'))
</script>

<template>
  <BaseDialog :title="heading()" :label="label()" :width="700" :z="80" phone="full" @close="close">
    <div ref="body" class="body">
      <div class="post-head">
        <Avatar :user="post.author" :size="40" badge link />
        <div class="who">
          <RouterLink v-if="post.author" :to="{ name: 'member', params: { id: post.author.id } }" class="author-link"><strong>{{ post.author.name }}</strong></RouterLink>
          <span>{{ timeAgo(post.created_at) }}</span>
          <RouterLink v-if="post.course" class="place" :to="post.lesson ? { name: 'course', params: { courseId: post.course.id, lessonId: post.lesson.id } } : { name: 'course', params: { courseId: post.course.id }, query: { tab: 'discussion' } }">
            <Icon name="cap" :size="13" /> {{ post.lesson ? post.lesson.title : post.course.title }}
          </RouterLink>
        </div>
      </div>
      <RichText v-if="shownText" class="text" :text="shownText" :strong="linkedCourse?.title" />
      <CourseLinkCard v-if="linkedCourse" :course="linkedCourse" @click="emit('close')" />
      <MediaGrid v-if="post.media.length" class="media" :media="post.media" />
      <PollBlock v-if="post.poll" :post="post" roomy />
      <PostActions :post="post" class="actions" @comment="thread?.focus()" />

      <div class="comments">
        <CommentThread ref="thread" :post="post" :autofocus="focusComment" :highlight="highlight" />
      </div>
    </div>
  </BaseDialog>
</template>

<style scoped>
.author-link {
  color: var(--text);
}

.author-link:hover {
  text-decoration: underline;
}

.post-head {
  display: flex;
  gap: 10px;
  align-items: center;
  padding: 14px 16px 8px;
}

.who {
  display: flex;
  flex-direction: column;
  line-height: 1.25;
}

.who span {
  font-size: var(--fs-sm);
  color: var(--text-3);
}

.text {
  padding: 0 16px 10px;
}

.place {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-top: 3px;
  font-size: var(--fs-sm);
  font-weight: 650;
  color: var(--accent-text);
}

.actions {
  border-bottom: 1px solid var(--border);
}

.comments {
  padding: 12px 16px 16px;
}
</style>
