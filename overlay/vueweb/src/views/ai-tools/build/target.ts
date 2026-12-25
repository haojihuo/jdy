import { getFormDefinitionSchema } from '@/service/api/form-designer';
import type { ExtTarget } from '@/service/api/ext-build';
import type { FormSchema } from '@/views/form-designer/types/schema';
import { parseSchema } from './attach-plan';

/** 不能填内容的：布局、查询、流水号 */
const NOT_FILLABLE = new Set(['tabs', 'divider', 'query', 'serial_number']);

export interface LoadedForm {
  definitionId: number;
  formKey: string | null;
  schema: FormSchema;
}

/** 读一张表单最新的定义 */
export async function loadForm(systemId: number, columnId: number): Promise<LoadedForm> {
  const res = await getFormDefinitionSchema({ system_id: systemId, column_id: columnId });
  const schema = parseSchema(res.schema);
  if (!schema) throw new Error('这张表单还没有设计过，请先到表单设计里保存一次。');
  return { definitionId: res.definition.id, formKey: res.definition.form_key, schema };
}

export async function loadTarget(systemId: number, columnId: number, name: string): Promise<ExtTarget> {
  const { schema } = await loadForm(systemId, columnId);
  const fields = schema.fieldSchema.filter((f) => f.visible !== false && !NOT_FILLABLE.has(f.type)).map((f) => ({ id: f.id, label: f.label, type: f.type }));
  return { system_id: systemId, column_id: columnId, form_name: name, fields };
}
