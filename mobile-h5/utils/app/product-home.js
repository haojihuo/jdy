/**
 * 手机端产品首页（契约 product/79）：开关、首页内容、去哪和怎么回来。
 * 没开、查不到都按「关」：各页面走原来的老样子。
 */
import { fetchMobileHome, fetchMobileHomeState } from '@/api/mobile-home.js'
import { buildUniappPageUrl, normalizeQueryValue } from '@/utils/core/entry-url.js'
import { onSessionReset } from '@/store/user.js'
import { homeOnFor, savedRecordId } from '@/utils/app/product-home-core.js'

export const HOME_PATH = '/pages/column/list'
export const ALL_PATH = '/pages/column/all'
export const MINE_PATH = '/pages/column/mine'
export const DONE_PATH = '/pages/column/done'

const STATE_TTL = 60 * 1000
const HOME_TTL = 30 * 1000

let state = null
const homes = new Map()

// 换人 / 换企业：上一个人的首页不能留
onSessionReset(() => {
	state = null
	homes.clear()
})

function cached(entry, ttl) {
	return entry && Date.now() - entry.at < ttl ? entry.job : null
}

/** 开关总表；取不到按关 */
export function readHomeState() {
	const hit = cached(state, STATE_TTL)
	if (hit) return hit
	const entry = { at: Date.now(), job: null }
	entry.job = fetchMobileHomeState().catch(() => {
		if (state === entry) state = null
		return { enabled: false }
	})
	state = entry
	return entry.job
}

/** 这个系统开没开新首页。永远不报错 */
export async function isProductHomeOn(systemId) {
	return homeOnFor(await readHomeState(), systemId)
}

/** 首页内容，30 秒内几个页面共用一份；force 重新取。没权限、系统关了会报错，由页面说清原因 */
export function loadProductHome(systemId, { force = false } = {}) {
	const key = String(systemId || '')
	const hit = force ? null : cached(homes.get(key), HOME_TTL)
	if (hit) return hit
	const entry = { at: Date.now(), job: null }
	entry.job = fetchMobileHome(key).catch((e) => {
		if (homes.get(key) === entry) homes.delete(key)
		throw e
	})
	homes.set(key, entry)
	return entry.job
}

/** 刚填了一张：首页的「最近填的」要重新取 */
export function forgetProductHome(systemId) {
	homes.delete(String(systemId || ''))
}

export async function findHomeColumn(systemId, columnId) {
	const home = await loadProductHome(systemId)
	return (home?.columns || []).find((c) => String(c.id) === String(columnId)) || null
}

function pageSystemId(page) {
	const o = page?.options || page?.$page?.options || {}
	return normalizeQueryValue(o.systemId ?? o.menuId ?? o.mId ?? '')
}

/** 回到产品首页：前面打开过就退回去，没有就换成首页（扫码、分享链接直接进来的） */
export function backToProductHome(systemId) {
	const url = buildUniappPageUrl(HOME_PATH, { systemId })
	const pages = getCurrentPages()
	for (let i = pages.length - 2; i >= 0; i -= 1) {
		if (`/${pages[i].route}` === HOME_PATH && pageSystemId(pages[i]) === String(systemId)) {
			uni.navigateBack({ delta: pages.length - 1 - i, fail: () => uni.redirectTo({ url }) })
			return
		}
	}
	uni.redirectTo({ url, fail: () => uni.reLaunch({ url }) })
}

/**
 * 表单提交、存草稿以后去哪。返回 false = 没开新首页，按老办法走。
 * saved：新提交成功的接口返回；存草稿、改旧单子时不传。
 */
export async function leaveFormForProduct(route, saved = null) {
	const systemId = route?.systemId
	if (!systemId || route.fixture || !(await isProductHomeOn(systemId))) return false
	forgetProductHome(systemId)
	const recordId = saved ? savedRecordId(saved) || route.recordId || '' : ''
	if (recordId) {
		uni.redirectTo({
			url: buildUniappPageUrl(DONE_PATH, { systemId, columnId: route.columnId, recordId, formType: route.formType, title: route.title })
		})
		return true
	}
	if (route.source === 'list' && getCurrentPages().length > 1) uni.navigateBack({ fail: () => backToProductHome(systemId) })
	else backToProductHome(systemId)
	return true
}
