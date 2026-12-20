<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import {
  type ExternalConnection,
  type RemoteColumn,
  type SelectedDbField,
  createDatabaseDataset,
  deleteConnection,
  listConnections,
  listRemoteFields,
  listRemoteTables,
} from '../../../api/connections';
import CreateConnectionDialog from './CreateConnectionDialog.vue';
import DatabaseConnectionSelect from './DatabaseConnectionSelect.vue';
import DatabaseFieldSelector from './DatabaseFieldSelector.vue';
import SelectedFieldTable from './SelectedFieldTable.vue';

const props = defineProps<{
  visible: boolean;
  appId: number;
}>();

const emit = defineEmits<{
  (e: 'close'): void;
  (
    e: 'created',
    payload: { sourceType: 'database'; datasetCode: string; datasetName: string },
  ): void;
}>();

const connections = ref<ExternalConnection[]>([]);
const connLoading = ref(false);
const connectionId = ref<number | null>(null);
const databaseName = ref('');
const tableName = ref('');
const datasetName = ref('');
const tables = ref<Array<{ table_name: string; table_comment: string | null }>>([]);
const tablesLoading = ref(false);
const columns = ref<RemoteColumn[]>([]);
const fieldsLoading = ref(false);
const selectedKeys = ref<string[]>([]);
const selectedFields = ref<SelectedDbField[]>([]);
const submitting = ref(false);
const error = ref('');

const connDialogVisible = ref(false);
const editingConn = ref<ExternalConnection | null>(null);

const activeConnection = computed(
  () => connections.value.find((c) => c.id === connectionId.value) ?? null,
);

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    resetWizard();
    void loadConnections();
  },
);

watch(connectionId, () => {
  databaseName.value = activeConnection.value?.default_database || databaseName.value;
  tables.value = [];
  tableName.value = '';
  columns.value = [];
  selectedKeys.value = [];
  selectedFields.value = [];
});

watch([connectionId, databaseName], () => {
  if (connectionId.value && databaseName.value.trim()) {
    void loadTables();
  }
});

watch([connectionId, databaseName, tableName], () => {
  if (connectionId.value && databaseName.value.trim() && tableName.value) {
    void loadFields();
  }
});

function resetWizard(): void {
  connectionId.value = null;
  databaseName.value = '';
  tableName.value = '';
  datasetName.value = '';
  tables.value = [];
  columns.value = [];
  selectedKeys.value = [];
  selectedFields.value = [];
  error.value = '';
  submitting.value = false;
}

async function loadConnections(): Promise<void> {
  connLoading.value = true;
  error.value = '';
  try {
    connections.value = await listConnections(props.appId);
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '连接列表加载失败';
    connections.value = [];
  } finally {
    connLoading.value = false;
  }
}

async function loadTables(): Promise<void> {
  if (!connectionId.value) return;
  tablesLoading.value = true;
  try {
    tables.value = await listRemoteTables(
      props.appId,
      connectionId.value,
      databaseName.value.trim(),
    );
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '表列表加载失败';
    tables.value = [];
  } finally {
    tablesLoading.value = false;
  }
}

async function loadFields(): Promise<void> {
  if (!connectionId.value || !tableName.value) return;
  fieldsLoading.value = true;
  selectedKeys.value = [];
  selectedFields.value = [];
  try {
    columns.value = await listRemoteFields(
      props.appId,
      connectionId.value,
      databaseName.value.trim(),
      tableName.value,
    );
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '字段加载失败';
    columns.value = [];
  } finally {
    fieldsLoading.value = false;
  }
}

function syncSelectedFields(): void {
  const map = new Map(selectedFields.value.map((f) => [f.source_column_name, f]));
  const next: SelectedDbField[] = [];
  for (const key of selectedKeys.value) {
    const col = columns.value.find((c) => c.column_name === key);
    if (!col) continue;
    const prev = map.get(key);
    next.push(
      prev ?? {
        source_column_name: col.column_name,
        field_name: col.column_comment || col.column_name,
        field_code: col.column_name,
        field_type: col.field_type,
      },
    );
  }
  selectedFields.value = next;
}

function onToggleField(col: RemoteColumn, checked: boolean): void {
  const set = new Set(selectedKeys.value);
  if (checked) set.add(col.column_name);
  else set.delete(col.column_name);
  selectedKeys.value = [...set];
  syncSelectedFields();
}

function onSelectAll(checked: boolean): void {
  if (checked) {
    selectedKeys.value = columns.value.map((c) => c.column_name);
  } else {
    selectedKeys.value = [];
  }
  syncSelectedFields();
}

function onUpdateField(index: number, patch: Partial<SelectedDbField>): void {
  const row = selectedFields.value[index];
  if (!row) return;
  selectedFields.value[index] = { ...row, ...patch };
}

function onRemoveField(index: number): void {
  const row = selectedFields.value[index];
  if (!row) return;
  selectedFields.value.splice(index, 1);
  selectedKeys.value = selectedKeys.value.filter((k) => k !== row.source_column_name);
}

async function onConfirm(): Promise<void> {
  error.value = '';
  if (!connectionId.value || !databaseName.value.trim() || !tableName.value) {
    error.value = '请选择连接、数据库与表';
    return;
  }
  if (!datasetName.value.trim()) {
    error.value = '请填写数据集名称';
    return;
  }
  if (selectedFields.value.length === 0) {
    error.value = '请至少选择一个字段';
    return;
  }
  submitting.value = true;
  try {
    const result = await createDatabaseDataset(props.appId, {
      dataset_name: datasetName.value.trim(),
      connection_id: connectionId.value,
      database_name: databaseName.value.trim(),
      table_name: tableName.value,
      fields: selectedFields.value,
    });
    emit('created', {
      sourceType: 'database',
      datasetCode: result.source_code,
      datasetName: result.dataset_name,
    });
    emit('close');
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '创建失败';
  } finally {
    submitting.value = false;
  }
}

function openCreateConn(): void {
  editingConn.value = null;
  connDialogVisible.value = true;
}

function openEditConn(row: ExternalConnection): void {
  editingConn.value = row;
  connDialogVisible.value = true;
}

async function onDeleteConn(row: ExternalConnection): Promise<void> {
  const accepted = await confirmDelete({
    message: `确定删除连接「${row.connection_name}」？`,
  });
  if (!accepted) return;
  try {
    await deleteConnection(props.appId, row.id);
    if (connectionId.value === row.id) connectionId.value = null;
    await loadConnections();
  } catch (e: unknown) {
    error.value = e instanceof Error ? e.message : '删除失败';
  }
}

async function onConnSaved(): Promise<void> {
  await loadConnections();
}

const canSubmit = computed(
  () =>
    connectionId.value &&
    databaseName.value.trim() &&
    tableName.value &&
    datasetName.value.trim() &&
    selectedFields.value.length > 0,
);

/** 三栏可拖拽宽度（px） */
const leftPaneWidth = ref(268);
const centerPaneWidth = ref(300);
const resizingPane = ref<'left' | 'center' | null>(null);

function onPaneResizeStart(which: 'left' | 'center', event: MouseEvent): void {
  resizingPane.value = which;
  const startX = event.clientX;
  const startLeft = leftPaneWidth.value;
  const startCenter = centerPaneWidth.value;

  const onMove = (ev: MouseEvent): void => {
    const dx = ev.clientX - startX;
    if (which === 'left') {
      leftPaneWidth.value = Math.min(400, Math.max(220, startLeft + dx));
    } else {
      centerPaneWidth.value = Math.min(520, Math.max(240, startCenter + dx));
    }
  };

  const onUp = (): void => {
    resizingPane.value = null;
    document.removeEventListener('mousemove', onMove);
    document.removeEventListener('mouseup', onUp);
    document.body.style.cursor = '';
    document.body.style.userSelect = '';
  };

  document.addEventListener('mousemove', onMove);
  document.addEventListener('mouseup', onUp);
  document.body.style.cursor = 'col-resize';
  document.body.style.userSelect = 'none';
}
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="drawer-mask" @click.self="emit('close')">
      <aside
        class="drawer"
        role="dialog"
        aria-modal="true"
        aria-labelledby="db-dataset-drawer-title"
      >
        <header class="drawer__header">
          <div>
            <p class="drawer__eyebrow">从数据库</p>
            <h2 id="db-dataset-drawer-title" class="drawer__title">新建数据集（数据库类型）</h2>
          </div>
          <button type="button" class="drawer__close" aria-label="关闭" @click="emit('close')">
            ×
          </button>
        </header>

        <div class="drawer__layout" :class="{ 'drawer__layout--resizing': resizingPane !== null }">
          <aside class="drawer__pane drawer__left" :style="{ width: `${leftPaneWidth}px` }">
            <div class="section-head">
              <h4 class="section-title">数据源与表</h4>
              <button type="button" class="section-head__action" @click="openCreateConn">
                新建连接
              </button>
            </div>
            <div class="drawer__left-body no-scrollbar">
              <DatabaseConnectionSelect
                v-model="connectionId"
                :connections="connections"
                :loading="connLoading"
                @edit="openEditConn"
                @delete="onDeleteConn"
              />
              <div class="form-row">
                <label>数据库名</label>
                <input v-model.trim="databaseName" type="text" placeholder="如 sales" />
              </div>
              <div class="form-row">
                <label>数据表</label>
                <select v-model="tableName" :disabled="tablesLoading || tables.length === 0">
                  <option value="">请选择表</option>
                  <option v-for="t in tables" :key="t.table_name" :value="t.table_name">
                    {{ t.table_name }}{{ t.table_comment ? `（${t.table_comment}）` : '' }}
                  </option>
                </select>
                <p v-if="tablesLoading" class="mini-hint">表加载中...</p>
              </div>
              <div class="form-row">
                <label>数据集名称</label>
                <input v-model.trim="datasetName" type="text" placeholder="请输入数据集名称" />
              </div>
            </div>
          </aside>

          <div
            class="pane-resizer"
            role="separator"
            aria-orientation="vertical"
            aria-label="调整左侧栏宽度"
            @mousedown.prevent="onPaneResizeStart('left', $event)"
          />

          <section
            class="drawer__pane drawer__center no-scrollbar"
            :style="{ width: `${centerPaneWidth}px` }"
          >
            <h4 class="section-title">字段选择</h4>
            <DatabaseFieldSelector
              :columns="columns"
              :selected-keys="selectedKeys"
              :loading="fieldsLoading"
              @toggle="onToggleField"
              @select-all="onSelectAll"
            />
          </section>

          <div
            class="pane-resizer"
            role="separator"
            aria-orientation="vertical"
            aria-label="调整中间栏宽度"
            @mousedown.prevent="onPaneResizeStart('center', $event)"
          />

          <section class="drawer__pane drawer__right drawer__pane--grow no-scrollbar">
            <h4 class="section-title">已选字段（{{ selectedFields.length }}）</h4>
            <SelectedFieldTable
              :fields="selectedFields"
              @update-field="onUpdateField"
              @remove="onRemoveField"
            />
          </section>
        </div>

        <p v-if="error" class="drawer__error">{{ error }}</p>

        <footer class="drawer__footer">
          <button type="button" class="btn ghost" @click="emit('close')">取消</button>
          <button
            type="button"
            class="btn primary"
            :disabled="!canSubmit || submitting"
            @click="onConfirm"
          >
            {{ submitting ? '创建中...' : '确认创建' }}
          </button>
        </footer>
      </aside>
    </div>

    <CreateConnectionDialog
      :visible="connDialogVisible"
      :app-id="appId"
      :editing="editingConn"
      @close="connDialogVisible = false"
      @saved="onConnSaved"
    />
  </Teleport>
</template>

<style scoped>
.drawer-mask {
  position: fixed;
  inset: 0;
  z-index: 60;
  display: flex;
  justify-content: flex-end;
  background: rgba(15, 23, 42, 0.35);
}
.drawer {
  width: min(1320px, 98vw);
  height: 100%;
  display: flex;
  flex-direction: column;
  background: #fff;
  box-shadow: -10px 0 30px rgba(15, 23, 42, 0.16);
  overflow: hidden;
}
.drawer__header {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  padding: 18px 20px;
  border-bottom: 1px solid #e5e7eb;
  flex-shrink: 0;
}
.drawer__eyebrow {
  margin: 0 0 4px;
  font-size: 12px;
  color: #1677ff;
  font-weight: 600;
}
.drawer__title {
  margin: 4px 0 0;
  font-size: 20px;
  font-weight: 600;
  color: #0f172a;
}
.drawer__close {
  width: 36px;
  height: 36px;
  border: 1px solid #d1d5db;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  font-size: 22px;
  color: #64748b;
  flex-shrink: 0;
}
.drawer__layout {
  display: flex;
  flex: 1;
  min-height: 0;
  min-width: 0;
  overflow: hidden;
}
.drawer__layout--resizing {
  cursor: col-resize;
  user-select: none;
}
.drawer__pane {
  flex-shrink: 0;
  display: flex;
  flex-direction: column;
  min-height: 0;
  min-width: 0;
  padding: 14px 16px;
  overflow: hidden;
}
.drawer__pane--grow {
  flex: 1 1 auto;
  min-width: 380px;
}
.drawer__left {
  background: #f8fafc;
}
.drawer__center,
.drawer__right {
  overflow: auto;
  overflow-x: hidden;
}
.pane-resizer {
  flex-shrink: 0;
  width: 6px;
  margin: 0 -1px;
  cursor: col-resize;
  background: transparent;
  position: relative;
  z-index: 2;
  transition: background 0.15s ease;
}
.pane-resizer::after {
  content: '';
  position: absolute;
  top: 0;
  bottom: 0;
  left: 2px;
  width: 2px;
  background: #e5e7eb;
  border-radius: 1px;
  transition: background 0.15s ease;
}
.pane-resizer:hover::after,
.drawer__layout--resizing .pane-resizer::after {
  background: #1677ff;
}
.section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 12px;
  flex-shrink: 0;
}
.section-head .section-title {
  margin: 0;
}
.section-head__action {
  flex-shrink: 0;
  height: 30px;
  padding: 0 12px;
  font-size: 13px;
  font-weight: 500;
  color: #1677ff;
  background: #eff6ff;
  border: 1px solid #91caff;
  border-radius: 8px;
  cursor: pointer;
  white-space: nowrap;
}
.section-head__action:hover {
  background: #dbeafe;
}
.drawer__left-body {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  overflow-x: hidden;
}
.no-scrollbar {
  scrollbar-width: none;
  -ms-overflow-style: none;
}
.no-scrollbar::-webkit-scrollbar {
  display: none;
  width: 0;
  height: 0;
}
.section-title {
  margin: 0 0 10px;
  font-size: 13px;
  font-weight: 600;
  color: #334155;
}
.drawer__left .form-row {
  margin-top: 12px;
  min-width: 0;
}
.form-row {
  margin-top: 12px;
}
.form-row label {
  display: block;
  margin-bottom: 6px;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.form-row input,
.form-row select {
  width: 100%;
  height: 34px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 8px;
  box-sizing: border-box;
}
.mini-hint {
  margin: 4px 0 0;
  font-size: 11px;
  color: #94a3b8;
}
.drawer__error {
  margin: 0;
  padding: 8px 20px;
  font-size: 13px;
  color: #dc2626;
  background: #fef2f2;
  flex-shrink: 0;
}
.drawer__footer {
  display: flex;
  justify-content: flex-end;
  gap: 10px;
  padding: 14px 20px;
  border-top: 1px solid #e5e7eb;
  flex-shrink: 0;
  background: #fff;
}
.btn {
  height: 36px;
  padding: 0 16px;
  border-radius: 8px;
  font-size: 14px;
  cursor: pointer;
  border: 1px solid transparent;
}
.btn.primary {
  background: #1677ff;
  color: #fff;
}
.btn.ghost {
  background: #fff;
  border-color: #dbe2ea;
  color: #475569;
}
.btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}
</style>
