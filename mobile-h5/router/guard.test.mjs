// 路由守卫冷启动测试（E08 P0-2）：node --test mobile-h5/router/guard.test.mjs（Node ≥ 18，无需依赖）
// 做法：把 guard.js 按 H5 平台做条件编译预处理，把 '@/...' 依赖换成桩，写到临时目录再 import。
import { test, beforeEach, after } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, writeFileSync, mkdtempSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join, dirname } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const here = dirname(fileURLToPath(import.meta.url))

/** 按 uni-app 条件编译处理（平台 = H5） */
function preprocess(src, platform = 'H5') {
	const out = []
	const stack = []
	for (const line of src.split('\n')) {
		const m = line.match(/^\s*\/\/\s*#(ifdef|ifndef|endif)\s*(\S*)/)
		if (m) {
			if (m[1] === 'endif') stack.pop()
			else {
				const names = m[2].split('||').map((s) => s.trim())
				const hit = names.includes(platform)
				stack.push(m[1] === 'ifdef' ? hit : !hit)
			}
			continue
		}
		out.push(stack.every(Boolean) ? line : '')
	}
	return out.join('\n')
}

const state = {}
globalThis.__guardTest = state

const stubStore = `export function useUserStore(){ return globalThis.__guardTest.store }`
const stubH5Url = `export function hasOAuthCodeInUrl(){ return false }`
const stubWeixin = `export function getWeixinH5Entry(cid){ return globalThis.__guardTest.h5Entry(cid) }`
const stubEntry = `
export const buildUniappPageUrl = (p, q = {}) => { const s = new URLSearchParams(q).toString(); return s ? p + '?' + s : p }
export const normalizeQueryValue = (v) => v
export const syncNormalizedHashToUrl = () => {}
export const mergeLaunchOptionsFromHash = (o) => o
export const isFieldCodeLaunchParams = () => false
export const pickFieldCodeRouteParams = (o) => o
export const pickEntryFormRouteParams = (o) => o
`

const dir = mkdtempSync(join(tmpdir(), 'guard-test-'))
writeFileSync(join(dir, 'store.mjs'), stubStore)
writeFileSync(join(dir, 'h5url.mjs'), stubH5Url)
writeFileSync(join(dir, 'weixin.mjs'), stubWeixin)
writeFileSync(join(dir, 'entry.mjs'), stubEntry)
let src = preprocess(readFileSync(join(here, 'guard.js'), 'utf8').replace(/^﻿/, ''))
src = src
	.replace("'@/store/user.js'", "'./store.mjs'")
	.replace("'@/utils/core/h5-url.js'", "'./h5url.mjs'")
	.replace("'@/api/weixin.js'", "'./weixin.mjs'")
	.replace("'@/utils/core/entry-url.js'", "'./entry.mjs'")
writeFileSync(join(dir, 'guard.mjs'), src)
after(() => rmSync(dir, { recursive: true, force: true }))

function freshEnv({ hash = '', search = '', token = '', companyId = '', pages = [], ua = 'Mozilla/5.0 (Linux; Android 11; Pixel 5) Mobile' } = {}) {
	state.entryCalls = []
	state.h5Entry = () => Promise.resolve({ oa_login: true })
	state.relaunched = []
	state.storage = {}
	state.store = {
		token,
		companyId,
		userInfo: {},
		setCompanyId(v) { this.companyId = v },
		clearAuth() { this.token = '' }
	}
	globalThis.getCurrentPages = () => pages
	globalThis.getApp = () => ({})
	globalThis.uni = {
		reLaunch: ({ url }) => state.relaunched.push(url),
		addInterceptor: () => {},
		setStorageSync: (k, v) => { state.storage[k] = v },
		getStorageSync: (k) => state.storage[k] || '',
		removeStorageSync: (k) => { delete state.storage[k] }
	}
	Object.defineProperty(globalThis, 'navigator', { value: { userAgent: ua }, configurable: true, writable: true })
	globalThis.window = {
		location: { hash, search, href: 'https://h5.example.com/m/' + search + hash },
		history: { state: null, replaceState() {} },
		sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} }
	}
}

let seq = 0
async function loadGuard() {
	// 每个用例新实例（initRouteGuard 内部有 guardInitialized 一次性标记）
	return import(pathToFileURL(join(dir, 'guard.mjs')).href + '?v=' + (++seq))
}

beforeEach(() => freshEnv())

for (const path of ['/pages/invite/index', '/pages/register/index', '/pages/survey/fill', '/pages/create-company/index']) {
	test(`冷启动公开页 ${path}（页面栈为空、无 token）不跳登录`, async () => {
		freshEnv({ hash: `#${path}?t=abc` })
		const g = await loadGuard()
		g.initRouteGuard({})
		assert.deepEqual(state.relaunched, [])
	})
	test(`冷启动公开页 ${path}：onLaunch options.path 也能识别`, async () => {
		freshEnv({ hash: '' })
		const g = await loadGuard()
		g.initRouteGuard({ path: path.slice(1), query: { t: 'abc' } })
		assert.deepEqual(state.relaunched, [])
	})
}

test('冷启动非公开页（工作台）无 token 仍跳登录并记回跳地址', async () => {
	freshEnv({ hash: '#/pages/work/index?x=1' })
	const g = await loadGuard()
	g.initRouteGuard({})
	assert.deepEqual(state.relaunched, ['/pages/login/index'])
	assert.equal(state.storage.login_redirect_url, '/pages/work/index?x=1')
})

test('登录后回到原页面时保留审批页自己的参数；表单入口页仍只留白名单', async () => {
	freshEnv({ pages: [{ route: 'pages/approval/detail', options: { mode: 'todo', instanceId: '9', taskId: '8', bad: 'a#b' } }] })
	const g = await loadGuard()
	assert.equal(g.getPendingEntryPath(), '/pages/approval/detail?mode=todo&instanceId=9&taskId=8')
})

test('冷启动根地址（无 hash）无 token 跳登录', async () => {
	freshEnv({ hash: '' })
	const g = await loadGuard()
	g.initRouteGuard({})
	assert.deepEqual(state.relaunched, ['/pages/login/index'])
})

test('resolveLaunchPagePath：页面栈优先，其次 options.path，再次 hash', async () => {
	freshEnv({ hash: '#/pages/survey/fill?code=x', pages: [{ route: 'pages/home/index' }] })
	let g = await loadGuard()
	assert.equal(g.resolveLaunchPagePath({ path: 'pages/register/index' }), '/pages/home/index')
	freshEnv({ hash: '#/pages/survey/fill?code=x' })
	g = await loadGuard()
	assert.equal(g.resolveLaunchPagePath({ path: 'pages/register/index' }), '/pages/register/index')
	assert.equal(g.resolveLaunchPagePath({}), '/pages/survey/fill')
	freshEnv({ hash: '#/' })
	g = await loadGuard()
	assert.equal(g.resolveLaunchPagePath({}), '')
})

test('isPublicPage 白名单', async () => {
	const g = await loadGuard()
	assert.equal(g.isPublicPage('pages/invite/index'), true)
	assert.equal(g.isPublicPage('/pages/survey/fill?code=1'), true)
	assert.equal(g.isPublicPage('/pages/home/index'), false)
	assert.equal(g.isPublicPage(''), false)
})

// ---------------- 微信自动登录：h5-entry 决定（替换静态开关）----------------
const WX = 'Mozilla/5.0 (Linux; Android 11) MicroMessenger/8.0.40 NetType/WIFI'

test('普通浏览器：不查 h5-entry，也不跳过登录页', async () => {
	freshEnv({ search: '?cid=7', hash: '#/pages/work/index' })
	state.h5Entry = () => { state.entryCalls.push(1); return Promise.resolve({ oa_login: true }) }
	const g = await loadGuard()
	g.initRouteGuard({})
	assert.equal(g.shouldSkipPasswordLogin(), false)
	assert.equal(await g.ensureWechatOaEntry(), false)
	assert.equal(state.entryCalls.length, 0)
	assert.deepEqual(state.relaunched, ['/pages/login/index'])
})

test('微信 + cid：查询期间不显示登录页（等结果），结果 true 后可走授权', async () => {
	freshEnv({ search: '?cid=7', hash: '#/pages/work/index', ua: WX })
	const g = await loadGuard()
	g.initRouteGuard({})
	assert.deepEqual(state.relaunched, [])
	assert.equal(g.shouldSkipPasswordLogin(), true)
	assert.equal(await g.ensureWechatOaEntry(), true)
	assert.equal(g.canUseWechatOaLogin(), true)
	assert.equal(g.shouldSkipPasswordLogin(), true)
	assert.equal(state.storage.login_redirect_url, '/pages/work/index')
})

test('微信 + cid：h5-entry 返回 false / 出错 / 返回怪值 → 不自动登录', async () => {
	for (const impl of [
		() => Promise.resolve({ oa_login: false }),
		() => Promise.reject(new Error('boom')),
		() => Promise.resolve({ oa_login: 'true' }),
		() => Promise.resolve(null),
		() => { throw new Error('sync') }
	]) {
		freshEnv({ search: '?cid=7', ua: WX })
		state.h5Entry = impl
		const g = await loadGuard()
		g.initRouteGuard({})
		assert.equal(await g.ensureWechatOaEntry(), false)
		assert.equal(g.shouldSkipPasswordLogin(), false)
		assert.equal(g.canUseWechatOaLogin(), false)
	}
})

test('微信 + cid：h5-entry 一直不返回 → 约 2 秒后按 false', async () => {
	freshEnv({ search: '?cid=7', ua: WX })
	state.h5Entry = () => new Promise(() => {})
	const g = await loadGuard()
	g.initRouteGuard({})
	const t0 = Date.now()
	assert.equal(await g.ensureWechatOaEntry(), false)
	const dt = Date.now() - t0
	assert.ok(dt >= 1900 && dt < 3000, 'took ' + dt)
	assert.equal(g.shouldSkipPasswordLogin(), false)
})

test('微信但入口没有 cid：不查，不自动登录', async () => {
	freshEnv({ ua: WX })
	state.h5Entry = () => { state.entryCalls.push(1); return Promise.resolve({ oa_login: true }) }
	const g = await loadGuard()
	g.initRouteGuard({})
	assert.equal(await g.ensureWechatOaEntry(), false)
	assert.equal(state.entryCalls.length, 0)
	assert.deepEqual(state.relaunched, ['/pages/login/index'])
})

test('并发调用只查一次', async () => {
	freshEnv({ search: '?cid=7', ua: WX })
	state.h5Entry = () => { state.entryCalls.push(1); return Promise.resolve({ oa_login: true }) }
	const g = await loadGuard()
	g.initRouteGuard({})
	const r = await Promise.all([g.ensureWechatOaEntry(), g.ensureWechatOaEntry(), g.ensureWechatOaEntry()])
	assert.deepEqual(r, [true, true, true])
	assert.equal(state.entryCalls.length, 1)
})

test('微信 + cid 冷启动公开页（邀请 / 注册 / 问卷 / 测试页）不跳登录，且属于免自动登录页', async () => {
	for (const path of ['/pages/invite/index', '/pages/register/index', '/pages/survey/fill', '/pages/login/wechat-test']) {
		freshEnv({ search: '?cid=7', hash: `#${path}?t=abc`, ua: WX })
		const g = await loadGuard()
		g.initRouteGuard({})
		assert.deepEqual(state.relaunched, [], path)
		assert.equal(g.isAnonymousFriendlyPage(path), true, path)
	}
	const g = await loadGuard()
	for (const p of ['/pages/login/index', '/pages/login/wechat-callback', '/pages/login/wechat-bind', '/pages/work/index', '']) {
		assert.equal(g.isAnonymousFriendlyPage(p), false, p)
	}
})

test('微信 + cid + 已试过一次授权：直接账号登录', async () => {
	freshEnv({ search: '?cid=7', hash: '#/pages/work/index', ua: WX })
	const store = {}
	globalThis.window.sessionStorage = { getItem: (k) => store[k] || null, setItem: (k, v) => { store[k] = v }, removeItem: (k) => { delete store[k] } }
	const g = await loadGuard()
	g.markWechatOaTried(true)
	g.initRouteGuard({})
	assert.equal(g.shouldSkipPasswordLogin(), false)
	assert.deepEqual(state.relaunched, ['/pages/login/index'])
})
