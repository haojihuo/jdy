type SearchablePushTask = {
  title: string;
  enterprise?: string;
  enterpriseNamesSnapshot?: string;
};

/** 查任务名称、具体接收企业名和“全部企业”；不查编号或指定企业数量标签。 */
export function matchesPushTaskKeyword(
  task: SearchablePushTask,
  resolvedEnterpriseNames: string,
  keyword: string,
): boolean {
  const normalized = keyword.trim().toLowerCase();
  if (!normalized) return true;
  return (
    task.title.toLowerCase().includes(normalized) ||
    (task.enterprise === '全部企业' && '全部企业'.includes(normalized)) ||
    `${task.enterpriseNamesSnapshot || ''} ${resolvedEnterpriseNames}`
      .toLowerCase()
      .includes(normalized)
  );
}
