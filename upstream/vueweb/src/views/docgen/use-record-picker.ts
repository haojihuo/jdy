import { ref } from 'vue';
import { fetchDocgenFields } from '@/service/api/docgen';
import { queryFormInstances } from '@/service/api/form-designer';
import { loadApprovalFormSchema } from '@/views/approval-app/utils/form-display';

/** 挑一张已提交的单子：从表单自己的列表接口取，本人看不到的不会出现 */

const TITLE_TYPES = ['serial_number', 'input_text', 'textarea', 'select', 'radio'];

function textOf(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value)) return value.map(textOf).filter(Boolean).join('、');
  if (typeof value === 'object') {
    const o = value as Record<string, unknown>;
    return textOf(o.label ?? o.name ?? o.text ?? '');
  }
  return String(value).trim();
}

export function useRecordPicker(systemId: number, columnId: number) {
  const records = ref<Array<{ id: string; title: string; time: string }>>([]);
  const loading = ref(false);
  const error = ref('');
  const listed = ref(false);
  let fields: Array<{ id: string; code: string }> = [];
  let definitionId = 0;
  let seq = 0;

  async function search(keyword = '') {
    seq += 1;
    const mine = seq;
    loading.value = true;
    error.value = '';
    try {
      const word = keyword.trim();
      const res = await queryFormInstances({
        system_id: systemId,
        column_id: columnId,
        definition_id: definitionId,
        status: 'submitted',
        page: 1,
        per_page: 20,
        ...(word && fields.length ? { keyword: word, keyword_field_ids: fields.map((f) => f.id) } : {}),
      });
      if (mine !== seq) return;
      records.value = res.items.map((item) => ({
        id: item.mongo_instance_id,
        title: fields.map((f) => textOf(item.root_values?.[f.code] ?? item.root_values?.[f.id])).filter(Boolean).slice(0, 2).join(' · ').slice(0, 60) || '（没有文字内容的单子）',
        time: (item.created_at ?? '').replace('T', ' ').slice(0, 16),
      }));
    } catch {
      if (mine === seq) error.value = '单子列表没有取到，请重试';
    } finally {
      if (mine === seq) {
        loading.value = false;
        listed.value = true;
      }
    }
  }

  async function start() {
    loading.value = true;
    error.value = '';
    try {
      const [catalog, schema] = await Promise.all([fetchDocgenFields(systemId, columnId), loadApprovalFormSchema(systemId, columnId)]);
      definitionId = catalog.definition_id;
      const codes = new Map((schema?.fieldSchema ?? []).map((f) => [String(f.id), String(f.code || f.id)]));
      fields = catalog.root
        .filter((f) => TITLE_TYPES.includes(f.type))
        .sort((a, b) => Number(b.type === 'serial_number') - Number(a.type === 'serial_number'))
        .slice(0, 5)
        .map((f) => ({ id: f.id, code: codes.get(f.id) ?? f.id }));
      await search();
    } catch {
      error.value = '单子列表没有取到，请重试';
      loading.value = false;
    }
  }

  return { records, loading, error, listed, search, start };
}
