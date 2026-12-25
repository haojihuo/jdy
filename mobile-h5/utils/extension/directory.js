import { fetchAllMembersCached, fetchDeptTreeCached } from '@/utils/org/org-service.js'

/** 姓名、部门名对 id 用的通讯录，形状和电脑端 features/member-picker 的 fetchMemberPickerData 一样；取不到给空名单，不报错 */
export async function fetchMemberPickerData() {
	try {
		const [members, tree] = await Promise.all([fetchAllMembersCached(), fetchDeptTreeCached()])
		const walk = (nodes) => (nodes || []).map((n) => ({ id: String(n.id), name: String(n.name || ''), children: walk(n.children) }))
		return {
			members: members.map((m) => ({
				id: String(m.id),
				name: String(m.display_name || m.name || ''),
				department: m.primary_department_name || '',
				jobNo: m.job_no || m.jobNo || ''
			})),
			orgTree: walk(tree)
		}
	} catch {
		return { members: [], orgTree: [] }
	}
}
