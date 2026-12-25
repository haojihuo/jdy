/**
 * FormRuntime 默认值调度（对齐 PC form-runtime.vue）
 * 新增 init：custom → defaultFormulaText → linkage；编辑 init：已有数据一律保留原值（空值也是），只给本次新增的子表行算默认值
 * 新增 watch：formulaText 立即；defaultFormula + linkage 200ms debounce
 * 编辑 watch：公式立即，只重算用到了改动值的那些（见 edit-formulas.js）；linkage 200ms debounce
 */

import { watch, onUnmounted, ref } from 'vue'
import {
	applyCustomDefaultsToRuntimeModel,
	applyDefaultLinkagesToRuntimeModel,
	buildRuntimeLinkageDependencySignatures,
	RUNTIME_LINKAGE_DEBOUNCE_MS
} from '@/utils/form-runtime/defaults/default-value-runtime-utils.js'
import {
	applyDefaultFormulasToNewSubformRows,
	applyDefaultFormulasToRuntimeTree,
	computeFormulaUpdates,
	listFormulaInputIssues
} from '@/utils/form-runtime/formula/runtime-formulas.js'
import { createEditFormulas } from '@/utils/form-runtime/formula/edit-formulas.js'

export function useRuntimeDefaults(options) {
	const {
		runtimeFields,
		formData,
		mode,
		editable,
		/** 编辑时怎么提交：edit 本人编辑 / approval 审批人按授权修改 */
		payloadMode
	} = options

	let linkageRefreshTimer = null
	let lastLinkageSignatures = new Map()
	let editFormulas = null
	let warnedFormulaInputIssues = ''
	// 一开始就是「初始化中」：数据还没放进表单时不取联动值，否则晚到的结果会盖掉已存的值
	const linkageDefaultsInitializing = ref(true)

	function currentMode() {
		return typeof mode === 'function' ? mode() : mode?.value
	}

	function shouldRunDefaults() {
		const canEdit = typeof editable === 'function' ? editable() : editable?.value
		return currentMode() !== 'view' && canEdit !== false
	}

	/** 编辑：数据放进表单后、清掉隐藏字段之前调用，记下库里的值 */
	function rememberLoadedRecord() {
		editFormulas = null
		const fields = runtimeFields?.value ?? runtimeFields
		if (!shouldRunDefaults() || currentMode() !== 'edit' || !fields?.length) return
		editFormulas = createEditFormulas(fields, formData, {
			payloadMode: (typeof payloadMode === 'function' ? payloadMode() : payloadMode?.value) || 'edit'
		})
		editFormulas.remember()
	}

	function recalcRuntimeFormulas() {
		if (!shouldRunDefaults()) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return
		if (currentMode() !== 'edit') {
			Object.assign(formData, computeFormulaUpdates(fields, formData))
			return
		}
		// 编辑时数据还没放进表单，先不算
		if (linkageDefaultsInitializing.value) return
		// 新增的行和用到它的合计要一起算完，不然马上点提交会存进旧合计
		applyDefaultFormulasToNewSubformRows(fields, formData, { recalculate: true })
		editFormulas?.run()
	}

	/** 日期或月数不对、推算不出来时提示一次；改对以后再错会重新提示 */
	function notifyFormulaInputIssues(fields) {
		const text = listFormulaInputIssues(fields, formData).join('；')
		if (text && text !== warnedFormulaInputIssues) {
			uni.showToast({ title: `算不出来，已留空。${text}`, icon: 'none', duration: 3000 })
		}
		warnedFormulaInputIssues = text
	}

	async function applyRuntimeFormulaAndLinkageDefaults() {
		if (!shouldRunDefaults()) return
		if (linkageDefaultsInitializing.value) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return

		// 编辑时的公式在 recalcRuntimeFormulas 里已经算过
		if (currentMode() !== 'edit') {
			applyDefaultFormulasToRuntimeTree(fields, formData, { recalculate: true })
		}

		notifyFormulaInputIssues(fields)

		const signatures = buildRuntimeLinkageDependencySignatures(fields, formData)
		const changedTargets = new Set()
		signatures.forEach((signature, key) => {
			if (lastLinkageSignatures.get(key) !== signature) changedTargets.add(key)
		})
		const previous = lastLinkageSignatures
		lastLinkageSignatures = signatures
		if (!changedTargets.size) return

		try {
			await applyDefaultLinkagesToRuntimeModel(fields, formData, { changedTargets })
		} catch (error) {
			lastLinkageSignatures = previous
			throw error
		}
	}

	function scheduleRuntimeLinkageDefaults() {
		if (!shouldRunDefaults()) return
		if (linkageDefaultsInitializing.value) return
		if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer)
		linkageRefreshTimer = setTimeout(() => {
			linkageRefreshTimer = null
			applyRuntimeFormulaAndLinkageDefaults().catch(() => {})
		}, RUNTIME_LINKAGE_DEBOUNCE_MS)
	}

	async function initRuntimeDefaults() {
		if (!shouldRunDefaults()) return
		const fields = runtimeFields?.value ?? runtimeFields
		if (!fields?.length) return

		linkageDefaultsInitializing.value = true
		try {
			if (currentMode() === 'edit') {
				if (!editFormulas) rememberLoadedRecord()
				applyDefaultFormulasToNewSubformRows(fields, formData)
				editFormulas?.start()
				lastLinkageSignatures = buildRuntimeLinkageDependencySignatures(fields, formData)
				return
			}
			applyCustomDefaultsToRuntimeModel(fields, formData)
			applyDefaultFormulasToRuntimeTree(fields, formData)
			lastLinkageSignatures = buildRuntimeLinkageDependencySignatures(fields, formData)
			await applyDefaultLinkagesToRuntimeModel(fields, formData)
		} finally {
			linkageDefaultsInitializing.value = false
		}
	}

	/** 重新加载数据前调用，initRuntimeDefaults 结束后恢复 */
	function pauseRuntimeDefaults() {
		if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer)
		linkageRefreshTimer = null
		linkageDefaultsInitializing.value = true
	}

	watch(
		formData,
		() => {
			recalcRuntimeFormulas()
			scheduleRuntimeLinkageDefaults()
		},
		{ deep: true, immediate: true }
	)

	onUnmounted(() => {
		if (linkageRefreshTimer) clearTimeout(linkageRefreshTimer)
	})

	return {
		rememberLoadedRecord,
		initRuntimeDefaults,
		pauseRuntimeDefaults,
		recalcRuntimeFormulas
	}
}
