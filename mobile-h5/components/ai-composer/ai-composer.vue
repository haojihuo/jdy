<template>
	<view ref="rootRef" class="aic" :class="`aic--${variant}`">
		<!-- 发布被「没有审批人」拦下 -->
		<view v-if="gap" class="aic__who">
			<text class="aic__who-title">{{ gap.where }}还没有审批人，先不能发布。</text>
			<view class="aic__who-row aic__gap-row">
				<view class="aic__pill" @click="pickForGap"><text>选一个人</text></view>
				<view class="aic__pill" @click="fixGap('admin')"><text>改成企业管理员审批</text></view>
				<view v-if="gap.options[2].enabled" class="aic__pill" @click="fixGap('remove')"><text>去掉这一步</text></view>
			</view>
			<text v-if="gap.options[2].reason" class="aic__note">不能去掉：{{ gap.options[2].reason }}</text>
			<text class="aic__link" @click="closeGap(Number(sessionId))">先不管</text>
		</view>

		<!-- 话里写了名字没用 @：点一下是哪位 -->
		<view v-if="unsure.length" class="aic__who">
			<view v-for="u in unsure" :key="u.name" class="aic__who-row">
				<text class="aic__who-title">「{{ u.name }}」是哪位？</text>
				<view
					v-for="p in u.candidates"
					:key="p.iam_user_id"
					class="aic__pill"
					:class="{ 'aic__pill--on': chosen[u.name] && chosen[u.name].iam_user_id === p.iam_user_id }"
					@click="settle(u.name, p)"
				>
					<text>{{ p.name }} · {{ whereOf(p) }}</text>
				</view>
			</view>
			<text class="aic__link" @click="notPeople">不是指同事，照原话发</text>
		</view>

		<view v-if="expert || tags.length" class="aic__chips">
			<view v-if="expert" class="aic__chip">
				<text class="aic__chip-text">{{ expert.join ? '请来' : '专家' }}：{{ expert.name }}</text>
				<text class="aic__x" role="button" aria-label="不选这位专家了" @click="undoExpert">×</text>
			</view>
			<view v-for="t in tags" :key="t.at" class="aic__chip aic__chip--person">
				<text class="aic__chip-text">@{{ t.label }}</text>
				<text class="aic__x" role="button" :aria-label="`去掉${t.name}`" @click="removeTag(t)">×</text>
			</view>
		</view>

		<view class="aic__row">
			<textarea
				v-if="variant === 'box'"
				:value="modelValue"
				class="aic__area"
				:placeholder="placeholder"
				:maxlength="maxlength"
				auto-height
				:disabled="disabled"
				@input="onInput"
				@blur="onBlur"
			/>
			<input
				v-else
				:value="modelValue"
				class="aic__input"
				type="text"
				:maxlength="2000"
				:placeholder="placeholder"
				:disabled="disabled"
				confirm-type="send"
				@input="onInput"
				@blur="onBlur"
				@confirm="send"
			/>
			<slot name="send" :send="send" />
		</view>

		<view class="aic__tools">
			<template v-if="voiceState === 'idle'">
				<text v-if="!modelValue" class="aic__hint">输入</text>
				<view class="aic__key" role="button" aria-label="看看能做什么" @click="openSheet('/')"><text>/</text></view>
				<text v-if="!modelValue" class="aic__hint">看看能做什么，输入</text>
				<view class="aic__key" role="button" aria-label="找同事" @click="openSheet('@')"><text>@</text></view>
				<text v-if="!modelValue" class="aic__hint">找人</text>
			</template>
			<template v-else>
				<text class="aic__hint aic__hint--live">{{ voiceState === 'starting' ? '正在打开麦克风…' : voiceState === 'listening' ? '正在听，请说话' : '正在转成文字…' }}</text>
				<text v-if="voiceState === 'listening'" class="aic__link" @click="voice.stop()">完成</text>
			</template>
			<view class="aic__end"><slot name="end" /></view>
		</view>

		<!-- 菜单 / 选人 -->
		<view v-if="sheet" class="aic__mask" @click="closeSheet" @touchmove.stop.prevent />
		<view v-if="sheet" class="aic__sheet">
			<view class="aic__sheet-head">
				<input v-model="query" class="aic__search" type="text" confirm-type="search" :placeholder="sheet === '/' ? '搜功能，可以打拼音首字母' : '搜姓名或部门'" />
				<text class="aic__close" @click="closeSheet">关闭</text>
			</view>
			<text v-if="sheet === '@'" class="aic__note">选中的人会写进审批流，系统不会因此给对方发消息</text>
			<scroll-view scroll-y class="aic__list">
				<view v-if="loading && !(sheet === '/' ? groups.length : people.length)" class="aic__empty"><text>正在找…</text></view>
				<view v-else-if="failed" class="aic__empty" @click="sheet === '/' ? loadMenu() : loadPeople()"><text>没读出来，点这里再试一次</text></view>
				<template v-else-if="sheet === '/'">
					<view v-if="!shown.length" class="aic__empty"><text>没有叫「{{ query }}」的功能</text></view>
					<view v-for="g in shown" :key="g.key">
						<view class="aic__group"><text class="aic__group-title">{{ g.title }}</text><text v-if="g.hint" class="aic__group-hint">{{ g.hint }}</text></view>
						<view v-for="i in g.items" :key="i.id" class="aic__item" :class="{ 'aic__item--off': !i.enabled }" @click="pickItem(i)">
							<view class="aic__item-line">
								<text class="aic__item-title">{{ i.title }}</text>
								<text v-if="i.cost && i.enabled" class="aic__cost">{{ i.cost }}</text>
							</view>
							<text class="aic__item-desc">{{ i.enabled ? i.desc : i.reason }}</text>
						</view>
					</view>
				</template>
				<template v-else>
					<view v-if="!people.length" class="aic__empty"><text>没有找到，可能不在本企业或已停用</text></view>
					<view v-for="p in people" :key="p.iam_user_id" class="aic__item" @click="pickPerson(p)">
						<text class="aic__item-title">{{ p.name }}</text>
						<text class="aic__item-desc">{{ whereOf(p) }}</text>
					</view>
					<view v-if="more" class="aic__empty"><text>还有更多，再打几个字缩小范围</text></view>
				</template>
			</scroll-view>
		</view>
	</view>
</template>

<script setup>
/**
 * AI 搭建的输入框（第一页的大框 variant=box、对话页底部的一行 variant=bar）。
 * 「/」看能做什么、「@」找同事；手机上弹成从底部上来的单子，点选。文字规矩和电脑端同一份（utils/ai/mention-text.js）。
 */
import { computed, nextTick, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { fetchComposerMenu, fixApprover, fetchTeam, saveTeam, searchPeople } from '@/api/ai-composer.js'
import { filterMenu, findTrigger, insertPerson, rebase, settleName, trimmed } from '@/utils/ai/mention-text.js'
import { closeGap, forgetUnsure, gapOf, markPlain, remember, tagsOf, unsureOf } from '@/utils/ai/mention-store.js'
import { useComposerVoice } from '@/utils/ai/composer-voice.js'

const props = defineProps({
	modelValue: { type: String, default: '' },
	variant: { type: String, default: 'bar' },
	/** 0 = 还没建会话 */
	sessionId: { type: [Number, String], default: 0 },
	placeholder: { type: String, default: '' },
	maxlength: { type: Number, default: 500 },
	disabled: { type: Boolean, default: false }
})
/** send：可以发了（文字已经在 v-model 里）；act：要页面配合的动作 */
const emit = defineEmits(['update:modelValue', 'send', 'act'])

const rootRef = ref(null)
const tags = ref(tagsOf(props.modelValue))
let mine = props.modelValue
let caret = props.modelValue.length

const el = () => {
	const root = rootRef.value && (rootRef.value.$el || rootRef.value)
	return root && root.querySelector ? root.querySelector('.aic__row textarea, .aic__row input') : null
}
const whereOf = (p) => {
	const rest = p.label.split('·').slice(2).join('·')
	return (p.department || '没有部门') + (rest ? ` · ${rest}` : '')
}

function put(text, at, next) {
	mine = text
	tags.value = next
	caret = at
	emit('update:modelValue', text)
	nextTick(() => {
		const input = el()
		if (!input || mine !== text) return
		input.focus()
		// uni 的输入框要过 100 毫秒才把新文字写进去，等它的话光标放不上，下次插入就落到旧位置。
		// 这里文字和光标一起放好，再报一声 input，让它自己记的内容也跟上
		input.value = text
		input.setSelectionRange(at, at)
		input.dispatchEvent(new Event('input'))
	})
}

// 页面自己改了文字（点例子、发完清空、没发出去退回来）
watch(
	() => props.modelValue,
	(text) => {
		if (text === mine) return
		mine = text
		tags.value = tagsOf(text)
		caret = text.length
	}
)

function onInput(e) {
	const text = e.detail.value
	const input = el()
	const at = typeof e.detail.cursor === 'number' && e.detail.cursor >= 0 ? e.detail.cursor : input ? input.selectionStart : text.length
	const typed = text.length === mine.length + 1
	const r = rebase(mine, text, tags.value, at)
	if (r.text !== text) {
		put(r.text, r.caret, r.tags)
		return
	}
	mine = text
	tags.value = r.tags
	caret = at
	emit('update:modelValue', text)
	// 刚打出一个 / 或 @ 就弹；粘贴进来的不弹
	const t = typed ? findTrigger(text, at) : null
	if (t && !t.query) openSheet(t.sign, t.at)
}

function onBlur() {
	const input = el()
	if (input && typeof input.selectionStart === 'number') caret = input.selectionStart
}

function send() {
	if (props.disabled || !props.modelValue.trim()) return
	voice.stop()
	const said = trimmed(props.modelValue, tags.value)
	remember(said.text, said.tags)
	expert.value = props.sessionId ? null : expert.value
	emit('send')
}

function removeTag(t) {
	const next = props.modelValue.slice(0, t.at) + props.modelValue.slice(t.at + t.len)
	const r = rebase(props.modelValue, next, tags.value, t.at)
	put(r.text, r.caret, r.tags)
}

function insert(text) {
	const mark = text.indexOf('|')
	const body = text.replace('|', '')
	const at = Math.min(caret, props.modelValue.length)
	const next = props.modelValue.slice(0, at) + body + props.modelValue.slice(at)
	put(next, at + (mark < 0 ? body.length : mark), rebase(props.modelValue, next, tags.value, at + body.length).tags)
}

// ---------- 单子 ----------

const sheet = ref('')
/** 文字里那个符号在哪；-1 = 点按钮打开的，文字里没有 */
let signAt = -1
/** 这次选人是给没有审批人的那一步用的 */
let forGap = false
const query = ref('')
const groups = ref([])
const people = ref([])
const more = ref(false)
const loading = ref(false)
const failed = ref(false)
let ask = 0
let timer = null
const shown = computed(() => filterMenu(groups.value, query.value))

function openSheet(sign, at = -1) {
	if (props.disabled) return
	const input = el()
	if (input) input.blur()
	sheet.value = sign
	signAt = at
	query.value = ''
	failed.value = false
	if (sign === '/') loadMenu()
	else loadPeople()
}
function closeSheet() {
	forGap = false
	sheet.value = ''
	ask += 1
}

async function fetchInto(job, take) {
	ask += 1
	const id = ask
	loading.value = true
	failed.value = false
	try {
		const r = await job()
		if (id === ask) take(r)
	} catch (e) {
		if (id === ask) failed.value = true
	} finally {
		if (id === ask) loading.value = false
	}
}
const loadMenu = () => fetchInto(() => fetchComposerMenu(Number(props.sessionId)), (r) => (groups.value = r.groups))
const loadPeople = () =>
	fetchInto(
		() => searchPeople(query.value),
		(r) => {
			people.value = r.items
			more.value = r.more
		}
	)
watch(query, () => {
	if (sheet.value !== '@') return
	clearTimeout(timer)
	timer = setTimeout(loadPeople, 200)
})
onBeforeUnmount(() => clearTimeout(timer))

/** 去掉文字里那个「/」 */
function dropSign() {
	if (signAt < 0) return
	const next = props.modelValue.slice(0, signAt) + props.modelValue.slice(signAt + 1)
	const r = rebase(props.modelValue, next, tags.value, signAt)
	put(r.text, r.caret, r.tags)
	signAt = -1
}

function pickPerson(p) {
	if (forGap) {
		closeSheet()
		fixGap('person', p)
		return
	}
	const from = signAt >= 0 ? signAt : Math.min(caret, props.modelValue.length)
	const r = insertPerson(props.modelValue, tags.value, from, signAt >= 0 ? signAt + 1 : from, p)
	closeSheet()
	if (props.variant === 'box' && r.text.length > props.maxlength) {
		uni.showToast({ title: `最多 ${props.maxlength} 个字`, icon: 'none' })
		return
	}
	put(r.text, r.caret, r.tags)
}

function pickItem(item) {
	if (!item.enabled) return
	const a = item.action
	closeSheet()
	dropSign()
	if (a.type === 'voice') voice.start()
	else if (a.type === 'expert') pickExpert(a)
	else if (a.type === 'insert') {
		nextTick(() => {
			if (!a.mention) {
				insert(a.text)
				return
			}
			// 「让 @|」：先放前半句，再弹出选人
			insert(String(a.text).replace('@|', '|'))
			nextTick(() => openSheet('@'))
		})
	} else emit('act', a)
}

// ---------- 专家 ----------

const expert = ref(null)
let working = false

async function pickExpert(a) {
	// 还没建会话：先记着，建好以后由页面设上
	if (!props.sessionId) {
		expert.value = { id: a.expert_id, name: a.name, join: false, before: null }
		return
	}
	if (working) return
	working = true
	try {
		const before = await fetchTeam(props.sessionId)
		await saveTeam(
			props.sessionId,
			a.mode === 'join'
				? { ...before, member_ids: [...before.member_ids, a.expert_id] }
				: { lead_id: a.expert_id, member_ids: before.member_ids.filter((m) => m !== a.expert_id) }
		)
		expert.value = { id: a.expert_id, name: a.name, join: a.mode === 'join', before: (expert.value && expert.value.before) || before }
		emit('act', { type: 'experts' })
	} catch (e) {
		uni.showToast({ title: (e && e.message) || '没能选上这位专家，请稍后再试', icon: 'none' })
	} finally {
		working = false
	}
}

async function undoExpert() {
	const chip = expert.value
	if (!chip || working) return
	if (chip.before) {
		working = true
		try {
			await saveTeam(props.sessionId, chip.before)
			emit('act', { type: 'experts' })
		} catch (e) {
			uni.showToast({ title: (e && e.message) || '没能退回，请稍后再试', icon: 'none' })
			return
		} finally {
			working = false
		}
	}
	expert.value = null
}

// ---------- 是哪位 ----------

const unsure = computed(() => unsureOf(props.modelValue.trim()))
const chosen = reactive({})

function settle(name, p) {
	chosen[name] = p
	const names = unsure.value
	if (names.some((u) => !chosen[u.name])) return
	const text = props.modelValue.trim()
	let said = { text, tags: trimmed(props.modelValue, tags.value).tags }
	names.forEach((u) => {
		said = settleName(said.text, said.tags, u.name, chosen[u.name])
		delete chosen[u.name]
	})
	forgetUnsure(text)
	put(said.text, said.text.length, said.tags)
}

function notPeople() {
	markPlain(props.modelValue.trim(), true)
	send()
}

// ---------- 没有审批人 ----------

const gap = computed(() => (props.sessionId ? gapOf(Number(props.sessionId))[0] : null))
let fixing = false

function pickForGap() {
	openSheet('@')
	forGap = sheet.value === '@'
}

async function fixGap(choice, person) {
	if (fixing || !gap.value) return
	fixing = true
	try {
		const r = await fixApprover(Number(props.sessionId), gap.value, choice, person)
		closeGap(Number(props.sessionId), 1)
		uni.showToast({ title: r.message, icon: 'none', duration: 3500 })
		emit('act', { type: 'experts' })
	} catch (e) {
		uni.showToast({ title: (e && e.message) || '没有改成，请稍后再试', icon: 'none', duration: 3500 })
	} finally {
		fixing = false
	}
}

const voice = useComposerVoice((text) => insert(text))
const voiceState = voice.state

defineExpose({ send, pendingExpert: () => (expert.value && !expert.value.before ? expert.value.id : null) })
</script>

<style scoped lang="scss">
.aic {
	width: 100%;
}

.aic__row {
	display: flex;
	flex-direction: row;
	align-items: center;
}

.aic__area {
	width: 100%;
	min-height: 180rpx;
	box-sizing: border-box;
	color: #0f172a;
	font-size: 28rpx;
	line-height: 1.6;
}

.aic__input {
	height: 76rpx;
	flex: 1;
	padding: 0 26rpx;
	border-radius: 38rpx;
	background: #f1f5f9;
	color: #0f172a;
	font-size: 26rpx;
}

.aic__tools {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	align-items: center;
	gap: 10rpx;
	margin-top: 12rpx;
}

.aic__end {
	margin-left: auto;
}

.aic__hint {
	color: #64748b;
	font-size: 24rpx;
}

.aic__hint--live {
	color: #2b6eff;
}

.aic__key {
	display: flex;
	min-width: 64rpx;
	height: 56rpx;
	align-items: center;
	justify-content: center;
	border: 1rpx solid #cbd5e1;
	border-radius: 14rpx;
	background: #fff;
	color: #334155;
	font-size: 28rpx;
}

.aic__link {
	padding: 10rpx 0;
	color: #2b6eff;
	font-size: 26rpx;
}

.aic__chips {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	gap: 12rpx;
	margin-bottom: 12rpx;
}

.aic__chip {
	display: flex;
	max-width: 100%;
	flex-direction: row;
	align-items: center;
	padding-left: 18rpx;
	border-radius: 12rpx;
	background: #f1f5f9;
	color: #334155;
	font-size: 24rpx;
}

.aic__chip--person {
	background: #e8f0ff;
	color: #1d4ed8;
}

.aic__chip-text {
	overflow: hidden;
	text-overflow: ellipsis;
	white-space: nowrap;
}

.aic__x {
	padding: 10rpx 18rpx;
	font-size: 30rpx;
}

.aic__who {
	margin-bottom: 16rpx;
}

.aic__who-row {
	display: flex;
	flex-direction: row;
	flex-wrap: wrap;
	align-items: center;
	gap: 12rpx;
	margin-bottom: 8rpx;
}

.aic__who-title {
	color: #0f172a;
	font-size: 26rpx;
}

.aic__pill {
	padding: 12rpx 20rpx;
	border: 1rpx solid #cbd5e1;
	border-radius: 14rpx;
	color: #0f172a;
	font-size: 26rpx;
}

.aic__gap-row {
	margin-top: 14rpx;
}

.aic__pill--on {
	border-color: #2b6eff;
	color: #2b6eff;
}

.aic__mask {
	position: fixed;
	inset: 0;
	z-index: 900;
	background: rgba(15, 23, 42, 0.4);
}

.aic__sheet {
	position: fixed;
	right: 0;
	bottom: 0;
	left: 0;
	z-index: 901;
	display: flex;
	height: 70vh;
	flex-direction: column;
	padding: 24rpx 28rpx env(safe-area-inset-bottom);
	border-radius: 28rpx 28rpx 0 0;
	background: #fff;
}

.aic__sheet-head {
	display: flex;
	flex-direction: row;
	align-items: center;
	gap: 20rpx;
}

.aic__search {
	height: 76rpx;
	flex: 1;
	padding: 0 26rpx;
	border-radius: 16rpx;
	background: #f1f5f9;
	font-size: 28rpx;
}

.aic__close {
	padding: 16rpx 4rpx;
	color: #475569;
	font-size: 28rpx;
}

.aic__note {
	margin-top: 14rpx;
	color: #64748b;
	font-size: 24rpx;
}

.aic__list {
	height: 0;
	flex: 1;
	margin-top: 8rpx;
}

.aic__empty {
	padding: 48rpx 0;
	color: #64748b;
	font-size: 26rpx;
	text-align: center;
}

.aic__group {
	padding: 24rpx 0 6rpx;
}

.aic__group-title {
	display: block;
	color: #334155;
	font-size: 26rpx;
	font-weight: 600;
}

.aic__group-hint {
	display: block;
	margin-top: 4rpx;
	color: #64748b;
	font-size: 22rpx;
	line-height: 1.5;
}

.aic__item {
	padding: 20rpx 0;
	border-bottom: 1rpx solid #f1f5f9;
}

.aic__item-line {
	display: flex;
	flex-direction: row;
	align-items: baseline;
	justify-content: space-between;
	gap: 16rpx;
}

.aic__item-title {
	color: #0f172a;
	font-size: 28rpx;
}

.aic__item-desc {
	display: block;
	margin-top: 4rpx;
	color: #64748b;
	font-size: 24rpx;
	line-height: 1.5;
}

.aic__item--off .aic__item-title,
.aic__item--off .aic__item-desc {
	color: #94a3b8;
}

.aic__cost {
	flex-shrink: 0;
	color: #b45309;
	font-size: 22rpx;
}
</style>
