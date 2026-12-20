import { fetchMarketFrontCategories } from '@/service/api/market-partner';

/**
 * 前台类目树（企业端 GET /api/v1/market/categories，MB Discovery）——定价助手的虚拟商品试算、同类参考用来选类目。
 * 回包可能是扁平列表（parent_id）或已嵌套（children），两种都转成 ElTreeSelect 的 {value,label,children}。
 */
export interface CatNode {
  value: number;
  label: string;
  children: CatNode[];
}

export async function loadCategoryTree(): Promise<CatNode[]> {
  try {
    const list = await fetchMarketFrontCategories();
    if (list.some((c) => Array.isArray(c.children))) {
      const toNode = (c: any): CatNode => ({ value: Number(c.id), label: String(c.name), children: (c.children ?? []).map(toNode) });
      return list.map(toNode);
    }
    const byParent = new Map<number, Record<string, any>[]>();
    for (const c of list) {
      const pid = Number(c.parent_id ?? 0);
      byParent.set(pid, [...(byParent.get(pid) ?? []), c]);
    }
    const build = (pid: number): CatNode[] =>
      (byParent.get(pid) ?? []).map((c) => ({ value: Number(c.id), label: String(c.name), children: build(Number(c.id)) }));
    return build(0);
  } catch {
    return [];
  }
}
