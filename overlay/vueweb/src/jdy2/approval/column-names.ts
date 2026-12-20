/**
 * 审批单据的栏目名（走查-主线 第 1 条）。
 *
 * 网关在「本人能看的审批单据」上带 column_name，这里记下来给列表和详情的标题用。
 * 以前标题要去读搭建用的栏目接口，没有搭建权限的员工和审批人会 403，只能看到一串编号。
 */
const known = new Map<string, string>();

/** 接口回来的单据（列表或单张）里有栏目名就记住；原样返回，方便套在 return 上 */
export function rememberColumnNames<T>(rows: T): T {
  for (const r of (Array.isArray(rows) ? rows : [rows]) as Array<Record<string, unknown> | null | undefined>) {
    const name = typeof r?.column_name === 'string' ? r.column_name.trim() : '';
    if (name) known.set(`${Number(r?.system_id)}:${Number(r?.column_id)}`, name);
  }
  return rows;
}

export function knownColumnName(systemId: number, columnId: number): string {
  return known.get(`${Number(systemId)}:${Number(columnId)}`) ?? '';
}
