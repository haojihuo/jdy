import { ref } from 'vue'

/** 表单页 scroll-view 等监听此值，弹层打开时禁止底层滚动 */
export const isPageScrollLocked = ref(false)

let lockCount = 0

function applyH5ScrollLock(locked) {
	if (typeof document === 'undefined') return

	// 仅锁 window 层滚动；不要改 uni-page-body overflow，否则 scroll-view 会跳顶
	document.body.style.overflow = locked ? 'hidden' : ''
}

export function lockPageScroll() {
	lockCount += 1
	isPageScrollLocked.value = true
	applyH5ScrollLock(true)
}

export function unlockPageScroll() {
	lockCount = Math.max(0, lockCount - 1)
	if (lockCount === 0) {
		isPageScrollLocked.value = false
		applyH5ScrollLock(false)
	}
}

/** 同一持有者重复加锁/解锁只计一次，避免页面 onHide 与卸载各解一次把别的锁清掉 */
export function createScrollHold() {
	let held = false
	return {
		hold() {
			if (held) return
			held = true
			lockPageScroll()
		},
		release() {
			if (!held) return
			held = false
			unlockPageScroll()
		}
	}
}
