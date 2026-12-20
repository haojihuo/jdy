<script setup lang="ts">
import { computed, ref } from 'vue';
import { ArrowDown, ArrowRight, Search } from '@element-plus/icons-vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { FIELD_TYPE_LABEL_MAP } from '@/views/form-designer/types/schema';
import {
  type QrConfigListItem,
  configMatchesField,
  formatQrCanvasLabel,
  listFormPrintSystemQrConfigs,
  systemQrDesc,
  systemQrKindLabel,
} from '@/views/form-print/service/qr-studio-print';
import {
  isSubformChildField,
  listSubformContainers,
  subformContainerIdSet,
} from '../utils/subform-containers';

defineOptions({ name: 'PrintTemplateFieldSidebar' });

const props = defineProps<{
  fields: PersistedFieldSchema[];
  /** 本栏目可用的字段码配置 */
  qrConfigs?: QrConfigListItem[];
  qrConfigsLoading?: boolean;
  qrConfigsError?: boolean;
}>();

const emit = defineEmits<{
  retryQrConfigs: [];
}>();

const searchQuery = ref('');
const subformsCollapsed = ref(false);
const subformCollapsedMap = ref<Record<string, boolean>>({});

function isSubformCollapsed(subformId: string): boolean {
  return subformCollapsedMap.value[subformId] ?? false;
}

function toggleSubform(subformId: string): void {
  subformCollapsedMap.value[subformId] = !isSubformCollapsed(subformId);
}

function toggleSubforms(): void {
  subformsCollapsed.value = !subformsCollapsed.value;
}

const NON_BINDABLE_TYPES = new Set([
  'subform',
  'child_table',
  'divider',
  'tabs',
  'query',
  'select_data',
]);

/** 本表单级二维码（不含系统入口） */
const systemQrConfigs = computed(() => listFormPrintSystemQrConfigs(props.qrConfigs ?? []));

/** 已在 QRStudio 绑过的字段：默认可拖 */
function fieldQrConfig(field: PersistedFieldSchema): QrConfigListItem | undefined {
  if (NON_BINDABLE_TYPES.has(field.type)) return undefined;
  return (props.qrConfigs ?? []).find((c) => configMatchesField(c, field));
}

const mainFields = computed(() => {
  const subformIds = subformContainerIdSet(props.fields);
  const q = searchQuery.value.trim().toLowerCase();
  let list = props.fields.filter(
    (f) =>
      !f.parentId &&
      !subformIds.has(f.id) &&
      !f.tabId &&
      !NON_BINDABLE_TYPES.has(f.type) &&
      !isSubformChildField(f, subformIds),
  );
  if (q) {
    list = list.filter(
      (f) => (f.label ?? '').toLowerCase().includes(q) || (f.code ?? '').toLowerCase().includes(q),
    );
  }
  return list;
});

const subformList = computed(() => {
  const q = searchQuery.value.trim().toLowerCase();
  return listSubformContainers(props.fields)
    .map((f) => {
      let childFields = props.fields.filter(
        (child) => child.parentId === f.id && !NON_BINDABLE_TYPES.has(child.type),
      );
      if (q) {
        childFields = childFields.filter(
          (child) =>
            (child.label ?? '').toLowerCase().includes(q) ||
            (child.code ?? '').toLowerCase().includes(q),
        );
      }
      return { id: f.id, label: f.label, code: f.code, items: childFields };
    })
    .filter((sf) => sf.items.length > 0);
});

const subformCount = computed(() => subformList.value.length);

const tabGroups = computed(() => {
  const groups: { label: string; items: PersistedFieldSchema[] }[] = [];
  const subformIds = subformContainerIdSet(props.fields);
  const q = searchQuery.value.trim().toLowerCase();

  for (const f of props.fields) {
    if (f.type === 'tabs' && !f.parentId) {
      const ss = f.specialSettings as Record<string, unknown>;
      const tabs = Array.isArray(ss?.tabs) ? (ss.tabs as Array<{ id: string; label: string }>) : [];
      for (const tab of tabs) {
        // 页签内真实字段保留；子表容器及其列字段归「子表单」区，不扁平塞进标签页
        let tabFields = props.fields.filter(
          (child) =>
            child.tabId === tab.id &&
            !subformIds.has(child.id) &&
            !isSubformChildField(child, subformIds) &&
            !NON_BINDABLE_TYPES.has(child.type),
        );
        if (q) {
          tabFields = tabFields.filter(
            (child) =>
              (child.label ?? '').toLowerCase().includes(q) ||
              (child.code ?? '').toLowerCase().includes(q),
          );
        }
        if (tabFields.length) {
          groups.push({ label: tab.label, items: tabFields });
        }
      }
    }
  }
  return groups;
});

const SYSTEM_FIELDS = [
  { key: 'created_by', label: '创建人', group: '单据' },
  { key: 'created_at', label: '创建时间', group: '单据' },
  { key: 'updated_at', label: '最后修改时间', group: '单据' },
  { key: 'serial_number', label: '流水号', group: '单据' },
  { key: 'print_date', label: '打印日期', group: '打印' },
  { key: 'page_number', label: '当前页码', group: '打印' },
  { key: 'total_pages', label: '总页数', group: '打印' },
];

// 暂时隐藏“单据信息”分组，保留字段定义和解析能力，后续可按产品确认重新开放。
const HIDDEN_SYSTEM_FIELD_GROUPS = new Set(['单据']);

const systemFieldGroups = computed(() => {
  const groups: { label: string; items: typeof SYSTEM_FIELDS }[] = [
    { label: '单据信息', items: SYSTEM_FIELDS.filter((f) => f.group === '单据') },
    { label: '打印信息', items: SYSTEM_FIELDS.filter((f) => f.group === '打印') },
  ];
  return groups.filter(
    (g) => g.items.length > 0 && !HIDDEN_SYSTEM_FIELD_GROUPS.has(g.items[0]?.group ?? ''),
  );
});

function parentSubformId(field: PersistedFieldSchema): string {
  if (!field.parentId) return '';
  const parent = props.fields.find((item) => item.id === field.parentId);
  return parent?.type === 'subform' ? field.parentId : '';
}

function onFieldDragStart(e: DragEvent, field: PersistedFieldSchema, subformLabel?: string): void {
  if (!e.dataTransfer) return;
  e.dataTransfer.setData('application/print-field-code', field.code ?? field.id);
  e.dataTransfer.setData('application/print-field-label', field.label);
  e.dataTransfer.setData('application/print-field-type', 'field');
  e.dataTransfer.setData('application/print-field-schema-type', field.type);
  const subformId = parentSubformId(field);
  if (subformId) {
    e.dataTransfer.setData('application/print-subform-field-id', subformId);
    if (subformLabel) {
      e.dataTransfer.setData('application/print-subform-label', subformLabel);
    }
  }
  e.dataTransfer.effectAllowed = 'copy';
  setPlainTextDragFallback(e.dataTransfer, {
    'application/print-field-code': field.code ?? field.id,
    'application/print-field-label': field.label,
    'application/print-field-type': 'field',
    'application/print-field-schema-type': field.type,
    ...(subformId ? { 'application/print-subform-field-id': subformId } : {}),
    ...(subformId && subformLabel ? { 'application/print-subform-label': subformLabel } : {}),
  });
}

/** 部分浏览器/嵌入式页面会过滤自定义 MIME，保留一份 JSON 兜底。 */
function setPlainTextDragFallback(
  dataTransfer: DataTransfer,
  knownPayload: Record<string, string> = {},
): void {
  const payload: Record<string, string> = {};
  for (const key of [
    'application/print-field-code',
    'application/print-field-label',
    'application/print-field-type',
    'application/print-field-schema-type',
    'application/print-subform-field-id',
    'application/print-subform-label',
    'application/print-qr-mode',
    'application/print-qr-config-id',
    'application/print-qr-config-name',
    'application/print-qr-scan-action',
    'application/print-qr-canvas-label',
    'application/print-qr-view-mode',
  ]) {
    const value = dataTransfer.getData(key);
    if (value) payload[key] = value;
  }
  Object.assign(payload, knownPayload);
  dataTransfer.setData('text/plain', JSON.stringify({ printField: payload }));
}

function onSubformTableDragStart(
  e: DragEvent,
  sf: { id: string; label: string; code: string },
): void {
  if (!e.dataTransfer) return;
  e.dataTransfer.setData('application/print-field-type', 'subform-table');
  e.dataTransfer.setData('application/print-subform-field-id', sf.id);
  e.dataTransfer.setData('application/print-subform-label', sf.label);
  e.dataTransfer.setData('application/print-field-code', sf.code || sf.id);
  e.dataTransfer.setData('application/print-field-label', sf.label);
  e.dataTransfer.effectAllowed = 'copy';
  setPlainTextDragFallback(e.dataTransfer, {
    'application/print-field-type': 'subform-table',
    'application/print-subform-field-id': sf.id,
    'application/print-subform-label': sf.label,
    'application/print-field-code': sf.code || sf.id,
    'application/print-field-label': sf.label,
  });
}

function onSystemFieldDragStart(e: DragEvent, key: string, label: string): void {
  if (!e.dataTransfer) return;
  e.dataTransfer.setData('application/print-field-code', key);
  e.dataTransfer.setData('application/print-field-label', label);
  e.dataTransfer.setData('application/print-field-type', 'system');
  e.dataTransfer.effectAllowed = 'copy';
  setPlainTextDragFallback(e.dataTransfer, {
    'application/print-field-code': key,
    'application/print-field-label': label,
    'application/print-field-type': 'system',
  });
}

/** 字段旁：已启用的 QRStudio 字段码配置 */
function onFieldQrDragStart(
  e: DragEvent,
  field: PersistedFieldSchema,
  cfg: QrConfigListItem,
  subformLabel?: string,
): void {
  if (!e.dataTransfer) return;
  e.dataTransfer.setData('application/print-field-type', 'qrcode');
  e.dataTransfer.setData('application/print-qr-mode', 'config');
  e.dataTransfer.setData('application/print-qr-config-id', cfg.id);
  e.dataTransfer.setData('application/print-qr-config-name', cfg.name);
  e.dataTransfer.setData('application/print-qr-scan-action', cfg.scanAction);
  if (cfg.viewMode) e.dataTransfer.setData('application/print-qr-view-mode', cfg.viewMode);
  e.dataTransfer.setData('application/print-field-code', field.code ?? field.id);
  e.dataTransfer.setData('application/print-field-label', field.label);
  e.dataTransfer.setData('application/print-field-schema-type', field.type);
  e.dataTransfer.setData(
    'application/print-qr-canvas-label',
    formatQrCanvasLabel(subformLabel ? [subformLabel, field.label] : [field.label]),
  );
  const subformId = parentSubformId(field);
  if (subformId) {
    e.dataTransfer.setData('application/print-subform-field-id', subformId);
    if (subformLabel) {
      e.dataTransfer.setData('application/print-subform-label', subformLabel);
    }
  }
  e.dataTransfer.effectAllowed = 'copy';
  setPlainTextDragFallback(e.dataTransfer, {
    'application/print-field-type': 'qrcode',
    'application/print-qr-mode': 'config',
    'application/print-qr-config-id': cfg.id,
    'application/print-qr-config-name': cfg.name,
    'application/print-qr-scan-action': cfg.scanAction,
    ...(cfg.viewMode ? { 'application/print-qr-view-mode': cfg.viewMode } : {}),
    'application/print-field-code': field.code ?? field.id,
    'application/print-field-label': field.label,
    'application/print-field-schema-type': field.type,
    'application/print-qr-canvas-label': formatQrCanvasLabel(
      subformLabel ? [subformLabel, field.label] : [field.label],
    ),
    ...(subformId ? { 'application/print-subform-field-id': subformId } : {}),
    ...(subformId && subformLabel ? { 'application/print-subform-label': subformLabel } : {}),
  });
}

/** 系统/表单级二维码（入口 / 表单编辑 / 列表 / 单条…） */
function onSystemQrDragStart(e: DragEvent, cfg: QrConfigListItem): void {
  if (!e.dataTransfer) return;
  const kind = systemQrKindLabel(cfg);
  e.dataTransfer.setData('application/print-field-type', 'qrcode');
  // 侧栏本区全是入口码：统一 entry，避免误写成 config 后被当成字段码占位
  e.dataTransfer.setData('application/print-qr-mode', 'entry');
  e.dataTransfer.setData('application/print-qr-config-id', cfg.id);
  e.dataTransfer.setData('application/print-qr-config-name', cfg.name);
  e.dataTransfer.setData('application/print-qr-scan-action', cfg.scanAction);
  if (cfg.viewMode) e.dataTransfer.setData('application/print-qr-view-mode', cfg.viewMode);
  e.dataTransfer.setData('application/print-field-label', kind);
  e.dataTransfer.setData('application/print-qr-canvas-label', formatQrCanvasLabel([kind]));
  e.dataTransfer.effectAllowed = 'copy';
  setPlainTextDragFallback(e.dataTransfer, {
    'application/print-field-type': 'qrcode',
    'application/print-qr-mode': 'entry',
    'application/print-qr-config-id': cfg.id,
    'application/print-qr-config-name': cfg.name,
    'application/print-qr-scan-action': cfg.scanAction,
    ...(cfg.viewMode ? { 'application/print-qr-view-mode': cfg.viewMode } : {}),
    'application/print-field-label': kind,
    'application/print-qr-canvas-label': formatQrCanvasLabel([kind]),
  });
}

function fieldDisplayName(field: PersistedFieldSchema, subformLabel?: string): string {
  if (subformLabel) return `${subformLabel}.${field.label}`;
  return field.label;
}

const TYPE_ICON_CLASS: Record<string, string> = {
  input_text: 'fi fi--text',
  textarea: 'fi fi--textarea',
  number: 'fi fi--number',
  date_time: 'fi fi--date',
  date_range: 'fi fi--date',
  radio: 'fi fi--select',
  checkbox: 'fi fi--select',
  select: 'fi fi--select',
  multi_select: 'fi fi--select',
  member_picker: 'fi fi--user',
  member_multi: 'fi fi--user',
  department_picker: 'fi fi--dept',
  department_multi: 'fi fi--dept',
  attachment: 'fi fi--file',
  image_upload: 'fi fi--image',
  select_data: 'fi fi--select',
  serial_number: 'fi fi--serial',
  rich_text: 'fi fi--textarea',
  signature_pad: 'fi fi--sign',
};

function fieldTypeIconClass(type: string): string {
  return TYPE_ICON_CLASS[type] ?? 'fi fi--default';
}
</script>

<template>
  <div class="field-sidebar">
    <ElTabs stretch>
      <ElTabPane label="表单字段">
        <div class="field-sidebar__scroll">
          <div class="field-search">
            <ElInput
              v-model="searchQuery"
              placeholder="搜索字段"
              :prefix-icon="Search"
              clearable
              size="small"
            />
          </div>

          <template v-if="!fields.length">
            <div class="field-sidebar__empty">当前表单暂无字段，请先在表单设计器中添加字段</div>
          </template>
          <template v-else-if="!mainFields.length && !subformList.length && !tabGroups.length">
            <div class="field-sidebar__empty">无匹配的字段</div>
          </template>
          <template v-else>
            <div v-if="mainFields.length || tabGroups.length" class="field-group">
              <div class="field-group__title field-group__title--major">主表字段</div>
              <div class="field-group__items">
                <div v-for="field in mainFields" :key="field.id" class="field-item">
                  <div
                    class="field-item__main"
                    draggable="true"
                    :title="`${field.label}`"
                    @dragstart="onFieldDragStart($event, field)"
                  >
                    <span class="field-item__icon" :class="fieldTypeIconClass(field.type)"></span>
                    <span class="field-item__label">{{ field.label }}</span>
                    <span class="field-item__type">
                      {{ FIELD_TYPE_LABEL_MAP[field.type] ?? field.type }}
                    </span>
                  </div>
                  <div
                    v-if="fieldQrConfig(field)"
                    class="field-item__qr"
                    draggable="true"
                    :title="`拖到模板 · {${field.label}.二维码}`"
                    @dragstart.stop="onFieldQrDragStart($event, field, fieldQrConfig(field)!)"
                  >
                    <span class="field-item__qr-icon" aria-hidden="true"></span>
                  </div>
                </div>

                <div v-for="tab in tabGroups" :key="tab.label" class="field-tab-block">
                  <div class="field-group__title field-group__title--tab">
                    页签 · {{ tab.label }}
                  </div>
                  <div class="field-group__items">
                    <div v-for="field in tab.items" :key="field.id" class="field-item">
                      <div
                        class="field-item__main"
                        draggable="true"
                        :title="`${field.label}`"
                        @dragstart="onFieldDragStart($event, field)"
                      >
                        <span
                          class="field-item__icon"
                          :class="fieldTypeIconClass(field.type)"
                        ></span>
                        <span class="field-item__label">{{ field.label }}</span>
                        <span class="field-item__type">
                          {{ FIELD_TYPE_LABEL_MAP[field.type] ?? field.type }}
                        </span>
                      </div>
                      <div
                        v-if="fieldQrConfig(field)"
                        class="field-item__qr"
                        draggable="true"
                        :title="`拖到模板 · {${field.label}.二维码}`"
                        @dragstart.stop="onFieldQrDragStart($event, field, fieldQrConfig(field)!)"
                      >
                        <span class="field-item__qr-icon" aria-hidden="true"></span>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <div v-if="subformList.length" class="field-group field-group--subform">
              <!-- 与「主表字段」同级；仅多个子表时才折叠整组 -->
              <div
                class="field-group__title field-group__title--major"
                :class="{ clickable: subformCount > 1 }"
                @click="subformCount > 1 ? toggleSubforms() : undefined"
              >
                <ElIcon v-if="subformCount > 1" class="field-group__arrow">
                  <ArrowDown v-if="!subformsCollapsed" />
                  <ArrowRight v-else />
                </ElIcon>
                <span>子表单</span>
                <span class="field-group__count">({{ subformCount }})</span>
              </div>
              <div v-show="subformCount <= 1 || !subformsCollapsed" class="subform-wrapper">
                <div v-for="sf in subformList" :key="sf.id" class="subform-block">
                  <button
                    type="button"
                    class="subform-block__title"
                    :title="isSubformCollapsed(sf.id) ? '展开子表字段' : '收起子表字段'"
                    @click="toggleSubform(sf.id)"
                  >
                    <ElIcon class="subform-block__arrow">
                      <ArrowDown v-if="!isSubformCollapsed(sf.id)" />
                      <ArrowRight v-else />
                    </ElIcon>
                    <span class="subform-block__label">子表 · {{ sf.label }}</span>
                    <span class="subform-block__count">{{ sf.items.length }}</span>
                  </button>
                  <div v-show="!isSubformCollapsed(sf.id)" class="subform-block__items">
                    <div class="field-item">
                      <div
                        class="field-item__main field-item__main--table"
                        draggable="true"
                        :title="`放入「${sf.label}」整张明细表`"
                        @dragstart="onSubformTableDragStart($event, sf)"
                      >
                        <span class="field-item__icon fi fi--table"></span>
                        <span class="field-item__label">整表明细</span>
                        <span class="field-item__type">子表</span>
                      </div>
                    </div>
                    <div v-for="field in sf.items" :key="field.id" class="field-item">
                      <div
                        class="field-item__main"
                        draggable="true"
                        :title="fieldDisplayName(field, sf.label)"
                        @dragstart="onFieldDragStart($event, field, sf.label)"
                      >
                        <span
                          class="field-item__icon"
                          :class="fieldTypeIconClass(field.type)"
                        ></span>
                        <span class="field-item__label">{{ field.label }}</span>
                        <span class="field-item__type">
                          {{ FIELD_TYPE_LABEL_MAP[field.type] ?? field.type }}
                        </span>
                      </div>
                      <div
                        v-if="fieldQrConfig(field)"
                        class="field-item__qr"
                        draggable="true"
                        :title="`拖到模板 · {${sf.label}.${field.label}.二维码}`"
                        @dragstart.stop="
                          onFieldQrDragStart($event, field, fieldQrConfig(field)!, sf.label)
                        "
                      >
                        <span class="field-item__qr-icon" aria-hidden="true"></span>
                      </div>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </template>
        </div>
      </ElTabPane>

      <ElTabPane label="系统字段">
        <div class="field-sidebar__scroll">
          <div v-for="group in systemFieldGroups" :key="group.label" class="field-group">
            <div class="field-group__title field-group__title--major">{{ group.label }}</div>
            <div class="field-group__items">
              <div v-for="sf in group.items" :key="sf.key" class="field-item">
                <div
                  class="field-item__main"
                  draggable="true"
                  :title="sf.label"
                  @dragstart="onSystemFieldDragStart($event, sf.key, sf.label)"
                >
                  <span class="field-item__icon fi fi--system"></span>
                  <span class="field-item__label">{{ sf.label }}</span>
                </div>
              </div>
            </div>
          </div>

          <div class="field-group">
            <div class="field-group__title field-group__title--major">二维码</div>
            <div v-if="qrConfigsLoading" class="field-sidebar__empty">正在加载…</div>
            <div v-else-if="qrConfigsError" class="field-sidebar__empty">
              二维码连不上
              <button type="button" class="field-sidebar__retry" @click="emit('retryQrConfigs')">
                重试
              </button>
            </div>
            <div v-else-if="!systemQrConfigs.length" class="field-sidebar__empty">
              暂无入口码，请先到「二维码设置」配置
            </div>
            <div v-else class="field-group__items field-group__items--qr">
              <div
                v-for="cfg in systemQrConfigs"
                :key="cfg.id"
                class="field-item field-item--qr"
                :class="{ 'field-item--qr-solo': systemQrConfigs.length === 1 }"
              >
                <div
                  class="field-item__main"
                  draggable="true"
                  :title="`${systemQrKindLabel(cfg)} · ${systemQrDesc(cfg)} · 拖到模板`"
                  @dragstart="onSystemQrDragStart($event, cfg)"
                >
                  <span class="field-item__icon field-item__icon--spacer" aria-hidden="true"></span>
                  <span class="field-item__qr-text">
                    <span class="field-item__label">{{ systemQrKindLabel(cfg) }}</span>
                    <span class="field-item__qr-desc">{{ systemQrDesc(cfg) }}</span>
                  </span>
                  <span class="field-item__qr-icon" aria-hidden="true"></span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </ElTabPane>
    </ElTabs>
  </div>
</template>

<style scoped lang="scss">
.field-sidebar {
  display: flex;
  flex-direction: column;
  height: 100%;
  overflow: hidden;
  background: #f8f9fa;
}

.field-sidebar :deep(.el-tabs) {
  display: flex;
  flex-direction: column;
  flex: 1;
  min-height: 0;
}

.field-sidebar :deep(.el-tabs__header) {
  background: #f8f9fa;
  margin: 0;
  padding: 0 12px;
}

.field-sidebar :deep(.el-tabs__nav-wrap::after) {
  background-color: #e8eaed;
}

.field-sidebar :deep(.el-tabs__item) {
  font-size: 13px;
  height: 40px;
  line-height: 40px;
}

.field-sidebar :deep(.el-tabs__content) {
  flex: 1;
  min-height: 0;
  overflow: hidden;
}

.field-sidebar :deep(.el-tab-pane) {
  height: 100%;
}

.field-sidebar__scroll {
  height: 100%;
  overflow-y: auto;
  padding: 12px;
}

.field-sidebar__empty {
  padding: 16px 12px;
  font-size: 12px;
  color: #94a3b8;
  text-align: center;
  line-height: 1.5;
}

.field-sidebar__retry {
  display: inline-block;
  margin-left: 6px;
  padding: 0;
  border: 0;
  background: transparent;
  color: #3b82f6;
  cursor: pointer;
  font-size: 12px;

  &:hover {
    text-decoration: underline;
  }
}

.field-search {
  margin-bottom: 12px;
}

.field-group {
  margin-bottom: 16px;

  /** 子表区与主表拉开：顶部分隔 + 轻微底色，避免和主表字段混读 */
  &--subform {
    margin-top: 4px;
    padding: 12px 8px 8px;
    border-radius: 8px;
    background: #f1f5f9;
  }
}

.field-group__title {
  padding: 0 0 8px 2px;
  display: flex;
  align-items: center;
  gap: 4px;

  &--major {
    font-size: 13px;
    font-weight: 700;
    color: #475569;
    letter-spacing: 0.02em;
  }

  /** 主表内的页签分组：仍属主表，仅便于查找 */
  &--tab {
    margin-top: 10px;
    margin-bottom: 2px;
    padding: 4px 0 4px 8px;
    font-size: 12px;
    font-weight: 600;
    color: #64748b;
    border-left: 2px solid #94a3b8;
    letter-spacing: 0.02em;
  }

  &.clickable {
    cursor: pointer;
    user-select: none;
    &:hover {
      color: #334155;
    }
  }
}

.field-group__arrow {
  font-size: 11px;
  width: 14px;
}

.field-group__count {
  font-weight: 400;
  color: #94a3b8;
}

.field-group__items {
  display: flex;
  flex-direction: column;
  gap: 4px;

  &--qr {
    gap: 6px;
  }
}

.field-tab-block {
  display: flex;
  flex-direction: column;
  gap: 4px;

  &:first-child .field-group__title--tab {
    margin-top: 0;
  }
}

.field-item {
  display: flex;
  align-items: flex-start;
  gap: 4px;
  border-radius: 6px;
  background: #fff;
  border: 1px solid #e8eaed;

  &--disabled {
    opacity: 0.55;
    .field-item__main {
      cursor: not-allowed;
    }
  }

  /** 入口码：只配一项时略增高，避免空荡；两项时同样卡片样式 */
  &--qr {
    .field-item__main {
      align-items: flex-start;
      padding-top: 9px;
      padding-bottom: 9px;
    }
  }

  &--qr-solo {
    min-height: 52px;
  }
}

.field-item__main {
  flex: 1;
  min-width: 0;
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 8px 10px;
  cursor: grab;
  border-radius: 6px;

  &:active {
    cursor: grabbing;
  }

  &--table {
    background: #f8fafc;
  }
}

.field-item__icon {
  flex-shrink: 0;
  width: 18px;
  height: 18px;
  opacity: 0.7;

  &--spacer {
    opacity: 0;
    pointer-events: none;
  }
}

.field-item__label {
  flex: 1;
  min-width: 0;
  font-size: 13px;
  color: #334155;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.field-item__qr-text {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 2px;

  .field-item__label {
    flex: none;
  }
}

.field-item__qr-desc {
  font-size: 11px;
  line-height: 1.35;
  color: #94a3b8;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.field-item__main > .field-item__qr-icon {
  margin-left: 4px;
}

.field-item__type {
  flex-shrink: 0;
  font-size: 11px;
  color: #94a3b8;
}

.field-item__qr {
  display: flex;
  align-items: center;
  justify-content: center;
  align-self: stretch;
  flex-shrink: 0;
  min-width: 32px;
  margin: 0;
  padding: 0 8px;
  border-left: 1px solid #e8eaed;
  border-radius: 0 6px 6px 0;
  color: #64748b;
  cursor: grab;
  user-select: none;

  &:hover {
    background: #f1f5f9;
    color: #334155;
  }

  &:active {
    cursor: grabbing;
  }
}

/** 简易二维码示意图标（侧栏拖拽入口，非真实码图） */
.field-item__qr-icon {
  display: inline-block;
  width: 14px;
  height: 14px;
  flex-shrink: 0;
  background:
    linear-gradient(#64748b, #64748b) 0 0 / 5px 5px no-repeat,
    linear-gradient(#64748b, #64748b) 9px 0 / 5px 5px no-repeat,
    linear-gradient(#64748b, #64748b) 0 9px / 5px 5px no-repeat,
    linear-gradient(#64748b, #64748b) 7px 7px / 2px 2px no-repeat,
    linear-gradient(#64748b, #64748b) 10px 7px / 2px 2px no-repeat,
    linear-gradient(#64748b, #64748b) 7px 10px / 2px 2px no-repeat,
    linear-gradient(#64748b, #64748b) 12px 12px / 2px 2px no-repeat;
  opacity: 0.85;
}

.subform-wrapper {
  display: flex;
  flex-direction: column;
  gap: 12px;
}

.subform-block {
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.subform-block__title {
  display: flex;
  align-items: center;
  gap: 6px;
  width: 100%;
  margin: 0;
  padding: 4px 0 4px 8px;
  border: 0;
  border-left: 2px solid #64748b;
  background: transparent;
  cursor: pointer;
  text-align: left;
  user-select: none;

  &:hover .subform-block__label {
    color: #1e293b;
  }
}

.subform-block__arrow {
  flex-shrink: 0;
  font-size: 11px;
  color: #64748b;
}

.subform-block__label {
  flex: 1;
  min-width: 0;
  font-size: 12px;
  font-weight: 600;
  color: #475569;
  letter-spacing: 0.02em;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.subform-block__count {
  flex-shrink: 0;
  font-size: 11px;
  font-weight: 400;
  color: #94a3b8;
}

.subform-block__items {
  display: flex;
  flex-direction: column;
  gap: 4px;
  padding-left: 10px;
}
</style>
