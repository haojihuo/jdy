import type { ConditionBranch } from '../types';

/** 兜底分支的名字：上面的条件都不符合时走这里 */
export const OTHERWISE_NAME = '其他情况';

/**
 * 新条件插在「其他情况」前面，「其他情况」始终排最后、优先级数字最大。
 * 没有「其他情况」的老流程照原来的办法加在末尾，已有分支的优先级不动。
 */
export function insertBeforeOtherwise(branches: ConditionBranch[], fresh: ConditionBranch): void {
  const at = branches.findIndex((b) => b.isDefault);
  if (at === -1) {
    branches.push(fresh);
    return;
  }
  const [otherwise] = branches.splice(at, 1);
  const top = branches.reduce((max, b) => Math.max(max, b.priority ?? 0), 0);
  fresh.priority = top + 1;
  // 「添加条件」按「条件 N」取名，N 不算兜底那条；删过分支时避开重名
  const names = new Set(branches.map((b) => b.name));
  let n = branches.length + 1;
  while (names.has(`条件${n}`)) n += 1;
  fresh.name = `条件${n}`;
  otherwise.priority = top + 2;
  branches.push(fresh, otherwise);
}
