import { reactive } from 'vue'
import { answered, api } from '../api.js'
import { shiftCounts } from '../lib/comments.js'
import { cfg } from '../config.js'

/**
 * One list per feed (latest, hot, reels). Lists live at module level, so
 * switching tabs and coming back shows the same posts instantly.
 */
function createList(params) {
  return reactive({
    params,
    items: [],
    pinned: [], // shown above the feed, from the first page
    cursor: 0,
    page: 1,
    hasMore: true,
    loading: false,
    loaded: false,
    error: null,
    stale: false, // the error is from getting the newest posts again, not from the next page
  })
}

export const lists = {
  // Like Facebook, reels show in the feed as posts too (as well as in the tray and the Reels tab).
  latest: createList({ sort: 'latest', type: 'all' }),
  hot: createList({ sort: 'hot', type: 'all' }),
  reels: createList({ sort: 'latest', type: 'reel' }),
  // The Saved posts page. Its posts are kept in the list when taken off, so Undo restores them in place.
  saved: Object.assign(createList({}), { saved: true }),
}

/**
 * One member's posts, for their profile. Kept with the other lists so edits
 * and deletes reach it too. Only the most recently visited profiles stay
 * cached, so browsing many members doesn't keep every list in memory.
 */
const MEMBER_LISTS = 10
const memberKeys = []
export function memberList(userId) {
  const key = `member-${userId}`
  lists[key] ??= createList({ sort: 'latest', type: 'all', author: userId })
  const at = memberKeys.indexOf(key)
  if (at !== -1) memberKeys.splice(at, 1)
  memberKeys.push(key)
  while (memberKeys.length > MEMBER_LISTS) delete lists[memberKeys.shift()]
  return lists[key]
}

/**
 * A course discussion: one lesson's posts, or a whole course's (its Discussion
 * tab). Kept with the other lists, so edits, deletes, reactions and new posts
 * reach it too. `place` is { course, lesson }; params are { sort, q }.
 */
const DISCUSSION_LISTS = 12
const discussionKeys = []
export function discussionList(place, params) {
  const key = `talk-${place.course}-${place.lesson || 0}-${params.sort}-${params.q || ''}`
  if (!lists[key]) {
    lists[key] = createList(params)
    lists[key].place = place
  }
  const at = discussionKeys.indexOf(key)
  if (at !== -1) discussionKeys.splice(at, 1)
  discussionKeys.push(key)
  while (discussionKeys.length > DISCUSSION_LISTS) delete lists[discussionKeys.shift()]
  return lists[key]
}

/** Home filtered to one topic, sorted Latest or Popular. A few stay cached, like the other lists. */
const TOPIC_LISTS = 12
const topicKeys = []
export function topicList(topicId, sort) {
  const key = `topic-${topicId}-${sort}`
  lists[key] ??= createList({ sort, type: 'all', topic: topicId })
  const at = topicKeys.indexOf(key)
  if (at !== -1) topicKeys.splice(at, 1)
  topicKeys.push(key)
  while (topicKeys.length > TOPIC_LISTS) delete lists[topicKeys.shift()]
  return lists[key]
}

/** A post moved to another topic: it leaves the old topic's lists now, and the new topic's lists load again when next shown. */
export function forgetTopicLists(postId, toTopic) {
  for (const key of Object.keys(lists)) {
    if (!key.startsWith('topic-')) continue
    if (postId && !key.startsWith(`topic-${toTopic}-`)) {
      lists[key].items = lists[key].items.filter((p) => p.id !== postId)
      lists[key].pinned = lists[key].pinned.filter((p) => p.id !== postId)
      continue
    }
    delete lists[key]
    const at = topicKeys.indexOf(key)
    if (at !== -1) topicKeys.splice(at, 1)
  }
}

/** The Events tab: 'upcoming' or 'past', soonest or newest first. Events are posts, so edits and RSVPs reach them here too. */
export function eventList(when) {
  const key = `events-${when}`
  if (!lists[key]) {
    lists[key] = createList({ when })
    lists[key].events = when
  }
  return lists[key]
}

const fetchPage = (list, params) =>
  list.saved
    ? api.saved({ cursor: params.cursor })
    : list.events
    ? api.events({ when: list.events, page: params.page })
    : list.place
    ? list.place.lesson
      ? api.lessonPosts(list.place.lesson, { sort: params.sort, q: params.q || undefined, page: params.page })
      : api.coursePosts(list.place.course, { sort: params.sort, q: params.q || undefined, page: params.page })
    : api.feed(params)
const paged = (list) => !!list.place || !!list.events || list.params.sort === 'hot'

export async function loadMore(list) {
  if (list.loading || !list.hasMore) return
  list.loading = true
  list.error = null
  list.stale = false
  try {
    const res = answered(await fetchPage(list, { ...list.params, cursor: list.cursor || undefined, page: list.page }))
    if (res.pinned && !list.cursor && list.page <= 1) list.pinned = res.pinned
    const seen = new Set(list.items.map((p) => p.id))
    list.items.push(...res.items.filter((p) => !seen.has(p.id)))
    list.cursor = res.next_cursor || 0
    list.page = res.next_page || list.page
    list.hasMore = paged(list) ? !!res.next_page : !!res.next_cursor
    list.loaded = true
  } catch (err) {
    list.error = err.message
  } finally {
    list.loading = false
  }
}

/**
 * Reloads from the top, keeping the old items on screen until the new ones
 * arrive. Resolves true when it actually reloaded (not busy, no error).
 */
export async function refresh(list) {
  if (list.loading) return false
  list.loading = true
  try {
    const res = answered(await fetchPage(list, { ...list.params, page: 1 }))
    list.items = res.items
    if (res.pinned) list.pinned = res.pinned
    list.cursor = res.next_cursor || 0
    list.page = res.next_page || 1
    list.hasMore = paged(list) ? !!res.next_page : !!res.next_cursor
    list.loaded = true
    list.error = null
    list.stale = false
    return true
  } catch (err) {
    list.error = err.message
    list.stale = true
    return false
  } finally {
    list.loading = false
  }
}

/** The same post can sit in several lists; apply a change to every copy. */
export function updatePost(id, patch) {
  const seen = new Set()
  for (const list of Object.values(lists)) {
    for (const post of [...list.items, ...list.pinned].filter((p) => p.id === id)) {
      if (seen.has(post)) continue // one post in two lists (a post just written: Home, its topic, the writer's profile) changes once
      seen.add(post)
      Object.assign(post, typeof patch === 'function' ? patch(post) : patch)
    }
  }
  for (const post of standalone) {
    if (post.id === id && !seen.has(post)) Object.assign(post, typeof patch === 'function' ? patch(post) : patch)
  }
}

/**
 * A comment (or a reply) is being deleted: the post's count drops by `removed`, and the preview
 * under the post (Home, also behind the opened post) loses it. Returns a function that puts it
 * all back, for when the server refuses.
 */
export function commentRemoved(postId, comment, removed) {
  const undo = []
  updatePost(postId, (p) => {
    const pc = p.preview_comment
    const patch = { comments_count: Math.max(0, p.comments_count - removed) }
    if (pc?.id === comment.id) {
      patch.preview_comment = null
    } else if (pc && (comment.parent_id === pc.id || pc.replies?.some((r) => r.id === comment.id))) {
      // A reply to the comment in the preview, shown there or not. A new preview rather than a changed one:
      // two copies of a post can share one preview, and the old one goes back whole.
      patch.preview_comment = { ...pc, replies: (pc.replies || []).filter((r) => r.id !== comment.id), replies_count: Math.max(0, (pc.replies_count || 0) - 1) }
    }
    if ('preview_comment' in patch) undo.push(() => (p.preview_comment = pc))
    return patch
  })
  return () => {
    undo.forEach((put) => put())
    updatePost(postId, (p) => ({ comments_count: p.comments_count + removed }))
  }
}

/** A reply was saved: the post's count, and its card's preview when it's under the comment shown there. */
export function replyAdded(postId, reply) {
  updatePost(postId, (p) => {
    const pc = p.preview_comment
    const patch = { comments_count: p.comments_count + 1 }
    if (pc?.id === reply.parent_id && !pc.replies?.some((r) => r.id === reply.id)) {
      patch.preview_comment = { ...pc, replies: [...(pc.replies || []), reply], replies_count: (pc.replies_count || 0) + 1 }
    }
    return patch
  })
}

/**
 * Posts shown on their own page (an event), outside any list, still get
 * every update. A page registers its post while it's open.
 */
const standalone = new Set()
export function watchPost(post) {
  standalone.add(post)
  return () => standalone.delete(post)
}

export function insertPost(post) {
  if (post.event) return // events are added to the Events tab by the dialog, in date order
  if (post.course) {
    // A course post goes to the top of its lesson and of its course's Discussion tab (not search results).
    for (const list of Object.values(lists)) {
      const p = list.place
      if (p && !list.params.q && p.course === post.course.id && (!p.lesson || p.lesson === post.lesson?.id)) list.items.unshift(post)
    }
    return
  }
  ;(post.type === 'reel' ? lists.reels : lists.latest).items.unshift(post)
  if (post.topic) lists[`topic-${post.topic.id}-latest`]?.items.unshift(post) // and its topic, when that's been opened
  lists[`member-${post.author?.id}`]?.items.unshift(post) // and the top of the writer's own profile
}

/** Posts the member has just put up: they show “✓ Posted” and a ring for a few seconds. */
export const justPosted = reactive(new Set())
export function markPosted(id) {
  justPosted.add(id)
  setTimeout(() => justPosted.delete(id), 3000)
}

export function replacePost(localKey, post) {
  for (const list of Object.values(lists)) {
    const i = list.items.findIndex((p) => p.localKey === localKey)
    if (i !== -1) list.items.splice(i, 1, post)
  }
}

/**
 * Removes a post everywhere at once (an optimistic delete) and returns a
 * function that puts it back in the same spots, should the server refuse.
 */
export function takePost(id) {
  const spots = []
  for (const list of Object.values(lists)) {
    for (const key of ['items', 'pinned']) {
      const i = list[key].findIndex((p) => p.id === id)
      if (i !== -1) spots.push({ list, key, i, post: list[key][i] })
    }
  }
  removePost(id)
  return () => {
    for (const { list, key, i, post } of spots) {
      if (!list[key].some((p) => p.id === id)) list[key].splice(Math.min(i, list[key].length), 0, post)
    }
  }
}

export function removePost(idOrKey) {
  for (const list of Object.values(lists)) {
    list.items = list.items.filter((p) => p.id !== idOrKey && p.localKey !== idOrKey)
    list.pinned = list.pinned.filter((p) => p.id !== idOrKey)
  }
}

/**
 * Tapping a reaction updates the screen immediately. The server's answer is
 * then applied, or the change is rolled back if the request fails.
 */
export async function setReaction(post, type) {
  const before = { my_reaction: post.my_reaction, reactions_count: post.reactions_count, top_reactions: [...post.top_reactions], reaction_counts: { ...(post.reaction_counts || {}) } }
  const removing = type === null
  const optimistic = {
    my_reaction: type,
    reactions_count: post.reactions_count + (removing ? -1 : before.my_reaction ? 0 : 1),
    top_reactions: removing
      ? before.top_reactions
      : [type, ...before.top_reactions.filter((r) => r !== type)].slice(0, 3),
    reaction_counts: shiftCounts(before.reaction_counts, before.my_reaction, type),
  }
  updatePost(post.id, optimistic)
  try {
    const res = removing ? await api.unreact(post.id) : await api.react(post.id, type)
    updatePost(post.id, res)
  } catch {
    updatePost(post.id, before)
  }
}

/** Keeps the post in hand right too, when it's open on its own outside any list (a shared link). */
function applyToPost(post, patch) {
  updatePost(post.id, patch)
  Object.assign(post, patch)
}

/** Save post / Unsave: shows at once, and goes back if the server refuses. */
export async function setSaved(post, on) {
  applyToPost(post, { saved: on })
  try {
    await (on ? api.savePost(post.id) : api.unsavePost(post.id))
  } catch (err) {
    applyToPost(post, { saved: !on })
    throw err
  }
}

/** A vote: the tick shows at once; the totals come from the server's answer. */
export async function setVote(post, optionId) {
  const before = post.poll
  applyToPost(post, { poll: { ...before, my_vote: optionId } })
  try {
    applyToPost(post, { poll: await api.vote(post.id, optionId) })
  } catch (err) {
    applyToPost(post, { poll: before })
    throw err
  }
}

/** Closes a poll for good. */
export async function closePoll(post) {
  applyToPost(post, { poll: await api.closePoll(post.id) })
}

/**
 * Pins in a course: 'lesson' (top of its lesson), 'course' (top of the
 * Discussion tab and of its lesson) or null. Moves every copy to match.
 */
export function setCoursePin(post, pin) {
  for (const list of Object.values(lists)) {
    if (!list.place || list.params.q) continue
    const copy = list.items.find((p) => p.id === post.id) || list.pinned.find((p) => p.id === post.id)
    if (!copy) continue
    Object.assign(copy, { pin, pinned: !!pin })
    const pinnedHere = list.place.lesson ? !!pin : pin === 'course'
    list.items = list.items.filter((p) => p.id !== post.id)
    list.pinned = list.pinned.filter((p) => p.id !== post.id)
    if (pinnedHere) list.pinned.unshift(copy)
    else list.items.unshift(copy)
  }
  Object.assign(post, { pin, pinned: !!pin })
}

/** Going / Interested on an event (null takes it back): shows at once, then the server's counts. */
export async function setRsvp(post, status) {
  const before = { ...post.event }
  const me = { id: cfg.user.id, name: cfg.user.name, avatar: cfg.user.avatar, level: cfg.user.level }
  const faces = before.faces.filter((u) => u.id !== me.id)
  updatePost(post.id, {
    event: {
      ...before,
      my_rsvp: status,
      going_count: before.going_count + (status === 'going' ? 1 : 0) - (before.my_rsvp === 'going' ? 1 : 0),
      interested_count: before.interested_count + (status === 'interested' ? 1 : 0) - (before.my_rsvp === 'interested' ? 1 : 0),
      faces: status === 'going' ? [me, ...faces].slice(0, 3) : faces,
    },
  })
  try {
    const res = status ? await api.rsvp(post.id, status) : await api.unrsvp(post.id)
    updatePost(post.id, (p) => ({ event: { ...p.event, ...res } }))
  } catch (err) {
    updatePost(post.id, { event: before })
    throw err
  }
}

/** "Helpful" on a course post: shows at once, then the server's count. */
export async function setHelpful(post, on) {
  const before = { my_helpful: post.my_helpful, helpful_count: post.helpful_count }
  updatePost(post.id, { my_helpful: on, helpful_count: Math.max(0, post.helpful_count + (on ? 1 : -1)) })
  try {
    updatePost(post.id, await (on ? api.helpful(post.id) : api.unhelpful(post.id)))
  } catch (err) {
    updatePost(post.id, before)
    throw err
  }
}

/**
 * Pinning moves a post between the timeline and the pinned spot at the top: on Home's two lists
 * always, and on a topic's own lists when they hold the post (a topic's page shows its pinned
 * posts on top too). Copies anywhere else just learn the new state, so their menu offers the
 * right one of Pin to top and Unpin post.
 */
export function setPinned(post, pinned) {
  for (const [key, list] of Object.entries(lists)) {
    const found = list.items.find((p) => p.id === post.id) || list.pinned.find((p) => p.id === post.id)
    if (found) found.pinned = pinned
    const home = list === lists.latest || list === lists.hot
    if (!home && !(found && key.startsWith('topic-'))) continue
    const copy = found || post
    copy.pinned = pinned
    if (pinned) {
      list.items = list.items.filter((p) => p.id !== post.id)
      if (!list.pinned.some((p) => p.id === post.id)) list.pinned.unshift(copy)
    } else if (list.pinned.some((p) => p.id === post.id)) {
      // Back at the top of the timeline, as in a course (setCoursePin), so it doesn't look deleted.
      list.pinned = list.pinned.filter((p) => p.id !== post.id)
      if (list.loaded && !list.items.some((p) => p.id === post.id)) list.items.unshift(copy)
    }
  }
  post.pinned = pinned
}
