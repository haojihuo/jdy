<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElButton, ElCheckbox, ElCheckboxGroup, ElEmpty, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type SystemAppDto, fetchSystemAppList } from '@/service/api/system-app';
import { type TreeNode, fetchSystemColumnTree } from '@/service/api/system-column';
import { DATA_OPS, OP_LABEL } from '@/components/delegation/delegation-dict';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';

/**
 * 委托范围编辑（发起向导第 2 步）：选系统 → 每个系统选方式（修改 / 数据维护）→ 数据维护逐栏目勾「查看 / 新增 / 修改 / 删除」，
 * 并为栏目指定要打码的敏感字段（字段编码，可输入；默认手机号、身份证、银行卡类字段由后端识别后自动勾上）。
 * 导出永远不在可选项里（P5 §3.6）。系统和栏目用企业自己的现有接口取（当前登录人是企业超管 / 被授权的管理员）。
 */
defineOptions({ name: 'DelegationScopeEditor' });

const props = defineProps<{
  modelValue: Api.PartnerDelegation.Scope;
  /** 允许的系统方式：data = 数据维护（T3）；modify = 修改已有（T2） */
  modes: Api.PartnerDelegation.SystemMode[];
}>();
const emit = defineEmits<{ 'update:modelValue': [v: Api.PartnerDelegation.Scope] }>();

const systems = ref<SystemAppDto[]>([]);
const loadingSystems = ref(false);
const loadError = ref('');
const columnCache = ref<Record<number, { id: number; name: string }[]>>({});
const loadingCols = ref<Record<number, boolean>>({});

const scope = computed(() => props.modelValue);

function update(mut: (s: Api.PartnerDelegation.Scope) => void) {
  const next: Api.PartnerDelegation.Scope = JSON.parse(JSON.stringify(props.modelValue));
  mut(next);
  emit('update:modelValue', next);
}

function flattenForms(nodes: TreeNode[], out: { id: number; name: string }[] = [], prefix = ''): { id: number; name: string }[] {
  for (const n of nodes) {
    const label = prefix ? `${prefix} / ${n.name}` : n.name;
    if (n.kind === 'form' && n.column_id) out.push({ id: n.column_id, name: label });
    if (n.children?.length) flattenForms(n.children, out, label);
  }
  return out;
}

async function ensureColumns(systemId: number) {
  if (columnCache.value[systemId] || loadingCols.value[systemId]) return;
  loadingCols.value = { ...loadingCols.value, [systemId]: true };
  try {
    const tree = await fetchSystemColumnTree(systemId);
    columnCache.value = { ...columnCache.value, [systemId]: flattenForms(tree) };
  } catch (e) {
    columnCache.value = { ...columnCache.value, [systemId]: [] };
    loadError.value = jdy2ErrorMessage(e, '栏目加载失败');
  } finally {
    loadingCols.value = { ...loadingCols.value, [systemId]: false };
  }
}

const selectedIds = computed({
  get: () => scope.value.systems.map((s) => s.system_id),
  set: (ids: number[]) => {
    update((s) => {
      const keep = s.systems.filter((x) => ids.includes(x.system_id));
      for (const id of ids) {
        if (!keep.some((x) => x.system_id === id)) {
          const sys = systems.value.find((x) => x.id === id);
          keep.push({ system_id: id, system_name: sys?.name, mode: props.modes[0] ?? 'data', columns: [] });
        }
      }
      s.systems = keep;
      s.sensitive_fields = s.sensitive_fields.filter((f) => ids.includes(f.system_id));
    });
    ids.forEach((id) => ensureColumns(id));
  },
});

function setMode(systemId: number, mode: Api.PartnerDelegation.SystemMode) {
  update((s) => {
    const x = s.systems.find((y) => y.system_id === systemId);
    if (x) {
      x.mode = mode;
      if (mode !== 'data') x.columns = [];
    }
  });
}

function columnOps(systemId: number, columnId: number): Api.PartnerDelegation.DataOp[] {
  return scope.value.systems.find((s) => s.system_id === systemId)?.columns.find((c) => c.column_id === columnId)?.ops ?? [];
}

function setColumnOps(systemId: number, column: { id: number; name: string }, ops: Api.PartnerDelegation.DataOp[]) {
  update((s) => {
    const x = s.systems.find((y) => y.system_id === systemId);
    if (!x) return;
    // 有增删改就必须能查看（否则改不了也看不到改了什么）
    const fixed = ops.length && !ops.includes('view') ? (['view', ...ops] as Api.PartnerDelegation.DataOp[]) : ops;
    const existing = x.columns.find((c) => c.column_id === column.id);
    if (!fixed.length) {
      x.columns = x.columns.filter((c) => c.column_id !== column.id);
      s.sensitive_fields = s.sensitive_fields.filter((f) => !(f.system_id === systemId && f.column_id === column.id));
    } else if (existing) existing.ops = fixed;
    else x.columns.push({ column_id: column.id, column_name: column.name, ops: fixed });
  });
}

function sensitiveCodes(systemId: number, columnId: number): string[] {
  return scope.value.sensitive_fields.filter((f) => f.system_id === systemId && f.column_id === columnId).map((f) => f.field_code);
}

function setSensitive(systemId: number, columnId: number, codes: string[]) {
  update((s) => {
    s.sensitive_fields = s.sensitive_fields.filter((f) => !(f.system_id === systemId && f.column_id === columnId));
    codes
      .map((c) => c.trim())
      .filter(Boolean)
      .forEach((code) => s.sensitive_fields.push({ system_id: systemId, column_id: columnId, field_code: code, mask_rule: 'default' }));
  });
}

function selectAllView(systemId: number) {
  (columnCache.value[systemId] ?? []).forEach((c) => {
    if (!columnOps(systemId, c.id).length) setColumnOps(systemId, c, ['view']);
  });
}

onMounted(async () => {
  loadingSystems.value = true;
  try {
    systems.value = await fetchSystemAppList();
  } catch (e) {
    loadError.value = jdy2ErrorMessage(e, '系统列表加载失败');
  } finally {
    loadingSystems.value = false;
  }
  scope.value.systems.forEach((s) => ensureColumns(s.system_id));
});
</script>

<template>
  <div class="scope-editor">
    <div class="mb-8px flex items-center gap-8px">
      <ElSelect
        v-model="selectedIds"
        multiple
        filterable
        collapse-tags
        collapse-tags-tooltip
        :loading="loadingSystems"
        placeholder="选择要委托的系统"
        class="w-420px"
      >
        <ElOption v-for="s in systems" :key="s.id" :label="s.name" :value="s.id" />
      </ElSelect>
      <span v-if="loadError" class="text-12px text-#f56c6c">{{ loadError }}</span>
    </div>
    <ElEmpty v-if="!scope.systems.length" description="还没有选择系统" :image-size="56" />
    <div v-for="s in scope.systems" :key="s.system_id" class="scope-editor__sys">
      <div class="scope-editor__head">
        <span class="font-medium">{{ s.system_name || `系统 #${s.system_id}` }}</span>
        <ElSelect
          v-if="modes.length > 1"
          :model-value="s.mode"
          size="small"
          class="w-140px"
          @update:model-value="(v: Api.PartnerDelegation.SystemMode) => setMode(s.system_id, v)"
        >
          <ElOption v-if="modes.includes('modify')" label="修改结构（沙箱）" value="modify" />
          <ElOption v-if="modes.includes('data')" label="数据维护（生产）" value="data" />
        </ElSelect>
        <ElTag v-else size="small" effect="plain">{{ s.mode === 'modify' ? '修改结构（沙箱）' : '数据维护（生产）' }}</ElTag>
        <ElButton v-if="s.mode === 'data'" link type="primary" size="small" @click="selectAllView(s.system_id)">全部栏目可查看</ElButton>
      </div>
      <div v-if="s.mode === 'modify'" class="text-12px text-#909399">
        整个系统克隆进沙箱修改；委托期间生产里这个系统会加「设计锁」（只能录数据、不能改结构），发布或终止后解锁。
      </div>
      <ElTable v-else v-loading="loadingCols[s.system_id]" :data="columnCache[s.system_id] || []" size="small" border max-height="320">
        <ElTableColumn label="栏目（表单）" prop="name" min-width="180" />
        <ElTableColumn label="允许的操作" min-width="260">
          <template #default="{ row }">
            <ElCheckboxGroup
              :model-value="columnOps(s.system_id, row.id)"
              @update:model-value="(v) => setColumnOps(s.system_id, row, v as Api.PartnerDelegation.DataOp[])"
            >
              <ElCheckbox v-for="op in DATA_OPS" :key="op" :value="op">{{ OP_LABEL[op] }}</ElCheckbox>
            </ElCheckboxGroup>
          </template>
        </ElTableColumn>
        <ElTableColumn label="敏感字段（打码）" min-width="220">
          <template #default="{ row }">
            <ElSelect
              :model-value="sensitiveCodes(s.system_id, row.id)"
              :disabled="!columnOps(s.system_id, row.id).length"
              multiple
              filterable
              allow-create
              default-first-option
              size="small"
              placeholder="输入字段编码，回车添加"
              @update:model-value="(v: string[]) => setSensitive(s.system_id, row.id, v)"
            />
          </template>
        </ElTableColumn>
      </ElTable>
    </div>
  </div>
</template>

<style scoped>
.scope-editor__sys {
  padding: 10px 12px;
  margin-bottom: 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}
.scope-editor__head {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 8px;
}
</style>
