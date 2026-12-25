/**
 * 一张表单一个「总管」：查能不能用、运行、等结果、弹对照卡、写回表单。
 * 按钮条（components/extension/ExtBar.vue）只管显示和触发；切标签页、收起明细行会卸载按钮条，跑到一半的不能丢，所以状态放在这里。
 */
import { computed, reactive, ref, shallowReactive, shallowRef, toRaw } from 'vue'
import * as defaultApi from '@/api/extension.js'
import { hasUploadingFile, parseFileListValue } from '@/utils/field/upload-field.js'
import { buildDynamicOutputs, collectInputs, ensureDirectory, findField, isEmptyValue, needsDirectory, ownerSubformId, promptInputSpecs } from './generated/pc-binding.js'
import { errorText, normalizeError, reasonText } from './errors.js'
import { notWritable, toPcFields } from './fields.js'
import { setExtNames } from './names.js'
import { applyRows, buildChecks, buildRows, makeScene, splitDirect } from './rows.js'

export const EXT_HOST_KEY = 'jdyExtensionHost'
export const EXT_CONTEXT_KEY = 'jdyExtensionContext'

export const isUpload = (field) => field.type === 'image_upload' || field.type === 'attachment'
export const urlsOf = (value) => parseFileListValue(value).map((f) => f.url).join('|')

export function progressText({ steps, total }) {
	if (!total) return ''
	const running = steps.find((s) => s.status === 'running')
	const at = Math.min(total, steps.filter((s) => s.status === 'succeeded').length + 1)
	return `第 ${at} 步，共 ${total} 步${running?.node_name ? `：${running.node_name}` : ''}`
}

/** 只收一张照片的扩展，后台只认第一张（ai-service InputResolver），放了几张要说清楚 */
export function photoNote(definition, inputs) {
	const spec = (definition.inputs || []).find((s) => s.type === 'image' && Array.isArray(inputs[s.key]) && inputs[s.key].length > 1)
	return spec ? `放了 ${inputs[spec.key].length} 张照片，这次只认了第一张。想认别的，请只留那一张再识别` : ''
}

/**
 * @param fields   () => 手机端字段树
 * @param root     () => 整张表单的数据
 * @param scope    () => { systemId, columnId, recordId }
 * @param userName () => 当前用户姓名
 * @param typing   () => 人是不是正在打字（是的话自动识别的结果先不弹出来）
 * @param toast    (文字) => void
 */
export function createExtensionHost({ fields, root, scope = () => ({}), userName = () => '', typing = () => false, toast = () => {}, api = defaultApi, retryMs = 4000 }) {
	let generation = 0
	let entries = new WeakMap()
	let marks = new WeakMap()
	let photos = new WeakMap()
	const resolved = shallowReactive(new Map())
	const running = shallowReactive(new Set())
	const sheet = shallowRef(null)
	const pcFields = () => toPcFields(fields())

	// ---------- 状态 ----------

	/** 每条记录、每个绑定一份：phase = idle 没跑 / running 在跑 / ready 有结果等人核对 / done 写好了 / error 没成 */
	function entryOf({ field, record }, binding) {
		const raw = toRaw(record)
		if (!entries.has(raw)) entries.set(raw, new Map())
		const map = entries.get(raw)
		const key = `${field.id}/${binding.id}`
		if (!map.has(key)) map.set(key, reactive({ phase: 'idle', text: '', progress: null }))
		return map.get(key)
	}

	const setPhase = (entry, phase, text = '') => Object.assign(entry, { phase, text, progress: null })

	/** 换了一条数据、重新加载、离开页面：在跑的不要了，卡片关掉 */
	function reset() {
		generation += 1
		entries = new WeakMap()
		marks = new WeakMap()
		photos = new WeakMap()
		running.clear()
		sheet.value?.cancel?.()
		sheet.value = null
	}

	// ---------- 能不能用 ----------

	const toolKey = (b) => `${b.toolId}:${b.toolVersion ?? 0}`

	/** 问过了给 { shown, ok, reason, item }，还没问到给 null。shown = 手机上的开关开着 */
	const stateOf = (binding) => resolved.get(toolKey(binding)) || null

	/** 总开关。关着、还不知道，都不发请求 */
	const on = ref(false)
	let tellKnown
	/** 等到第一次知道总开关开没开 */
	const centerKnown = new Promise((resolve) => { tellKnown = resolve })

	/** true 开 / false 关 / null 还没问到（问到过的话维持原样） */
	function setCenter(value) {
		if (value === null) return
		if (on.value && !value) {
			// 开着又关了：按钮、卡片、在跑的都收起来；以后再开要重新问
			reset()
			resolved.clear()
			loading.clear()
		}
		if (!value) setExtNames(null)
		on.value = value
		tellKnown()
	}

	const loading = new Map()

	function load(binding) {
		const key = toolKey(binding)
		if (!on.value || resolved.has(key)) return Promise.resolve()
		if (!loading.has(key)) {
			const job = { live: () => on.value && loading.get(key) === job }
			loading.set(key, job)
			job.done = ask(binding, key, 2, job.live).finally(() => {
				if (loading.get(key) === job) loading.delete(key)
			})
		}
		return loading.get(key).done
	}

	/** 几个扩展一起等、一起再试：各等各的会拆成好几条请求 */
	let pause = null
	const waitTogether = () => (pause ||= new Promise((resolve) => setTimeout(() => {
		pause = null
		resolve()
	}, retryMs)))

	/** live：问的这段时间开关没有关过；关过的话这次的结果作废 */
	async function ask(binding, key, retries, live) {
		try {
			const { ext, item } = await api.resolveExtension(binding.toolId, binding.toolVersion)
			if (!live()) return
			setExtNames(ext)
			// 手机开关没开：不显示，也绝不能跑（「拍完自动」没有按钮也会触发，会扣点）
			const shown = ext?.enabled === true && ext?.mobile === true
			const ok = shown && item.available === true && !!item.definition
			resolved.set(key, { shown, ok, reason: ok ? '' : reasonText(item.reason), item })
		} catch (error) {
			if (!live()) return
			// 断网才再试；套餐不含、没权限这类不显示按钮，照常填表
			if (retries > 0 && ['NETWORK', 'SLOW'].includes(normalizeError(error).code)) {
				await waitTogether()
				if (live()) await ask(binding, key, retries - 1, live)
				return
			}
			// 问完了没结果：这张表单打开期间不再问。不记下来的话，加一行明细、换一次照片都会从头再问一轮
			if (!resolved.has(key)) resolved.set(key, null)
		}
	}

	/** 要填的字段是不是一个都填不了（比如审批这一步全是只读的）：那就别让人白花点数 */
	function pointless(binding) {
		if (binding.confirm === 'notify' || !binding.outputs.length) return false
		const all = pcFields()
		return binding.outputs.every((o) => {
			const target = findField(all, o.targetFieldId)
			return !target || notWritable(target) !== ''
		})
	}

	// ---------- 运行 ----------

	/** 结果回来时这条记录还在不在（明细行可能已经删了） */
	function stillHere({ field, record }) {
		const owner = ownerSubformId(pcFields(), field.id)
		if (!owner) return true
		const rows = root()[owner]
		return Array.isArray(rows) && rows.some((r) => toRaw(r) === toRaw(record))
	}

	function askPrompt(specs, title) {
		if (sheet.value) return Promise.resolve(null)
		return new Promise((resolve) => {
			const done = (values) => {
				sheet.value = null
				resolve(values)
			}
			sheet.value = { mode: 'prompt', title, specs, submit: done, cancel: () => done(null) }
		})
	}

	/** 开跑前收齐要送的东西；缺了就说缺什么，返回 null */
	async function prepare(ctx, binding, trigger, entry) {
		const { item } = stateOf(binding)
		const definition = item.definition
		const quiet = trigger === 'auto'
		const stop = (text) => {
			if (!quiet) setPhase(entry, 'error', text)
			return null
		}
		const asked = promptInputSpecs(binding, definition)
		let promptValues
		if (asked.length) {
			if (quiet) return null
			promptValues = await askPrompt(asked, '先补充一点信息')
			if (!promptValues) return null
		}
		const all = pcFields()
		const { inputs, missing } = collectInputs(binding, definition, {
			selfValue: ctx.record[ctx.field.id],
			currentModel: ctx.record,
			rootModel: root(),
			fields: all,
			context: { user_name: userName() },
			promptValues
		})
		if (missing.length) return stop(`请先填好：${missing.join('、')}。`)
		const notify = binding.confirm === 'notify'
		const dynamic = binding.outputs.length ? buildDynamicOutputs(binding, definition, all) : []
		if (binding.outputs.length ? !dynamic.length : !notify || definition.dynamic_outputs) return stop('还没设置好要填到哪些字段，请联系管理员。')
		return { inputs, dynamic, specs: dynamic.length ? dynamic : definition.outputs, notify, version: item.version, note: photoNote(definition, inputs) }
	}

	async function run(ctx, binding, trigger) {
		if (await runOnce(ctx, binding, trigger) === 'again') await run(ctx, binding, 'auto')
	}

	async function runOnce(ctx, binding, trigger) {
		const entry = entryOf(ctx, binding)
		if (running.has(entry) || !stateOf(binding)?.ok) return ''
		const born = generation
		const alive = () => born === generation
		const p = await prepare(ctx, binding, trigger, entry)
		if (!p || !alive() || running.has(entry)) return ''
		const upload = isUpload(ctx.field)
		const before = upload ? urlsOf(ctx.record[ctx.field.id]) : ''
		running.add(entry)
		setPhase(entry, 'running')
		try {
			if (!p.notify && needsDirectory(binding, pcFields())) await ensureDirectory()
			const { systemId, columnId, recordId } = scope()
			const result = await api.runExtension(binding.toolId, {
				inputs: p.inputs,
				version: p.version,
				dynamic_outputs: p.dynamic.length ? p.dynamic : undefined,
				context: {
					system_key: systemId || undefined,
					column_key: columnId || undefined,
					record_id: recordId || undefined,
					field_id: ctx.field.id,
					binding_id: binding.id,
					trigger,
					extra_rules: binding.extraRules
				}
			}, {
				alive,
				onProgress: (progress) => {
					if (alive()) entry.progress = progress
				}
			})
			if (!alive() || !result || !stillHere(ctx)) return ''
			// 等的时候照片换过了：旧照片的结果不能填进来，按新照片再认一次
			if (upload && before !== urlsOf(ctx.record[ctx.field.id])) {
				setPhase(entry, 'idle')
				const now = ctx.record[ctx.field.id]
				return binding.trigger === 'auto_on_upload' && !isEmptyValue(now) && !hasUploadingFile(now) ? 'again' : ''
			}
			present({ ctx, binding, entry, result, specs: p.specs, notify: p.notify, note: p.note }, trigger)
		} catch (error) {
			if (alive()) setPhase(entry, 'error', errorText(error))
		} finally {
			running.delete(entry)
		}
		return ''
	}

	const sceneOf = (ctx) => makeScene({ ...ctx, root: root(), fields: pcFields() })

	/** 结果到了：该直接写的写，要人看的弹卡。人正在打字、或者别的卡开着，就先放着等人点 */
	function present(job, trigger) {
		const { ctx, binding, entry, result, specs } = job
		let rows = null
		let left = null
		if (!job.notify && binding.confirm === 'direct') {
			rows = buildRows(sceneOf(ctx), binding, specs, result)
			const { write, ask } = splitDirect(rows, result)
			if (write.length || !ask.length) commit(job, { keys: write, edits: {} }, { confirmed: false, more: ask.length })
			if (!ask.length) return
			left = ask.map((r) => r.key)
		}
		entry.job = { ...job, only: left }
		setPhase(entry, 'ready', left ? `还有 ${left.length} 项要您看一下` : '认好了，请核对')
		if (trigger === 'button' || !typing()) openCard(entry)
	}

	function openCard(entry) {
		const job = entry.job && toRaw(entry.job)
		if (!job || sheet.value) return
		if (job.notify) {
			sheet.value = { mode: 'check', title: '检查结果', note: job.note, result: job.result, checks: buildChecks(job.specs, job.result), close: () => finishCheck(entry, job) }
			return
		}
		const rows = buildRows(sceneOf(job.ctx), job.binding, job.specs, job.result).filter((r) => !job.only || job.only.includes(r.key))
		sheet.value = {
			mode: 'rows',
			title: '请核对识别结果',
			note: job.note,
			result: job.result,
			rows,
			retake: canRetake(job.ctx) ? job : null,
			// 关掉不等于不要：结果留着，按钮条上还能再打开，不用再花一次点数
			close: () => { sheet.value = null },
			apply: (selection) => {
				sheet.value = null
				commit(job, selection, { confirmed: true })
			}
		}
	}

	function finishCheck(entry, job) {
		sheet.value = null
		entry.job = null
		setPhase(entry, 'done', '已检查')
		api.sendExtensionFeedback(job.result.run_id, { accepted: true, confirmed: true })
	}

	function commit({ ctx, binding, entry, specs, result, note }, { keys, edits }, { confirmed, more = 0 }) {
		const out = applyRows(sceneOf(ctx), binding, specs, result, { keys, edits })
		for (const { record, fieldId } of out.filled) mark(record, fieldId)
		const done = [...(out.filled.length ? [`已填好 ${out.filled.length} 项`] : []), ...out.tables].join('，')
		const refused = out.rejected.length ? `${out.rejected.join('；')}没有填，请手工填写` : ''
		if (!more) {
			entry.job = null
			setPhase(entry, 'done', [done ? `${done}，请再看一眼` : '没有填入内容', refused, note].filter(Boolean).join('。'))
		}
		if (done) toast(done)
		// 直接写了一部分、还有要人看的：等人看完那一次再报
		if (!more) api.sendExtensionFeedback(result.run_id, { accepted: out.applied.length > 0, applied_keys: out.applied, edited_keys: out.edited, confirmed })
	}

	// ---------- 谁填的 ----------

	function mark(record, fieldId) {
		const raw = toRaw(record)
		if (!marks.has(raw)) marks.set(raw, reactive({}))
		marks.get(raw)[fieldId] = JSON.stringify(record[fieldId])
	}

	/** 这个字段现在的内容是不是识别填的：'auto' 是 / 'changed' 填完又被人改了 / '' 没填过 */
	function markOf(record, fieldId) {
		void sheet.value
		const text = marks.get(toRaw(record))?.[fieldId]
		if (text === undefined || isEmptyValue(record[fieldId])) return ''
		return text === JSON.stringify(record[fieldId]) ? 'auto' : 'changed'
	}

	// ---------- 重拍 ----------

	/** 只有一张照片时才能「重拍」，多张不知道换哪张 */
	const canRetake = ({ field, record }) => field.type === 'image_upload' && parseFileListValue(record[field.id]).length === 1

	/** 新照片传好了再换掉旧的，然后重新识别；传失败旧照片还在 */
	async function retake(ctx, binding, pickAndUpload) {
		const entry = entryOf(ctx, binding)
		if (running.has(entry)) return
		sheet.value = null
		const born = generation
		const before = urlsOf(ctx.record[ctx.field.id])
		try {
			const file = await pickAndUpload(ctx.field, () => {
				if (born === generation) setPhase(entry, 'uploading', '新照片正在上传…')
			})
			if (born !== generation) return
			if (!file) {
				if (entry.phase === 'uploading') setPhase(entry, 'idle')
				return
			}
			// 上传时人又自己换过照片：以表单里的为准
			if (before === urlsOf(ctx.record[ctx.field.id])) ctx.record[ctx.field.id] = [file]
		} catch (error) {
			if (born === generation) setPhase(entry, 'error', `新照片没有传上去：${error?.message || '请稍后再试'}。原来的照片还在。`)
			return
		}
		entry.job = null
		setPhase(entry, 'idle')
		await run(ctx, binding, 'button')
	}

	/** 上传字段看到哪了：settled = 上一次全部传完时的那几张；armed = 之后又有照片在传。放在这里，切走标签页再回来还接得上 */
	function photoStateOf({ field, record }) {
		const raw = toRaw(record)
		if (!photos.has(raw)) photos.set(raw, new Map())
		const map = photos.get(raw)
		if (!map.has(field.id)) map.set(field.id, { settled: null, armed: false })
		return map.get(field.id)
	}

	/** 照片换了、删了：等着核对的旧结果作废 */
	function photoChanged(ctx, binding) {
		const entry = entryOf(ctx, binding)
		if (entry.phase !== 'running' && entry.phase !== 'uploading' && entry.phase !== 'idle') {
			entry.job = null
			setPhase(entry, 'idle')
		}
	}

	return { on, centerKnown, setCenter, entryOf, stateOf, load, pointless, run, openCard, retake, canRetake, photoStateOf, photoChanged, markOf, sheet, busy: computed(() => running.size > 0), reset }
}
