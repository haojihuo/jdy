/**
 * 从公式文本中解析 `{字段名}` 占位符内的名称（不含花括号）。
 * 不做语法树分析，仅按顺序扫描配对花括号。
 */
export function parseFormulaDependencyLabels(formulaText: string): string[] {
  const s = String(formulaText ?? '');
  const out: string[] = [];
  let i = 0;
  while (i < s.length) {
    const open = s.indexOf('{', i);
    if (open < 0) break;
    const close = s.indexOf('}', open + 1);
    if (close < 0) break;
    const inner = s.slice(open + 1, close).trim();
    if (inner) out.push(inner);
    i = close + 1;
  }
  return out;
}

export function orderFieldDependencies(graph: Map<string, string[]>) {
  const ordered: string[] = [];
  const blocked = new Set<string>();
  const visiting: string[] = [];
  const done = new Set<string>();
  let cycle: string[] = [];
  function visit(id: string): boolean {
    const index = visiting.indexOf(id);
    if (index >= 0) {
      if (!cycle.length) cycle = [...visiting.slice(index), id];
      return false;
    }
    if (done.has(id)) return !blocked.has(id);
    visiting.push(id);
    let safe = true;
    for (const dependency of graph.get(id) ?? []) if (!visit(dependency)) safe = false;
    visiting.pop();
    done.add(id);
    if (safe) ordered.push(id);
    else blocked.add(id);
    return safe;
  }
  for (const id of graph.keys()) visit(id);
  return { ordered, blocked, cycle };
}
