import { orderFieldDependencies } from '@/features/formula-editor/runtime/formula-dependencies';
import { scanFormulaReferences } from '@/features/formula-editor/utils/formula-atoms';
import type { FieldSchema } from '../types/schema';
import { readDefaultFormulaText, readDefaultMode } from './default-value-utils';
export { orderFieldDependencies } from '@/features/formula-editor/runtime/formula-dependencies';

export function flattenDependencyFields(fields: FieldSchema[]): FieldSchema[] {
  return fields.flatMap((field) => [field, ...flattenDependencyFields(field.children ?? [])]);
}

/** Resolve names in the target's scope; subform names are qualified. */
export function buildFieldDependencyGraph(
  fields: FieldSchema[],
  override?: { id: string; text: string },
) {
  const entries: Array<{ field: FieldSchema; owner: FieldSchema | null }> = [];
  function walk(list: FieldSchema[], owner: FieldSchema | null) {
    for (const field of list) {
      entries.push({ field, owner });
      walk(field.children ?? [], field.type === 'subform' ? field : owner);
    }
  }
  walk(fields, null);
  const graph = new Map<string, string[]>();
  for (const { field, owner } of entries) {
    let text =
      readDefaultMode(field.specialSettings) === 'formula'
        ? readDefaultFormulaText(field.specialSettings)
        : '';
    if (override?.id === field.id) text = override.text;
    const refs = scanFormulaReferences(text);
    const dependencies = new Set<string>();
    for (const { label: ref } of refs) {
      const candidates = owner
        ? [
            ...entries.filter((entry) => entry.owner?.id === owner.id),
            ...entries.filter((entry) => entry.owner?.id !== owner.id),
          ]
        : entries;
      const match = candidates.find((candidate) => {
        const label = String(candidate.field.label || candidate.field.id).trim();
        if (owner && candidate.owner && candidate.owner.id !== owner.id) return false;
        if (!candidate.owner) return ref === label || ref === candidate.field.id;
        const prefix = String(candidate.owner.label || '').trim();
        return (
          ref === `${prefix}-${label}` ||
          ref === `${prefix}.${label}` ||
          (candidate.owner.id === owner?.id && (ref === label || ref === candidate.field.id))
        );
      });
      if (match) dependencies.add(match.field.id);
    }
    graph.set(field.id, [...dependencies]);
  }
  return graph;
}

export function formulaCycleMessage(
  fields: FieldSchema[],
  override?: { id: string; text: string },
): string {
  const { cycle } = orderFieldDependencies(buildFieldDependencyGraph(fields, override));
  const labels = new Map(
    flattenDependencyFields(fields).map((field) => [field.id, field.label || field.id]),
  );
  return cycle.length
    ? `公式存在循环引用：${cycle.map((id) => labels.get(id) || id).join(' → ')}，请修改公式。`
    : '';
}

export function findFieldReferrers(fields: FieldSchema[], removedId: string): FieldSchema[] {
  const all = flattenDependencyFields(fields);
  const target = all.find((field) => field.id === removedId);
  if (!target) return [];
  const removed = new Set(flattenDependencyFields([target]).map((field) => field.id));
  const graph = buildFieldDependencyGraph(fields);
  return all.filter((field) => {
    if (removed.has(field.id)) return false;
    if ((graph.get(field.id) ?? []).some((id) => removed.has(id))) return true;
    if (
      field.relationConfig?.enabled &&
      (removed.has(field.relationConfig.sourceFieldId) ||
        removed.has(field.relationConfig.sourceFieldKey))
    )
      return true;
    const linkage = field.specialSettings?.defaultLinkage as
      | { filters?: Array<{ valueType?: string; targetFieldId?: string }> }
      | undefined;
    return (
      linkage?.filters?.some(
        (filter) => filter.valueType === 'form_field' && removed.has(filter.targetFieldId || ''),
      ) ?? false
    );
  });
}

export function formulaReferenceMessage(fields: FieldSchema[]): string {
  for (const field of flattenDependencyFields(fields).filter(
    (item) => readDefaultMode(item.specialSettings) === 'formula',
  )) {
    const text = readDefaultFormulaText(field.specialSettings);
    for (const { label: ref, start, end } of scanFormulaReferences(text)) {
      const graph = buildFieldDependencyGraph(fields, {
        id: field.id,
        text: text.slice(start, end),
      });
      if (!graph.get(field.id)?.length)
        return `字段「${field.label || field.id}」的公式引用了不存在的字段「${ref}」，请修改公式。`;
    }
  }
  return '';
}
