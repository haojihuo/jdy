<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import {
  type AiPatternInput,
  type AiPatternItem,
  type AiPatternListing,
  type PatternKind,
  contentErrorMessage,
  createPattern,
  deletePattern,
  fetchPatterns,
  resetPatternBuiltin,
  updatePattern,
  validatePattern,
} from '@/service/api/ai-content';

/**
 * 平台管理 → 系统设置 → AI 模式库（平台后台第二波 X4；A4 §2.5）。
 * 审批流 / 打印模板骨架：AI 生成时从这里挑一个再按业务填参数。保存前用与 seeder 同一份校验（PatternValidator）。
 * 内置骨架可在库里覆盖、可「恢复内置」，不能删；自建的可删。改动下一次生成起作用。
 */
defineOptions({ name: 'PlatformSysAiPatterns' });

const KINDS: { key: PatternKind; label: string }[] = [
  { key: 'approval_flow', label: '审批流骨架' },
  { key: 'print_template', label: '打印模板骨架' },
];

const kind = ref<PatternKind>('approval_flow');
const listing = ref<AiPatternListing | null>(null);
const loading = ref(false);
const error = ref('');

const rows = computed(() => listing.value?.kinds[kind.value] ?? []);
const vocabText = computed(() => {
  const v = listing.value?.vocab;
  if (!v) return '';
  if (kind.value === 'approval_flow') {
    const a = v.approval_flow;
    return `节点类型 ${a.step_types.join(' / ')}；审批人 ${a.approvers.join(' / ')}；会签方式 ${a.strategies.join(' / ')}；撤回 ${a.revoke_rules.join(' / ')}；条件 ${a.operators.join(' / ')}`;
  }
  return `区块类型 ${v.print_template.block_types.join(' / ')}`;
});

async function load() {
  loading.value = true;
  error.value = '';
  try {
    listing.value = await fetchPatterns();
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}
onMounted(load);

async function askReason(title: string, text: string): Promise<string | null> {
  try {
    const r = await ElMessageBox.prompt(text, title, {
      confirmButtonText: '确定',
      cancelButtonText: '取消',
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
    });
    return r.value.trim();
  } catch {
    return null;
  }
}

// ---------- 编辑 ----------
const dialogOpen = ref(false);
const editing = ref<AiPatternItem | null>(null);
const form = ref({ code: '', name: '', category: '', description: '', skeleton: '', params: '', keywords: '', sort: 100, active: true });
const formErrors = ref<string[]>([]);
const saving = ref(false);

function openCreate() {
  editing.value = null;
  form.value = { code: '', name: '', category: kind.value === 'approval_flow' ? 'approval' : 'print', description: '', skeleton: '{\n  \n}', params: '', keywords: '', sort: 100, active: true };
  formErrors.value = [];
  dialogOpen.value = true;
}

function openEdit(row: AiPatternItem) {
  editing.value = row;
  form.value = {
    code: row.code,
    name: row.name,
    category: row.category ?? '',
    description: row.description ?? '',
    skeleton: JSON.stringify(row.skeleton_json, null, 2),
    params: row.param_schema ? JSON.stringify(row.param_schema, null, 2) : '',
    keywords: row.keywords.join(', '),
    sort: row.sort_order ?? 100,
    active: row.is_active,
  };
  formErrors.value = [];
  dialogOpen.value = true;
}

function body(): AiPatternInput {
  const f = form.value;
  return {
    kind: kind.value,
    code: f.code.trim(),
    name: f.name.trim(),
    category: f.category.trim() || null,
    description: f.description.trim() || null,
    skeleton_json: f.skeleton,
    param_schema: f.params.trim() ? f.params : null,
    keywords: f.keywords,
    sort_order: f.sort,
    is_active: f.active,
  };
}

async function check(): Promise<boolean> {
  try {
    const r = await validatePattern(body());
    formErrors.value = r.errors;
    if (r.ok) ElMessage.success('校验通过');
    return r.ok;
  } catch (e) {
    formErrors.value = [contentErrorMessage(e, '校验失败')];
    return false;
  }
}

async function save() {
  if (!(await check())) return;
  const reason = await askReason(editing.value ? '保存修改' : '新建骨架', '请写明原因（记入审计日志）：');
  if (!reason) return;
  saving.value = true;
  try {
    if (editing.value?.id) await updatePattern(editing.value.id, body(), reason);
    else await createPattern(body(), reason);
    ElMessage.success('已保存，下一次生成起作用');
    dialogOpen.value = false;
    await load();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function remove(row: AiPatternItem) {
  if (!row.id) return;
  const reason = await askReason(`删除「${row.name}」`, '删除后 AI 生成不会再选到它。请写明原因：');
  if (!reason) return;
  try {
    await deletePattern(row.id, reason);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '删除失败'));
  }
}

async function reset(row: AiPatternItem) {
  if (!row.id) return;
  const reason = await askReason(`「${row.name}」恢复内置`, '库里的修改会被内置版本覆盖。请写明原因：');
  if (!reason) return;
  try {
    await resetPatternBuiltin(row.id, reason);
    ElMessage.success('已恢复内置');
    await load();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '恢复失败'));
  }
}
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">AI 模式库</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        AI 生成审批流、打印模板时先从这里挑骨架再填参数。保存前按与初始化数据同一套规则校验；改动下一次生成起作用。
      </div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElCard v-loading="loading" shadow="never">
      <ElTabs v-model="kind">
        <ElTabPane v-for="k in KINDS" :key="k.key" :name="k.key" :label="k.label" />
      </ElTabs>
      <div class="flex items-center gap-2 mb-2">
        <ElButton type="primary" size="small" @click="openCreate">新建骨架</ElButton>
        <span class="text-12px text-[var(--el-text-color-secondary)]">{{ vocabText }}</span>
      </div>
      <ElTable :data="rows" size="small" empty-text="没有骨架">
        <ElTableColumn label="编码" prop="code" width="170" />
        <ElTableColumn label="名称" prop="name" min-width="140" />
        <ElTableColumn label="说明" prop="description" min-width="220" show-overflow-tooltip />
        <ElTableColumn label="关键词" min-width="160" show-overflow-tooltip>
          <template #default="{ row }">{{ row.keywords.join('、') }}</template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="150">
          <template #default="{ row }">
            <ElTag v-if="row.builtin" size="small">内置</ElTag>
            <ElTag v-else size="small" type="success">自建</ElTag>
            <ElTag v-if="row.builtin && !row.in_db" size="small" type="info" class="ml-1">未入库</ElTag>
            <ElTag v-if="row.differs_from_builtin" size="small" type="warning" class="ml-1">已改</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="启用" width="70">
          <template #default="{ row }">{{ row.is_active ? '是' : '否' }}</template>
        </ElTableColumn>
        <ElTableColumn label="" width="200" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" size="small" @click="openEdit(row)">编辑</ElButton>
            <ElButton v-if="row.builtin && row.in_db && row.differs_from_builtin" link type="warning" size="small" @click="reset(row)">恢复内置</ElButton>
            <ElButton v-if="!row.builtin && row.in_db" link type="danger" size="small" @click="remove(row)">删除</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div v-if="rows.some(r => !r.in_db)" class="mt-2 text-12px text-[var(--el-text-color-secondary)]">
        「未入库」的内置骨架由代码直接提供；打开后「保存为库版本」即在库里建一份覆盖（之后可「恢复内置」）。
      </div>
    </ElCard>

    <ElDialog v-model="dialogOpen" :title="editing ? `编辑：${editing.name}` : '新建骨架'" width="760px" :close-on-click-modal="false">
      <ElForm label-width="90px">
        <ElFormItem label="编码">
          <ElInput v-model="form.code" :disabled="!!editing" placeholder="小写字母、数字、下划线，例如 three_level" />
        </ElFormItem>
        <ElFormItem label="名称"><ElInput v-model="form.name" maxlength="64" /></ElFormItem>
        <ElFormItem label="分类"><ElInput v-model="form.category" maxlength="32" /></ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="form.description" type="textarea" :rows="2" maxlength="500" /></ElFormItem>
        <ElFormItem label="关键词"><ElInput v-model="form.keywords" placeholder="逗号分隔，AI 按这些词挑骨架" /></ElFormItem>
        <ElFormItem label="骨架 JSON">
          <ElInput v-model="form.skeleton" type="textarea" :rows="14" class="font-mono" />
        </ElFormItem>
        <ElFormItem label="参数说明">
          <ElInput v-model="form.params" type="textarea" :rows="3" placeholder="可选，JSON 对象" class="font-mono" />
        </ElFormItem>
        <ElFormItem label="排序"><ElInputNumber v-model="form.sort" :min="0" :max="9999" /></ElFormItem>
        <ElFormItem label="启用"><ElSwitch v-model="form.active" /></ElFormItem>
      </ElForm>
      <ElAlert v-if="formErrors.length" type="error" :closable="false" title="校验没通过">
        <div v-for="(e, i) in formErrors" :key="i" class="text-12px">{{ e }}</div>
      </ElAlert>
      <template #footer>
        <ElButton @click="dialogOpen = false">取消</ElButton>
        <ElButton @click="check">校验</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">{{ editing && !editing.in_db ? '保存为库版本' : '保存' }}</ElButton>
      </template>
    </ElDialog>
  </div>
</template>
