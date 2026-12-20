<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  Delete,
  DocumentCopy,
  Download,
  Edit,
  EditPen,
  Files,
  Star,
  StarFilled,
  Upload,
} from '@element-plus/icons-vue';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import StandardDialog from '@/components/common/standard-dialog.vue';
import { getPrintTemplate } from '@/views/form-print/service/print-template';
import type { PrintTemplateListItem } from '@/views/form-print/service/print-template-types';
import type { useSheetPersist } from '../composables/use-sheet-persist';
import BatchExportDialog from './batch-export-dialog.vue';

defineOptions({ name: 'PrintTemplateListDialog' });

const props = defineProps<{
  systemId?: number;
  columnId?: number;
  persist: ReturnType<typeof useSheetPersist>;
  devMode?: boolean;
  cloning?: boolean;
  /** 正在打开的模板，对应行「打开」按钮 loading */
  openingId?: number | null;
}>();

const emit = defineEmits<{
  select: [id: number];
  clone: [id: number];
  openPresetLibrary: [];
}>();

const visible = defineModel<boolean>({ required: true });
const batchExportVisible = ref(false);
const batchExportTarget = ref<{ id: number; name: string } | null>(null);
/** 行内操作互斥，避免连点叠请求 */
const busyId = ref<number | null>(null);
const busyKind = ref<'rename' | 'export' | 'default' | 'delete' | null>(null);

/** 编辑器当前打开的模板 id（与「默认」无关） */
const editingTemplateId = computed(() => {
  const id = props.persist.templateId.value;
  if (id == null || id === undefined) return null;
  const n = Number(id);
  return Number.isFinite(n) && n > 0 ? n : null;
});

function isEditing(id: number): boolean {
  return editingTemplateId.value != null && Number(id) === editingTemplateId.value;
}

const rowLocked = computed(
  () => busyId.value != null || props.openingId != null || Boolean(props.cloning),
);

function isOpening(id: number): boolean {
  return props.openingId === id;
}

function isBusy(id: number, kind: typeof busyKind.value): boolean {
  return busyId.value === id && busyKind.value === kind;
}

watch(visible, (v) => {
  if (v) {
    // 尊重 TTL：刚打开编辑器已拉过列表时不必再 force，避免弹窗一开就卡
    void props.persist.refreshList({ force: props.persist.templateList.value.length === 0 });
  }
});

function onBatchExport(tpl: any): void {
  batchExportTarget.value = { id: tpl.id, name: tpl.name };
  batchExportVisible.value = true;
}

async function onCreateTemplate(): Promise<void> {
  try {
    const { value: name } = await ElMessageBox.prompt('请输入模板名称', '新建打印模板', {
      inputValue: '',
      inputPlaceholder: '输入模板名称',
      confirmButtonText: '创建',
      cancelButtonText: '取消',
      inputValidator: (val: string) => {
        if (!val?.trim()) return '模板名称不能为空';
        if (val.trim().length > 128) return '模板名称不能超过 128 个字符';
        return true;
      },
    });
    if (!name?.trim()) return;
    // 新建 = 空白画布；复制请用列表里的「复制模板」
    const id = await props.persist.saveAs(name.trim());
    if (id) {
      visible.value = false;
      emit('select', id);
    }
  } catch {
    // cancelled
  }
}

async function onDeleteTemplate(id: number, name: string): Promise<void> {
  if (rowLocked.value) return;
  const tpl = props.persist.templateList.value.find((t: { id: number }) => t.id === id);
  const tip = (tpl as any)?.is_default
    ? `「${name}」是当前默认模板，删除后不可恢复。确定删除？`
    : `确定删除模板「${name}」？删除后不可恢复。`;
  const accepted = await confirmDelete({ title: '删除模板', message: tip });
  if (!accepted) return;
  busyId.value = id;
  busyKind.value = 'delete';
  try {
    await props.persist.remove(id);
  } finally {
    if (busyKind.value === 'delete') {
      busyId.value = null;
      busyKind.value = null;
    }
  }
}

async function onSetDefault(id: number): Promise<void> {
  if (rowLocked.value) return;
  const tpl = props.persist.templateList.value.find((t: { id: number }) => t.id === id);
  if (!tpl) return;
  try {
    await ElMessageBox.confirm(
      `将「${tpl.name}」设为默认模板？打开表单打印时将优先使用它。`,
      '设为默认',
      {
        type: 'info',
        confirmButtonText: '设为默认',
        cancelButtonText: '取消',
      },
    );
    busyId.value = id;
    busyKind.value = 'default';
    await props.persist.markDefault(id);
  } catch {
    // cancelled
  } finally {
    if (busyKind.value === 'default') {
      busyId.value = null;
      busyKind.value = null;
    }
  }
}

async function onRenameTemplate(id: number, currentName: string): Promise<void> {
  if (rowLocked.value) return;
  try {
    const { value: name } = await ElMessageBox.prompt('请输入新的模板名称', '重命名模板', {
      inputValue: currentName,
      inputPlaceholder: '输入模板名称',
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      inputValidator: (val: string) => {
        if (!val?.trim()) return '模板名称不能为空';
        if (val.trim().length > 128) return '模板名称不能超过 128 个字符';
        return true;
      },
    });
    if (!name?.trim() || name.trim() === currentName) return;
    busyId.value = id;
    busyKind.value = 'rename';
    await props.persist.rename(id, name.trim());
  } catch {
    // cancelled
  } finally {
    if (busyKind.value === 'rename') {
      busyId.value = null;
      busyKind.value = null;
    }
  }
}

function onEditTemplate(id: number): void {
  if (rowLocked.value) return;
  emit('select', id);
}

function onCloneClick(id: number): void {
  if (rowLocked.value) return;
  emit('clone', id);
}

/** print-service APP_TIMEZONE=UTC；无时区的字符串按 UTC 解析，再显示为本地时间 */
function formatDate(dateStr: string | null): string {
  if (!dateStr) return '-';
  try {
    const raw = String(dateStr).trim();
    let d: Date;
    if (/^\d{4}-\d{2}-\d{2}[T\s]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/.test(raw)) {
      const hasTz = /Z$|[+-]\d{2}:?\d{2}$/.test(raw);
      const normalized = raw.includes('T') ? raw : raw.replace(' ', 'T');
      d = new Date(hasTz ? normalized : `${normalized}Z`);
    } else {
      d = new Date(raw);
    }
    if (Number.isNaN(d.getTime())) return dateStr;
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}`;
  } catch {
    return dateStr;
  }
}

async function onExportTemplate(tpl: PrintTemplateListItem): Promise<void> {
  if (rowLocked.value) return;
  busyId.value = tpl.id;
  busyKind.value = 'export';
  try {
    // 列表项只有元数据，需拉详情拿完整 data
    const detail = await getPrintTemplate(tpl.id, props.systemId);
    const data = detail.data;
    if (!data || !(data as any).cells) {
      ElMessage.warning('该模板无数据可导出');
      return;
    }

    const exportObj = {
      name: tpl.name,
      version: '3.0',
      schemaVersion: '3.0',
      exportedAt: new Date().toISOString(),
      data,
    };

    const blob = new Blob([JSON.stringify(exportObj, null, 2)], { type: 'application/json' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `${tpl.name || '模板'}.json`;
    a.click();
    URL.revokeObjectURL(url);
    ElMessage.success('已导出');
  } catch (e: any) {
    ElMessage.error(`导出失败：${e?.message || '未知错误'}`);
  } finally {
    if (busyKind.value === 'export') {
      busyId.value = null;
      busyKind.value = null;
    }
  }
}

const fileInputRef = ref<HTMLInputElement | null>(null);

function onImportClick(): void {
  fileInputRef.value?.click();
}

async function onFileSelected(e: Event): Promise<void> {
  const input = e.target as HTMLInputElement;
  const file = input.files?.[0];
  if (!file) return;

  const MAX_IMPORT_BYTES = 5 * 1024 * 1024;
  if (file.size > MAX_IMPORT_BYTES) {
    ElMessage.error('模板文件过大（上限 5MB）');
    input.value = '';
    return;
  }

  try {
    const text = await file.text();
    const obj = JSON.parse(text);
    const { validateTemplateData, TEMPLATE_SCHEMA_VERSION } = await import(
      '../utils/template-data-validate'
    );
    const checked = validateTemplateData(obj);
    if (!checked.ok) {
      ElMessage.error(`无效的模板文件：${checked.errors[0] || '结构校验失败'}`);
      return;
    }
    if (checked.warnings.length) {
      console.warn('[Import]', checked.warnings);
    }

    const baseName =
      typeof obj.name === 'string' && obj.name.trim()
        ? obj.name.trim()
        : `导入模板(${checked.schemaVersion || TEMPLATE_SCHEMA_VERSION})`;
    const name = baseName.includes('(导入)') ? baseName : `${baseName} (导入)`;
    const id = await props.persist.saveAs(name, checked.data, { skipConfirm: true });
    if (id) {
      ElMessage.success(`已导入「${name}」`);
      emit('select', id);
    }
  } catch (err: any) {
    ElMessage.error(`导入失败：${err?.message || '文件格式错误'}`);
  } finally {
    input.value = '';
  }
}
</script>

<template>
  <StandardDialog v-model="visible" title="我的打印模板" width="640px" :show-fullscreen="false">
    <div class="tpl-list">
      <div class="tpl-list__header">
        <div class="tpl-list__header-text">
          <span class="tpl-list__count">共 {{ persist.templateList.value.length }} 个模板</span>
          <span class="tpl-list__hint">仅显示本表单已保存的打印模板</span>
        </div>
        <div class="tpl-list__header-actions">
          <!-- 暂时隐藏：平台模板入口后续再开放 -->
          <ElButton v-if="false" size="small" @click="emit('openPresetLibrary')">
            选用平台模板
          </ElButton>
          <ElButton size="small" :icon="Upload" @click="onImportClick">导入模板</ElButton>
          <ElButton type="primary" size="small" @click="onCreateTemplate">新建模板</ElButton>
        </div>
        <input
          ref="fileInputRef"
          type="file"
          accept=".json"
          style="display: none"
          @change="onFileSelected"
        />
      </div>

      <div v-if="!persist.templateList.value.length" class="tpl-list__empty">
        <p>还没有打印模板</p>
        <p class="tpl-list__empty-sub">可「新建模板」从空白开始，或「导入模板」沿用已有版式</p>
      </div>

      <div v-else class="tpl-list__items">
        <div
          v-for="tpl in persist.templateList.value"
          :key="tpl.id"
          class="tpl-item"
          :class="{ 'tpl-item--editing': isEditing(tpl.id) }"
        >
          <div class="tpl-item__info">
            <div class="tpl-item__name">{{ tpl.name }}</div>
            <div class="tpl-item__meta">创建时间：{{ formatDate(tpl.created_at) }}</div>
          </div>
          <div class="tpl-item__actions">
            <ElTooltip
              :content="isEditing(tpl.id) ? '当前正在编辑此模板' : '打开此模板'"
              placement="top"
            >
              <ElButton
                size="small"
                :icon="Edit"
                circle
                :type="isEditing(tpl.id) ? 'primary' : 'default'"
                :loading="isOpening(tpl.id)"
                :disabled="rowLocked && !isOpening(tpl.id)"
                @click="onEditTemplate(tpl.id)"
              />
            </ElTooltip>
            <ElTooltip content="重命名" placement="top">
              <ElButton
                size="small"
                :icon="EditPen"
                circle
                :loading="isBusy(tpl.id, 'rename')"
                :disabled="rowLocked && !isBusy(tpl.id, 'rename')"
                @click.stop="onRenameTemplate(tpl.id, tpl.name)"
              />
            </ElTooltip>
            <ElTooltip content="复制模板" placement="top">
              <ElButton
                size="small"
                :icon="DocumentCopy"
                circle
                :loading="cloning"
                :disabled="rowLocked && !cloning"
                @click="onCloneClick(tpl.id)"
              />
            </ElTooltip>
            <ElTooltip :content="tpl.is_default ? '已是默认模板' : '设为默认'" placement="top">
              <ElButton
                size="small"
                :icon="tpl.is_default ? StarFilled : Star"
                :type="tpl.is_default ? 'warning' : 'default'"
                circle
                :loading="isBusy(tpl.id, 'default')"
                :disabled="tpl.is_default || (rowLocked && !isBusy(tpl.id, 'default'))"
                @click.stop="onSetDefault(tpl.id)"
              />
            </ElTooltip>
            <ElTooltip v-if="props.devMode" content="批量导出 PDF" placement="top">
              <ElButton
                size="small"
                :icon="Files"
                circle
                :disabled="rowLocked"
                @click.stop="onBatchExport(tpl)"
              />
            </ElTooltip>
            <ElTooltip content="导出模板" placement="top">
              <ElButton
                size="small"
                :icon="Download"
                circle
                :loading="isBusy(tpl.id, 'export')"
                :disabled="rowLocked && !isBusy(tpl.id, 'export')"
                @click.stop="onExportTemplate(tpl)"
              />
            </ElTooltip>
            <ElTooltip content="删除模板" placement="top">
              <ElButton
                size="small"
                :icon="Delete"
                type="danger"
                circle
                :loading="isBusy(tpl.id, 'delete')"
                :disabled="rowLocked && !isBusy(tpl.id, 'delete')"
                @click.stop="onDeleteTemplate(tpl.id, tpl.name)"
              />
            </ElTooltip>
          </div>
        </div>
      </div>
    </div>
  </StandardDialog>

  <BatchExportDialog
    v-model="batchExportVisible"
    :template-id="batchExportTarget?.id ?? null"
    :template-name="batchExportTarget?.name ?? ''"
    :system-id="systemId"
  />
</template>

<style scoped lang="scss">
.tpl-list {
  min-height: 200px;
}

.tpl-list__header {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
}

.tpl-list__header-text {
  display: flex;
  flex-direction: column;
  gap: 4px;
  min-width: 0;
}

.tpl-list__count {
  font-size: 13px;
  color: var(--el-text-color-secondary);
  flex-shrink: 0;
}

.tpl-list__hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  line-height: 1.4;
}

.tpl-list__header-actions {
  display: flex;
  flex-direction: row;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
}

.tpl-list__empty {
  padding: 40px 16px;
  text-align: center;
  color: var(--el-text-color-placeholder);
  font-size: 14px;

  p {
    margin: 0;
  }
}

.tpl-list__empty-sub {
  margin-top: 8px !important;
  font-size: 12px;
  line-height: 1.5;
}

.tpl-list__items {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.tpl-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  transition:
    border-color 0.2s,
    background 0.2s;

  &:hover {
    border-color: var(--el-border-color);
    background: var(--el-fill-color-lighter);
  }
}

/** 仅「正在编辑」用蓝高亮；「默认」绝不单独套这套样式 */
.tpl-item--editing {
  border-color: var(--el-color-primary-light-5);
  background: var(--el-color-primary-light-9);
  box-shadow: inset 3px 0 0 var(--el-color-primary);
}

.tpl-item--editing .tpl-item__name {
  color: var(--el-color-primary-dark-2);
}

.tpl-item__info {
  flex: 1;
  min-width: 0;
}

.tpl-item__name {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 14px;
  font-weight: 500;
  color: var(--el-text-color-primary);
}

.tpl-item__meta {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.tpl-item__actions {
  display: flex;
  gap: 4px;
  flex-shrink: 0;
  margin-left: 16px;
}
</style>
