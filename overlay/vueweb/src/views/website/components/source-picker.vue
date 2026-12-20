<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElInput, ElInputNumber, ElOption, ElRadioButton, ElRadioGroup, ElSelect, ElSwitch } from 'element-plus';
import type { SectionSource, SlotDef, SourceFilter, SourceOp } from '@/service/api/website';
import { type SystemAppDto, fetchAccessibleSystemApps } from '@/service/api/system-app';
import {
  type FormDesignerDataSourceItem,
  type FormDesignerDisplayFieldItem,
  getFormDesignerDataSources,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import { SOURCE_OPS } from './website-view';

/**
 * 企业官网 S3：区块的「数据来源」（H8；S1-接口 §2 source：{system_id, column_id, filter[], sort, limit, map}）。
 * 只读调用现有接口选系统、表单与字段（不改 forms-service）：
 *   GET /system-apps/accessible、GET /forms/designer/data-sources、GET /forms/designer/data-sources/display-fields
 * map：区块声明的槽位（x-slots / item_fields：标题、日期、封面…）各对应表单里的哪个字段（存字段 id）。
 * 筛选 ≤ 5 条；排序一个字段；条数 1–50。官网只取已提交记录、5 分钟增量重渲由 site-service 负责。
 */
defineOptions({ name: 'WebsiteSourcePicker' });

const model = defineModel<SectionSource | null>({ default: null });
const props = withDefaults(defineProps<{ slots: Record<string, SlotDef>; required?: boolean; defaultLimit?: number }>(), {
  required: false,
  defaultLimit: 6,
});
const emit = defineEmits<{ change: [] }>();

const router = useRouter();

const systems = ref<SystemAppDto[]>([]);
const forms = ref<FormDesignerDataSourceItem[]>([]);
const fields = ref<FormDesignerDisplayFieldItem[]>([]);
const loadError = ref('');

function blank(): SectionSource {
  return { system_id: 0, column_id: 0, filter: [], sort: null, limit: props.defaultLimit, map: {} };
}

const enabled = computed<boolean>({
  get: () => Boolean(model.value),
  set: (v) => {
    model.value = v ? blank() : null;
    emit('change');
  },
});

function patch(p: Partial<SectionSource>): void {
  model.value = { ...(model.value || blank()), ...p };
  emit('change');
}

const systemId = computed<number | undefined>({
  get: () => model.value?.system_id || undefined,
  set: (v) => patch({ system_id: v || 0, column_id: 0, filter: [], sort: null, map: {} }),
});
const columnId = computed<number | undefined>({
  get: () => model.value?.column_id || undefined,
  set: (v) => patch({ column_id: v || 0, filter: [], sort: null, map: {} }),
});
const limit = computed<number | undefined>({
  get: () => model.value?.limit ?? props.defaultLimit,
  set: (v) => patch({ limit: Math.min(50, Math.max(1, Math.round(v || 1))) }),
});
const sortField = computed<string>({
  get: () => model.value?.sort?.field || '',
  set: (v) => patch({ sort: v ? { field: v, order: model.value?.sort?.order || 'desc' } : null }),
});
const sortOrder = computed<'asc' | 'desc'>({
  get: () => model.value?.sort?.order || 'desc',
  set: (v) => {
    if (model.value?.sort?.field) patch({ sort: { field: model.value.sort.field, order: v } });
  },
});

function mapOf(slot: string): string {
  return model.value?.map?.[slot] || '';
}
function setMap(slot: string, fieldId: string): void {
  const map = { ...(model.value?.map || {}) };
  if (fieldId) map[slot] = fieldId;
  else delete map[slot];
  patch({ map });
}

const filters = computed<SourceFilter[]>(() => model.value?.filter || []);
function setFilter(i: number, p: Partial<SourceFilter>): void {
  const list = filters.value.map((f, j) => (j === i ? { ...f, ...p } : f));
  if (p.op === 'empty' || p.op === 'not_empty') list[i] = { field: list[i].field, op: list[i].op };
  patch({ filter: list });
}
function addFilter(): void {
  if (filters.value.length >= 5) return;
  patch({ filter: [...filters.value, { field: '', op: 'eq' as SourceOp, value: '' }] });
}
function removeFilter(i: number): void {
  patch({ filter: filters.value.filter((_, j) => j !== i) });
}

const usableFields = computed(() => fields.value.filter((f) => f.selectable && !f.is_subform_container && f.depth === 0));
const slotList = computed(() => Object.entries(props.slots || {}));
const missingSlots = computed(() => slotList.value.filter(([k, d]) => d.required && !mapOf(k)).map(([, d]) => d.title));
const currentSystem = computed(() => systems.value.find((s) => s.id === model.value?.system_id) || null);

async function loadSystems(): Promise<void> {
  try {
    systems.value = await fetchAccessibleSystemApps();
  } catch {
    loadError.value = '系统列表加载失败';
  }
}
async function loadForms(sid: number | undefined): Promise<void> {
  forms.value = [];
  if (!sid) return;
  try {
    const res = await getFormDesignerDataSources({ system_id: sid });
    forms.value = (res.items || []).filter((i) => i.has_definition);
  } catch {
    loadError.value = '表单列表加载失败（可能没有这个系统的搭建权限）';
  }
}
async function loadFields(sid: number | undefined, cid: number | undefined): Promise<void> {
  fields.value = [];
  if (!sid || !cid) return;
  try {
    const res = await getFormDesignerDisplayFields({ system_id: sid, column_id: cid });
    fields.value = res.items || [];
  } catch {
    loadError.value = '表单字段加载失败';
  }
}

onMounted(loadSystems);
watch(() => model.value?.system_id, (sid) => loadForms(sid || undefined), { immediate: true });
watch(
  () => [model.value?.system_id, model.value?.column_id] as const,
  ([sid, cid]) => loadFields(sid || undefined, cid || undefined),
  { immediate: true },
);

/** 槽位类型和字段类型大致对得上的排前面（只是排序提示，不强制） */
function fieldsFor(slotType: string): FormDesignerDisplayFieldItem[] {
  const hint: Record<string, RegExp> = {
    date: /date|time/i,
    image: /image|upload|picture|photo/i,
    file: /file|upload|attach/i,
    number: /number|money|amount|int/i,
    richtext: /rich|editor|textarea/i,
  };
  const re = hint[slotType];
  if (!re) return usableFields.value;
  return [...usableFields.value].sort((a, b) => Number(re.test(b.type)) - Number(re.test(a.type)));
}

function goForm(): void {
  if (!model.value?.system_id) return;
  router
    .push({ path: '/cube/system-manage', query: { systemId: String(model.value.system_id), tabTitle: currentSystem.value?.name || '' } })
    .catch(() => undefined);
}
</script>

<template>
  <div class="wsp">
    <div class="wsp-row">
      <span class="wsp-title">数据来自低代码表单</span>
      <ElSwitch v-if="!props.required" v-model="enabled" />
    </div>
    <p v-if="!model" class="wsp-tip">关闭时显示区块参数里手填的条目。</p>
    <template v-if="model">
      <ElAlert v-if="loadError" :title="loadError" type="warning" :closable="false" class="mb-8px" />
      <label class="wsp-label">系统</label>
      <ElSelect v-model="systemId" class="w-full" filterable placeholder="选择系统">
        <ElOption v-for="s in systems" :key="s.id" :value="s.id" :label="s.name" />
      </ElSelect>
      <label class="wsp-label">表单</label>
      <ElSelect v-model="columnId" class="w-full" filterable placeholder="选择表单" :disabled="!model.system_id">
        <ElOption v-for="f in forms" :key="f.column_id" :value="f.column_id" :label="f.definition_title || f.name" />
      </ElSelect>
      <template v-if="model.column_id">
        <template v-if="slotList.length">
          <label class="wsp-label">字段对应（区块里显示什么 ← 表单哪个字段）</label>
          <div v-for="[slot, def] in slotList" :key="slot" class="wsp-map">
            <span class="wsp-map__name">{{ def.title }}<em v-if="def.required">*</em></span>
            <ElSelect :model-value="mapOf(slot)" size="small" class="flex-1" clearable placeholder="不显示" @update:model-value="(v: string) => setMap(slot, v || '')">
              <ElOption v-for="f in fieldsFor(def.type)" :key="f.field_id" :value="f.field_id" :label="f.label" />
            </ElSelect>
          </div>
          <p v-if="missingSlots.length" class="wsp-warn">还没对应：{{ missingSlots.join('、') }}</p>
        </template>
        <label class="wsp-label">筛选</label>
        <div v-for="(f, i) in filters" :key="i" class="wsp-filter">
          <ElSelect :model-value="f.field" size="small" class="wsp-filter__field" placeholder="字段" @update:model-value="(v: string) => setFilter(i, { field: v })">
            <ElOption v-for="x in usableFields" :key="x.field_id" :value="x.field_id" :label="x.label" />
          </ElSelect>
          <ElSelect :model-value="f.op" size="small" class="wsp-filter__op" @update:model-value="(v: SourceOp) => setFilter(i, { op: v })">
            <ElOption v-for="o in SOURCE_OPS" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
          <ElInput
            v-if="f.op !== 'empty' && f.op !== 'not_empty'"
            :model-value="Array.isArray(f.value) ? f.value.join(',') : String(f.value ?? '')"
            size="small"
            class="flex-1"
            maxlength="100"
            :placeholder="f.op === 'in' ? '多个值用逗号隔开' : '值'"
            @update:model-value="(v: string) => setFilter(i, { value: f.op === 'in' ? v.split(/[,，]/).map((x) => x.trim()).filter(Boolean).slice(0, 20) : v })"
          />
          <button type="button" class="wsp-x" @click="removeFilter(i)">✕</button>
        </div>
        <ElButton size="small" text type="primary" :disabled="filters.length >= 5" @click="addFilter">+ 加一个条件</ElButton>
        <label class="wsp-label">排序</label>
        <div class="wsp-filter">
          <ElSelect v-model="sortField" size="small" class="flex-1" clearable placeholder="默认顺序">
            <ElOption v-for="f in usableFields" :key="f.field_id" :value="f.field_id" :label="f.label" />
          </ElSelect>
          <ElRadioGroup v-model="sortOrder" size="small" :disabled="!sortField">
            <ElRadioButton value="desc">倒序</ElRadioButton>
            <ElRadioButton value="asc">正序</ElRadioButton>
          </ElRadioGroup>
        </div>
        <label class="wsp-label">显示条数</label>
        <ElInputNumber v-model="limit" :min="1" :max="50" size="small" controls-position="right" />
        <ElButton class="mt-10px w-full" size="small" @click="goForm">去表单里管理内容 ↗</ElButton>
      </template>
      <p class="wsp-tip">只显示已提交的记录。表单里增删改后，官网约 5 分钟内自动更新对应页面，不用重新发布。</p>
    </template>
  </div>
</template>

<style scoped lang="scss">
.wsp {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 10px;
  background: var(--el-fill-color-lighter);
}
.wsp-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.wsp-title {
  font-size: 13px;
  font-weight: 600;
}
.wsp-label {
  display: block;
  font-size: 12px;
  color: var(--el-text-color-regular);
  margin: 10px 0 4px;
}
.wsp-map {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-bottom: 4px;
}
.wsp-map__name {
  width: 72px;
  flex-shrink: 0;
  font-size: 12px;
  em {
    color: var(--el-color-danger);
    font-style: normal;
  }
}
.wsp-filter {
  display: flex;
  align-items: center;
  gap: 4px;
  margin-bottom: 4px;
}
.wsp-filter__field {
  width: 96px;
  flex-shrink: 0;
}
.wsp-filter__op {
  width: 72px;
  flex-shrink: 0;
}
.wsp-x {
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  cursor: pointer;
}
.wsp-warn {
  font-size: 12px;
  color: var(--el-color-warning);
}
.wsp-tip {
  margin-top: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 1.6;
}
</style>
