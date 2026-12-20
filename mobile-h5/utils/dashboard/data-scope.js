/**
 * 手机看板的「统计范围」说明（RT3 第三轮，OB）。
 *
 * 文字和电脑端 overlay/vueweb/src/views/dashboard-page/utils/jdy2-data-scope.ts 的 dataScopeNote 一字不差，
 * 口径以 XJ 交接单第十一节为准；那边改了这里要一起改（OB 交接单第十四节有说明）。
 * 规则在网关执行，这里只负责说清楚：没设置过统计范围的老看板、按全部数据、按查看人三种。
 */
export function dataScopeNote(settings) {
	if (!settings || !settings.dataScope) {
		return '这个看板没有设置过统计范围：能搭建这个应用的人看到全部数据的统计，其他人按自己的数据权限统计'
	}
	return settings.dataScope === 'viewer'
		? '按你的数据权限统计'
		: '图表和指标按全部数据统计：没有来源表单全部数据权限的人只看总合计，不分组、不能筛选；明细表和筛选选项只显示你有权查看的数据'
}

/**
 * 网关（App\Support\Jdy2\DashboardAccess）按规则不给的：不能筛选、只给总合计、没有来源表单权限、记录太少等。
 * 原因照服务端说的显示，重试也一样，不提示「点击重试」。忙、超时、核对不了权限（502/503）仍可重试。
 */
const REFUSALS = ['DASHBOARD_FILTER_LOCKED', 'DASHBOARD_TOTAL_ONLY', 'DASHBOARD_FILTER_LIMITED', 'DASHBOARD_SOURCE_DENIED']

export function isDashboardRefusal(error) {
	return !!error && (REFUSALS.includes(error.code) || ((error.statusCode === 403 || error.statusCode === 422) && !!String(error.message || '').trim()))
}

/** 服务端的原因大多已经带「这里不显示」，没带的补上，免得员工以为是网络问题 */
export function refusalText(message) {
	const text = String(message || '').trim() || '按统计范围的规则，这里不显示'
	return /不显示|看不到|不能/.test(text) ? text : `这里不显示：${text}`
}

/** 聚合接口带回来的「这里只显示总合计 / 有些分组没显示」说明 */
export function aggregateNotice(payload) {
	const notice = payload && typeof payload === 'object' ? payload.notice : ''
	return typeof notice === 'string' ? notice.trim() : ''
}
