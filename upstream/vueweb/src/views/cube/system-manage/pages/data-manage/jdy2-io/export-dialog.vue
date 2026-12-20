<script setup lang="ts">
/**
 * 导出 Excel（低代码第四波 Z1）：按列表当前的视图 / 筛选 / 关键词 / 排序取数（服务端按数据权限裁剪，≤10000 行），
 * 显示格式和列表一致（复用列表的 formatDisplayValueByColumn），文件名 表单名_yyyyMMdd_HHmm.xlsx。
 * 管理员可以在这里改「谁可以导出」。
 */
import { computed, inject, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import type { FormInstanceItem } from '@/service/api/form-designer';
import {
  type FormsIoScope,
  type FormsIoSettings,
  exportFormsData,
  saveFormsIoExportScope,
} from '@/service/api/jdy2-forms-io';
import { systemManagePageKey } from '../../../service/system-manage-page-key';
import { mapInstanceItemToRow } from '../../../runtime/instance';
import type { ColumnSettingItem } from '../../../types';
import { billingHandled } from './billing-hint';
import { downloadWorkbook, safeFileBase, timestampForFile } from './xlsx-utils';

const props = defineProps<{ scope: FormsIoScope; settings: FormsIoSettings }>();
const emit = defineEmits<{ (e: 'scope-changed', v: 'admins' | 'readers'): void; (e: 'done'): void }>();
const visible = defineModel<boolean>({ required: true });

const page = inject(systemManagePageKey)!;
const { appliedColumnSettingItems, formatDisplayValueByColumn, selectedFd, instanceQuerySignature } = page;

const picked = ref<string[]>([]);
const exporting = ref(false);
const savingScope = ref(false);
const exportScope = ref<'admins' | 'readers'>(props.settings.export_scope);

const allColumns = computed<ColumnSettingItem[]>(() => appliedColumnSettingItems.value);

watch(visible, (v) => {
  if (!v) return;
  picked.value = allColumns.value.filter((c) => c.checked).map((c) => c.key);
  exportScope.value = props.settings.export_scope;
});

function currentQuery(): Record<string, unknown> {
  try {
    const parsed = JSON.parse(instanceQuerySignature.value || '{}') as { query?: Record<string, unknown> };
    return parsed.query ?? {};
  } catch {
    return {};
  }
}

const querySummary = computed(() => {
  const q = currentQuery();
  const parts: string[] = [];
  if (q.status === 'draft') parts.push('草稿');
  else if (q.status) parts.push('已提交');
  const filters = Array.isArray(q.filters) ? q.filters.length : 0;
  if (filters) parts.push(`${filters} 个筛选条件`);
  if (q.keyword) parts.push(`关键词「${String(q.keyword)}」`);
  return parts.length ? `按当前列表条件导出：${parts.join('，')}` : '导出全部数据（列表当前没有筛选）';
});

function subformKeyMap(): Map<string, string> {
  const map = new Map<string, string>();
  for (const item of selectedFd.value?.schema?.fieldSchema ?? []) {
    if (item.type === 'subform') {
      const code = String(item.code || item.id || '');
      if (code) map.set(String(item.id), code);
    }
  }
  return map;
}

function stripHtml(v: unknown): string {
  if (typeof v !== 'string') return '';
  return v
    .replace(/<[^>]*>/g, ' ')
    .replace(/&nbsp;/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();
}

function cellText(col: ColumnSettingItem, value: unknown): string | number {
  if (col.type === 'subform') {
    try {
      const arr = JSON.parse(String(value ?? '[]')) as unknown[];
      return `${Array.isArray(arr) ? arr.length : 0} 行`;
    } catch {
      return '0 行';
    }
  }
  if (col.type === 'rich_text') return stripHtml(value);
  const text = formatDisplayValueByColumn(col, value);
  if (col.type === 'number' && typeof value === 'number' && String(value) === text) return value;
  return text;
}

async function onScopeChange(v: string | number | boolean | undefined) {
  const next = v === 'readers' ? 'readers' : 'admins';
  savingScope.value = true;
  try {
    await saveFormsIoExportScope(props.scope, next);
    emit('scope-changed', next);
    ElMessage.success('已保存');
  } catch (e) {
    exportScope.value = props.settings.export_scope;
    ElMessage.error(e instanceof Error ? e.message : '保存失败');
  } finally {
    savingScope.value = false;
  }
}

async function runExport() {
  const cols = allColumns.value.filter((c) => picked.value.includes(c.key));
  if (!cols.length) {
    ElMessage.warning('至少选一列');
    return;
  }
  exporting.value = true;
  try {
    const q = currentQuery();
    const res = await exportFormsData(props.scope, { ...q, columns: cols.map((c) => c.key) });
    const keyMap = subformKeyMap();
    const rows: Array<Array<string | number | null>> = [cols.map((c) => c.label)];
    for (const item of res.items) {
      const row = mapInstanceItemToRow(item as unknown as FormInstanceItem, cols, keyMap);
      rows.push(cols.map((c) => cellText(c, row[c.key])));
    }
    const base = safeFileBase(res.file_base || props.settings.file_base);
    await downloadWorkbook(`${base}_${timestampForFile()}.xlsx`, [
      { name: '数据', rows, widths: cols.map(() => 18) },
    ]);
    ElMessage.success(`已导出 ${res.total} 条`);
    emit('done');
    visible.value = false;
  } catch (e) {
    if (!billingHandled(e)) ElMessage.error(e instanceof Error ? e.message : '导出失败');
  } finally {
    exporting.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" title="导出数据" width="620px" append-to-body destroy-on-close>
    <p class="jdy2-io-tip">
      {{ querySummary }}。只导出你有权查看的数据，一次最多 {{ settings.billing?.export_limit ?? settings.limits.max_export_rows }} 条<template
        v-if="settings.billing?.plan_export_limit != null && settings.billing.plan_export_limit < settings.limits.max_export_rows"
        >（当前套餐单次上限 {{ settings.billing.plan_export_limit }} 条，升级套餐可提高）</template
      >。
    </p>
    <div class="jdy2-io-cols">
      <ElCheckboxGroup v-model="picked">
        <ElCheckbox v-for="c in allColumns" :key="c.key" :value="c.key">{{ c.label }}</ElCheckbox>
      </ElCheckboxGroup>
    </div>
    <div v-if="settings.is_admin" class="jdy2-io-scope">
      <span class="jdy2-io-label">谁可以导出</span>
      <ElRadioGroup v-model="exportScope" size="small" :disabled="savingScope" @change="onScopeChange">
        <ElRadio value="admins">仅管理员</ElRadio>
        <ElRadio value="readers">所有能查看数据的人</ElRadio>
      </ElRadioGroup>
    </div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="exporting" :disabled="!settings.can_export" @click="runExport">导出</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.jdy2-io-tip {
  margin: 0 0 12px;
  color: var(--el-text-color-regular);
  line-height: 1.6;
}
.jdy2-io-cols {
  max-height: 280px;
  overflow: auto;
  padding: 8px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 4px;
}
.jdy2-io-scope {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-top: 16px;
}
.jdy2-io-label {
  color: var(--el-text-color-secondary);
}
</style>
