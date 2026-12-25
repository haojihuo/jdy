import { reactive } from 'vue'
import { toWire } from './mention-text.js'

/** 一句话里 @ 了谁，跟着这句话走（电脑端是 chat/capability/mention-store.ts）。只在这次打开期间有效 */
const said = reactive({})
const plain = reactive({})
const unsure = reactive({})

export function remember(text, tags) {
	if (tags.length) said[text] = tags
	else delete said[text]
}
export const tagsOf = (text) => said[text] || []

export function wireFor(text) {
	const tags = tagsOf(text)
	// 没有 @ 也带空数组：服务端据此知道这个界面能选人
	return { mentions: toWire(text, tags), ...(plain[text] ? { mention_plain: true } : {}) }
}

export function markPlain(text, on) {
	if (on) {
		plain[text] = true
		delete unsure[text]
	} else delete plain[text]
}

const gaps = reactive({})
export const gapOf = (sessionId) => gaps[sessionId] || []
export const openGap = (sessionId, steps) => {
	gaps[sessionId] = steps
}
export const closeGap = (sessionId, n = Infinity) => {
	gaps[sessionId] = gapOf(sessionId).slice(n)
}

export const noteUnsure = (text, names) => {
	unsure[text] = names
}
export const unsureOf = (text) => unsure[text] || []
export const forgetUnsure = (text) => {
	delete unsure[text]
}
