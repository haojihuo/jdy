import { getNavLayout } from '@/utils/ui/nav.js'

/** 底部栏固定高度（rpx），与 OrgPickerFooter 保持一致 */
export const ORG_PICKER_FOOTER_RPX = 200

/** 搜索区：上下 padding 16+16 + 输入框 72（rpx） */
export const ORG_PICKER_SEARCH_BLOCK_RPX = 104

/** 成员列表「共 N 人」统计条近似高度（rpx） */
export const ORG_PICKER_MEMBER_COUNT_BAR_RPX = 56

export function getOrgPickerViewportHeight() {
	const sys = uni.getSystemInfoSync()
	return Number(sys.windowHeight || sys.screenHeight || 667)
}

export function getOrgPickerSearchHeightPx() {
	return uni.upx2px(ORG_PICKER_SEARCH_BLOCK_RPX)
}

/** 含 safe-area 的底部栏总高度（px） */
export function getOrgPickerFooterHeightPx() {
	const sys = uni.getSystemInfoSync()
	const safeBottom = Number(sys.safeAreaInsets?.bottom || 0)
	return uni.upx2px(ORG_PICKER_FOOTER_RPX) + safeBottom
}

/** 中间双栏/列表区域高度（px），与顶栏、搜索、底栏之和等于视口高 */
export function getOrgPickerListHeight() {
	const { totalHeight: totalNavHeight } = getNavLayout()
	const height =
		getOrgPickerViewportHeight()
		- totalNavHeight
		- getOrgPickerSearchHeightPx()
		- getOrgPickerFooterHeightPx()
	return Math.max(Math.floor(height), 200)
}

export function getOrgPickerMemberListScrollHeight(listHeight = getOrgPickerListHeight()) {
	const countBar = uni.upx2px(ORG_PICKER_MEMBER_COUNT_BAR_RPX)
	return Math.max(Math.floor(listHeight - countBar), 0)
}
