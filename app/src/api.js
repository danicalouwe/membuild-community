import { cfg } from './config.js'
import { t } from './lib/i18n.js'

// Works with pretty permalinks (/wp-json/...) and plain ones (?rest_route=...).
function url(path, params) {
  const base = cfg.restUrl.replace(/\/$/, '') + path
  const query = params
    ? Object.entries(params)
        .filter(([, v]) => v !== undefined && v !== null && v !== '')
        .map(([k, v]) => `${encodeURIComponent(k)}=${encodeURIComponent(v)}`)
        .join('&')
    : ''
  if (!query) return base
  return base + (base.includes('?') ? '&' : '?') + query
}

export class ApiError extends Error {
  constructor(message, status, code) {
    super(message)
    this.status = status
    this.code = code
  }
}

// No answer at all: the browser's own words ("Failed to fetch", "signal timed out") mean nothing to a member.
export function noAnswerError() {
  return new ApiError(t.__('No answer from the server. Check your connection and try again.', 'membuild-community'), 0, 'no_answer')
}
// An answer that isn't JSON (a PHP warning printed before it) comes back as null: no answer worth showing.
export function answered(res) {
  if (!res) throw noAnswerError()
  return res
}
const plainFailure = (signal) => (e) => {
  throw signal?.timedOut || e?.name === 'TimeoutError' || e instanceof TypeError ? noAnswerError() : e
}

// A signal that gives up after this long. Older iPhones (before iOS 16) have no AbortSignal.timeout.
export function timeLimit(ms) {
  if (AbortSignal.timeout) return AbortSignal.timeout(ms)
  const limit = new AbortController()
  setTimeout(() => {
    limit.signal.timedOut = true
    limit.abort()
  }, ms)
  return limit.signal
}

async function send(path, { method = 'GET', params, body, raw, signal } = {}) {
  const headers = { 'X-WP-Nonce': cfg.nonce }
  let payload
  if (raw !== undefined) {
    headers['Content-Type'] = 'application/octet-stream'
    payload = raw
  } else if (body !== undefined) {
    headers['Content-Type'] = 'application/json'
    payload = JSON.stringify(body)
  }

  const res = await fetch(url(path, params), { method, headers, body: payload, signal, credentials: 'same-origin' }).catch(plainFailure(signal))
  // The server sends a fresh nonce with every response, so a tab left open
  // for days keeps a valid one as long as it keeps talking to the server.
  const fresh = res.headers.get('X-WP-Nonce')
  if (fresh) cfg.nonce = fresh
  // An answer that isn't JSON counts as empty, but a stall while reading it is still a stall.
  const data = await res.json().catch((e) => {
    if (e?.name === 'AbortError' || e?.name === 'TimeoutError') throw e
    return null
  }).catch(plainFailure(signal))
  return { res, data }
}

// One shared refresh, so a burst of expired requests asks for a nonce once.
let refreshing = null
function refreshNonce() {
  const signal = timeLimit(15000) // a stalled connection never fails on its own, and others wait on this
  refreshing ??= fetch(cfg.ajaxUrl, {
    method: 'POST',
    credentials: 'same-origin',
    body: new URLSearchParams({ action: 'mbcom_nonce' }),
    signal,
  })
    .then((r) => r.json())
    .catch(plainFailure(signal))
    .then((json) => {
      if (!json?.success || !json.data?.nonce) throw new Error('nonce')
      cfg.nonce = json.data.nonce
    })
    .finally(() => {
      refreshing = null
    })
  return refreshing
}

const expired = (res, data) => res.status === 403 && data?.code === 'rest_cookie_invalid_nonce'

function failure(res, data) {
  const generic = /* translators: %d: HTTP status code, e.g. 500 */ t.__('Something went wrong (error %d). Please try again.', 'membuild-community')
  const err = new ApiError(data?.message || t.sprintf(generic, res.status), res.status, data?.code)
  if (data?.data?.details) err.details = data.data.details // the raw cause, for a "details" link
  if (data?.data?.media_ids) err.mediaIds = data.data.media_ids // which photos can't be used
  if (data?.data?.fields) err.fields = data.data.fields // field → what to fix, shown under each field
  return err
}

export async function request(path, options = {}) {
  let { res, data } = await send(path, options)
  if (expired(res, data)) {
    // The page sat open past the nonce's lifetime: get a new one and retry once.
    try {
      if (!cfg.ajaxUrl) throw new Error('no ajax url')
      await refreshNonce()
      ;({ res, data } = await send(path, options))
    } catch (e) {
      if (e?.name === 'AbortError' || e?.code === 'no_answer') throw e // not an expired session
    }
    if (expired(res, data)) {
      throw new ApiError(t.__('Your session expired. Reload the page to continue.', 'membuild-community'), res.status, data.code)
    }
  }
  if (!res.ok) throw failure(res, data)
  return data
}

/**
 * Course saves still on their way (the course builder sends what's waiting when it closes):
 * loading a course, or the list of them, waits for them first, so nothing (a page, a theme's
 * page, the next-course card) shows the name from before.
 */
const courseSaves = {} // course id → its saves on their way
export function noteCourseSave(id, p) {
  const all = Promise.all([courseSaves[id], p.catch(() => {})])
  courseSaves[id] = all
  all.then(() => courseSaves[id] === all && delete courseSaves[id])
}
const courseSavesDone = (id) => Promise.all(id ? [courseSaves[id]] : Object.values(courseSaves))

export const api = {
  feed: (params, signal) => request('/feed', { params, signal }),
  post: (id) => request(`/posts/${id}`),
  createPost: (body) => request('/posts', { method: 'POST', body }),
  deletePost: (id) => request(`/posts/${id}`, { method: 'DELETE' }),
  report: (body) => request('/reports', { method: 'POST', body }),
  modReports: (status = 'open', page = 1) => request('/moderation/reports', { params: { status, page } }),
  resolveReport: (type, id, action) => request(`/moderation/reports/${type}/${id}`, { method: 'POST', body: { action } }),
  restricted: (page = 1) => request('/moderation/members', { params: { page } }),
  restrict: (userId, body) => request(`/members/${userId}/restriction`, { method: 'POST', body }),
  blocks: () => request('/blocks'),
  block: (userId) => request(`/members/${userId}/block`, { method: 'PUT' }),
  unblock: (userId) => request(`/members/${userId}/block`, { method: 'DELETE' }),
  pinPost: (id, scope) => request(`/posts/${id}/pin`, { method: 'PUT', body: scope ? { scope } : undefined }), // scope: 'lesson' | 'course' for course posts
  unpinPost: (id) => request(`/posts/${id}/pin`, { method: 'DELETE' }),
  updatePost: (id, body) => request(`/posts/${id}`, { method: 'PUT', body }),
  members: (params) => request('/members', { params }),
  member: (id) => request(`/members/${id}`),
  updateProfile: (body) => request('/me/profile', { method: 'PUT', body }),
  react: (id, type) => request(`/posts/${id}/reaction`, { method: 'PUT', body: { type } }),
  unreact: (id) => request(`/posts/${id}/reaction`, { method: 'DELETE' }),
  postReactions: (id, { type = '', page = 1 } = {}) => request(`/posts/${id}/reactions`, { params: { type, page } }),
  share: (id) => request(`/posts/${id}/share`, { method: 'POST' }),
  saved: (params) => request('/saved', { params }),
  savePost: (id) => request(`/posts/${id}/save`, { method: 'PUT' }),
  unsavePost: (id) => request(`/posts/${id}/save`, { method: 'DELETE' }),
  vote: (id, optionId) => request(`/posts/${id}/vote`, { method: 'PUT', body: { option_id: optionId } }),
  closePoll: (id) => request(`/posts/${id}/poll/close`, { method: 'POST' }),
  embed: (url) => request('/media/embed', { method: 'POST', body: { url } }),
  // Access groups: who can open which course (admins).
  groups: () => request('/groups'),
  createGroup: (body) => request('/groups', { method: 'POST', body }),
  updateGroup: (id, body) => request(`/groups/${id}`, { method: 'PUT', body }),
  deleteGroup: (id) => request(`/groups/${id}`, { method: 'DELETE' }),
  // Topics: labels on posts that Home filters by (admins make them; moderators move posts).
  topics: () => request('/topics'),
  createTopic: (body) => request('/topics', { method: 'POST', body }),
  updateTopic: (id, body) => request(`/topics/${id}`, { method: 'PUT', body }),
  deleteTopic: (id, moveTo = 0) => request(`/topics/${id}`, { method: 'DELETE', params: { move_to: moveTo } }),
  orderTopics: (ids) => request('/topics/order', { method: 'PUT', body: { ids } }),
  moveToTopic: (postId, topicId) => request(`/posts/${postId}/topic`, { method: 'PUT', body: { topic_id: topicId } }),
  // Import (admins): another community plugin on this site, or members from a spreadsheet.
  importState: () => request('/import'),
  importCheck: (body) => request('/import/check', { method: 'POST', body }),
  importStart: (body) => request('/import/start', { method: 'POST', body }),
  importPause: () => request('/import/pause', { method: 'POST' }),
  importResume: () => request('/import/resume', { method: 'POST' }),
  importUndo: (id) => request('/import/undo', { method: 'POST', body: id ? { id } : undefined }),
  importImpact: (id) => request('/import/impact', { params: { id } }),
  importDismiss: () => request('/import/dismiss', { method: 'POST' }),
  importEmail: () => request('/import/email', { method: 'POST' }),
  importFile: (file) => request('/import/file', { method: 'POST', params: { name: file.name }, raw: file }),
  groupMembers: (id) => request(`/groups/${id}/members`),
  addToGroup: (id, userIds) => request(`/groups/${id}/members`, { method: 'POST', body: { user_ids: userIds } }),
  removeFromGroup: (id, userId) => request(`/groups/${id}/members/${userId}`, { method: 'DELETE' }),
  memberGroups: (userId) => request(`/members/${userId}/groups`),
  setMemberGroups: (userId, groupIds) => request(`/members/${userId}/groups`, { method: 'PUT', body: { group_ids: groupIds } }),

  courses: () => courseSavesDone().then(() => request('/courses')),
  course: (id) => courseSavesDone(id).then(() => request(`/courses/${id}`)),
  privacy: () => request('/me/privacy'),
  savePrivacy: (body) => request('/me/privacy', { method: 'PUT', body }),
  twoStep: () => request('/me/two-step'),
  twoStepDo: (body) => request('/me/two-step', { method: 'POST', body }),
  twoStepStatus: () => request('/settings/two-step'),
  twoStepSwitch: (on) => request('/settings/two-step', { method: 'POST', body: { on } }),
  courseMap: (id) => request(`/courses/${id}/map`),
  createCourse: (body) => request('/courses', { method: 'POST', body }),
  updateCourse: (id, body) => request(`/courses/${id}`, { method: 'PUT', body }),
  deleteCourse: (id) => request(`/courses/${id}`, { method: 'DELETE' }),
  updateStructure: (id, modules) => request(`/courses/${id}/structure`, { method: 'PUT', body: { modules } }),
  createModule: (courseId, title) => request(`/courses/${courseId}/modules`, { method: 'POST', body: { title } }),
  updateModule: (id, title) => request(`/modules/${id}`, { method: 'PUT', body: { title } }),
  deleteModule: (id) => request(`/modules/${id}`, { method: 'DELETE' }),
  createLesson: (moduleId, title) => request(`/modules/${moduleId}/lessons`, { method: 'POST', body: { title } }),
  lesson: (id) => request(`/lessons/${id}`),
  updateLesson: (id, body) => request(`/lessons/${id}`, { method: 'PUT', body }),
  deleteLesson: (id) => request(`/lessons/${id}`, { method: 'DELETE' }),
  completeLesson: (id) => request(`/lessons/${id}/complete`, { method: 'POST' }),
  uncompleteLesson: (id) => request(`/lessons/${id}/complete`, { method: 'DELETE' }),
  courseResources: (id) => request(`/courses/${id}/resources`),
  // Quizzes: one per lesson. Members take it (right answers are checked on the server); admins edit it.
  quiz: (lessonId) => request(`/lessons/${lessonId}/quiz`),
  answerQuiz: (lessonId, body) => request(`/lessons/${lessonId}/quiz/answer`, { method: 'POST', body }),
  quizAnswers: (lessonId) => request(`/lessons/${lessonId}/quiz/answers`),
  quizEdit: (lessonId) => request(`/lessons/${lessonId}/quiz/edit`),
  createQuiz: (lessonId) => request(`/lessons/${lessonId}/quiz/edit`, { method: 'POST' }),
  updateQuiz: (lessonId, body) => request(`/lessons/${lessonId}/quiz/edit`, { method: 'PUT', body }),
  deleteQuiz: (lessonId) => request(`/lessons/${lessonId}/quiz/edit`, { method: 'DELETE' }),
  addQuestion: (quizId, body) => request(`/quizzes/${quizId}/questions`, { method: 'POST', body }),
  orderQuestions: (quizId, ids) => request(`/quizzes/${quizId}/order`, { method: 'PUT', body: { ids } }),
  updateQuestion: (id, body) => request(`/quiz-questions/${id}`, { method: 'PUT', body }),
  deleteQuestion: (id) => request(`/quiz-questions/${id}`, { method: 'DELETE' }),
  // Certificates: given when a course is finished (Settings › Certificates).
  memberCertificates: (memberId) => request(`/members/${memberId}/certificates`),
  courseCertificate: (courseId) => request(`/courses/${courseId}/certificate`),
  removeCertificate: (id) => request(`/certificates/${id}`, { method: 'DELETE' }),
  // Events: a live call, a Q&A, a workshop. Each one is also a post.
  events: (params) => request('/events', { params }),
  createEvent: (body) => request('/events', { method: 'POST', body }),
  updateEvent: (id, body) => request(`/events/${id}`, { method: 'PUT', body }),
  cancelEvent: (id, which) => request(`/events/${id}/cancel`, { method: 'POST', body: which ? { which } : undefined }),
  rsvp: (id, status) => request(`/events/${id}/rsvp`, { method: 'PUT', body: { status } }),
  unrsvp: (id) => request(`/events/${id}/rsvp`, { method: 'DELETE' }),
  eventGoing: (id) => request(`/events/${id}/going`),
  // Course discussions: posts under a lesson, or across the whole course.
  lessonPosts: (id, params) => request(`/lessons/${id}/posts`, { params }),
  coursePosts: (id, params, signal) => request(`/courses/${id}/posts`, { params, signal }),
  helpful: (id) => request(`/posts/${id}/helpful`, { method: 'PUT' }),
  unhelpful: (id) => request(`/posts/${id}/helpful`, { method: 'DELETE' }),
  chooseBest: (postId, commentId) => request(`/posts/${postId}/best`, { method: 'PUT', body: { comment_id: commentId } }),
  clearBest: (postId) => request(`/posts/${postId}/best`, { method: 'DELETE' }),
  comments: (postId, { sort = 'relevant', page = 1 } = {}) => request(`/posts/${postId}/comments`, { params: { sort, page } }),
  replies: (commentId) => request(`/comments/${commentId}/replies`),
  comment: (id) => request(`/comments/${id}`),
  createComment: (postId, content, { parentId, replyToUserId, mediaId } = {}) =>
    request(`/posts/${postId}/comments`, {
      method: 'POST',
      body: { content, parent_id: parentId || undefined, reply_to_user_id: replyToUserId ?? undefined, media_id: mediaId || undefined },
    }),
  updateComment: (id, content) => request(`/comments/${id}`, { method: 'PUT', body: { content } }),
  deleteComment: (id) => request(`/comments/${id}`, { method: 'DELETE' }),
  reactComment: (id, type) => request(`/comments/${id}/reaction`, { method: 'PUT', body: { type } }),
  unreactComment: (id) => request(`/comments/${id}/reaction`, { method: 'DELETE' }),
  meStats: () => request('/me/stats'),
  notifications: (filter = 'all', page = 1) => request('/notifications', { params: { filter, page } }),
  notificationsSeen: () => request('/notifications/seen', { method: 'POST' }),
  readNotification: (id) => request(`/notifications/${id}/read`, { method: 'POST' }),
  readAllNotifications: () => request('/notifications/read-all', { method: 'POST' }),
  // { filter: all|unread|groups, search, before, before_id } — the last two for the next page.
  inbox: (params = {}) => request('/messages/threads', { params }),
  startChat: (userIds, title) => request('/messages/threads', { method: 'POST', body: { user_ids: userIds, title } }),
  chat: (id) => request(`/messages/threads/${id}`),
  renameChat: (id, title) => request(`/messages/threads/${id}`, { method: 'PUT', body: { title } }),
  leaveChat: (id) => request(`/messages/threads/${id}/leave`, { method: 'POST' }),
  muteChat: (id, on) => request(`/messages/threads/${id}/mute`, { method: on ? 'PUT' : 'DELETE' }),
  chatMessages: (id, before) => request(`/messages/threads/${id}/messages`, { params: { before } }),
  sendMessage: (id, body, signal) => request(`/messages/threads/${id}/messages`, { method: 'POST', body, signal }),
  markRead: (id, messageId) => request(`/messages/threads/${id}/read`, { method: 'POST', body: { message_id: messageId } }),
  typing: (id) => request(`/messages/threads/${id}/typing`, { method: 'POST' }),
  unsend: (id) => request(`/messages/${id}`, { method: 'DELETE' }),
  reactMessage: (id, type) => request(`/messages/${id}/reaction`, { method: 'PUT', body: { type } }),
  unreactMessage: (id) => request(`/messages/${id}/reaction`, { method: 'DELETE' }),
  pulse: (threads, feedSince, active) => request('/messages/pulse', { params: { threads, feed_since: feedSince, active: active ? 1 : undefined } }),
  settings: () => request('/settings'),
  saveAppIcon: (mediaId) => request('/settings/app-icon', { method: 'PUT', body: { media_id: mediaId } }),
  testVideo: () => request('/settings/test-video', { method: 'POST' }),
  checkGifKey: (key) => request('/settings/gifs/check', { method: 'POST', body: { key } }),
  starterPages: () => request('/starter-pages'),
  makeStarterPages: (body) => request('/starter-pages', { method: 'POST', body }),
  removeStarterPages: () => request('/starter-pages', { method: 'DELETE' }),
  starterLook: (body) => request('/starter-pages/look', { method: 'POST', body }),
  starterParts: () => request('/starter-pages/parts', { method: 'POST' }),
  comingSoon: () => request('/coming-soon'),
  saveComingSoon: (body) => request('/coming-soon', { method: 'POST', body }),
  comingSoonList: () => request('/coming-soon/list'),
  openDoors: () => request('/coming-soon/open', { method: 'POST' }),
  testEmail: () => request('/settings/test-email', { method: 'POST' }),
  encryption: () => request('/settings/encryption'),
  encryptionKey: () => request('/settings/encryption/key'),
  encryptionAction: (action, key) => request('/settings/encryption', { method: 'POST', body: { action, key } }),
  usage: () => request('/settings/usage'),
  // Settings › Add-ons (owner): paid add-ons, their keys, installing.
  addons: () => request('/settings/addons'),
  checkAddonKey: (body) => request('/settings/addons/check', { method: 'POST', body }),
  installAddon: (slug) => request('/settings/addons/install', { method: 'POST', body: { slug } }),
  addonDownload: (slug) => request('/settings/addons/download', { method: 'POST', body: { slug } }),
  removeAddonKey: (slug, which) => request('/settings/addons/remove', { method: 'POST', body: { slug, which } }),
  saveUsage: (body) => request('/settings/usage', { method: 'PUT', body }),
  forgetUsage: () => request('/settings/usage/forget', { method: 'POST' }),
  subscribeUpdates: (body) => request('/settings/updates', { method: 'POST', body }),
  reportProblem: (body) => request('/problems', { method: 'POST', body }),
  stopUpdates: () => request('/settings/updates', { method: 'DELETE' }),
  emailPrefs: (options) => request('/me/email', options),
  saveEmailPrefs: (body) => request('/me/email', { method: 'PUT', body }),
  saveSettings: (body) => request('/settings', { method: 'PUT', body }),
  people: (search) => request('/messages/people', { params: { search } }),
  search: (q, type = 'all', page = 1) => request('/search', { params: { q, type, page } }),
  searchAround: () => request('/search/around'),
  forYou: () => request('/home/for-you'),
  billing: () => request('/me/billing'),
  billingItem: (id) => request(`/me/billing/${id}`),
  billingReceipt: (id, payment) => request(`/me/billing/${id}/receipt/${payment}`),
  billingDo: (id, what) => request(`/me/billing/${id}/${what}`, { method: 'POST' }),
  firstRunInvited: () => request('/first-run/invited', { method: 'POST' }),
  firstRunHide: () => request('/first-run/hide', { method: 'POST' }),
  resendWelcome: () => request('/me/email/confirm', { method: 'POST' }),
  saveZone: (zone) => request('/me/zone', { method: 'PUT', body: { zone } }),
  places: () => request('/places'),
  place: (id) => request(`/places/${id}`),
  createPlace: (body) => request('/places', { method: 'POST', body }),
  updatePlace: (id, body) => request(`/places/${id}`, { method: 'PUT', body }),
  deletePlace: (id) => request(`/places/${id}`, { method: 'DELETE' }),
  going: (id) => request(`/places/${id}/going`, { method: 'PUT' }),
  notGoing: (id) => request(`/places/${id}/going`, { method: 'DELETE' }),
  geocode: (q) => request('/places/geocode', { params: { q } }),
  placeMembers: () => request('/places/members'),
  showMeOnMap: (body) => request('/places/me', { method: 'PUT', body }),
  hideMeOnMap: () => request('/places/me', { method: 'DELETE' }),
  addPlaceNews: (id, body) => request(`/places/${id}/news`, { method: 'POST', body }),
  pendingPlaceNews: () => request('/places/news'),
  approvePlaceNews: (id) => request(`/places/news/${id}`, { method: 'PUT' }),
  deletePlaceNews: (id) => request(`/places/news/${id}`, { method: 'DELETE' }),
  storyReply: (storyId, content) => request(`/stories/${storyId}/reply`, { method: 'POST', body: { content } }),
  leaderboard: (period = '30') => request('/leaderboard', { params: { period } }),
  stories: () => request('/stories'),
  createStory: (body) => request('/stories', { method: 'POST', body }),
  viewStory: (id) => request(`/stories/${id}/view`, { method: 'POST' }),
  reactStory: (id, type) => request(`/stories/${id}/reaction`, { method: 'PUT', body: { type } }),
  storyViewers: (id) => request(`/stories/${id}/viewers`),
  deleteStory: (id) => request(`/stories/${id}`, { method: 'DELETE' }),
}
