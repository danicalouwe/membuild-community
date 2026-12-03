import { t } from './i18n.js'

// `text`: the colour of the reaction's word when it needs a darker shade to read on white (#148).
export const REACTIONS = [
  { type: 'like', emoji: '👍', label: t._x('Like', 'reaction', 'membuild-community'), color: '#2d88ff' },
  { type: 'love', emoji: '❤️', label: t._x('Love', 'reaction', 'membuild-community'), color: '#f33e58' },
  { type: 'care', emoji: '🥰', label: t._x('Care', 'reaction', 'membuild-community'), color: '#f7b125', text: 'var(--react-gold-text)' },
  { type: 'haha', emoji: '😆', label: t._x('Haha', 'reaction', 'membuild-community'), color: '#f7b125', text: 'var(--react-gold-text)' },
  { type: 'wow', emoji: '😮', label: t._x('Wow', 'reaction', 'membuild-community'), color: '#f7b125', text: 'var(--react-gold-text)' },
  { type: 'sad', emoji: '😢', label: t._x('Sad', 'reaction', 'membuild-community'), color: '#f7b125', text: 'var(--react-gold-text)' },
  { type: 'angry', emoji: '😡', label: t._x('Angry', 'reaction', 'membuild-community'), color: '#e9710f' },
]

export const reactionFor = (type) => REACTIONS.find((r) => r.type === type) || REACTIONS[0]

/** In chats, any emoji can be a reaction (Messenger's "+"): those are stored as the emoji itself. */
export const emojiFor = (type) => REACTIONS.find((r) => r.type === type)?.emoji || (type && !/^[a-z]+$/.test(type) ? type : reactionFor(type).emoji)

/** Messenger's quick set, in its order; the "+" opens the full emoji list. */
export const MESSAGE_REACTIONS = ['love', 'haha', 'wow', 'sad', 'angry', 'like'].map((type) => REACTIONS.find((r) => r.type === type))
