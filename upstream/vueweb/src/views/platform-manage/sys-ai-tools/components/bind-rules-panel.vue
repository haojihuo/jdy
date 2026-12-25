<script setup lang="ts">
import { onMounted, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type AiToolBindPreview,
  type AiToolBindRuleInput,
  type AiToolBindRuleListing,
  type AiToolBindRuleRow,
  contentErrorDetails,
  contentErrorMessage,
  createToolBindRule,
  deleteToolBindRule,
  fetchToolBindRules,
  previewToolBindRule,
  updateToolBindRule,
} from '@/service/api/ai-content';
import { splitList } from '../../sys-ai-quota/components/quota-model';
import { askL2Reason } from './l2-confirm';
import { extName } from '@/utils/ext-name';

/**
 * 平台后台 Y4：AI 生成「字段」阶段的小工具自动绑定规则（ToolAutoBinder）。表单名包含任一关键词即命中，
 * 按优先级（小的先）取第一条，把对应模板复制成企业工具并挂到第一个指定类型的字段上。
 */
defineOptions({ name: 'AiToolBindRulesPanel' });

const listing = ref<AiToolBindRuleListing | null>(null);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    listing.value = await fetchToolBindRules();
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}
onMounted(load);
defineExpose({ reload: load });

// ---------- 命中预览 ----------
const formName = ref('');
const preview = ref<AiToolBindPreview | null>(null);
const previewing = ref(false);

async function runPreview() {
  if (!formName.value.trim()) return;
  previewing.value = true;
  try {
    preview.value = await previewToolBindRule(formName.value.trim());
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '预览失败'));
  } finally {
    previewing.value = false;
  }
}

// ---------- 新增 / 编辑 ----------
const dialogOpen = ref(false);
const editing = ref<AiToolBindRuleRow | null>(null);
const form = ref({ keywords: '', template_key: '', field_types: '', priority: 100, is_active: true, note: '' });
const formErrors = ref<string[]>([]);
const saving = ref(false);

function openCreate() {
  editing.value = null;
  form.value = { keywords: '', template_key: '', field_types: '', priority: 100, is_active: true, note: '' };
  formErrors.value = [];
  dialogOpen.value = true;
}

function openEdit(row: AiToolBindRuleRow) {
  editing.value = row;
  form.value = {
    keywords: row.keywords.join('，'),
    template_key: row.template_key,
    field_types: (row.field_types ?? []).join('，'),
    priority: row.priority,
    is_active: row.is_active,
    note: row.note ?? '',
  };
  formErrors.value = [];
  dialogOpen.value = true;
}

function body(): AiToolBindRuleInput {
  const f = form.value;
  const types = splitList(f.field_types);
  return {
    keywords: splitList(f.keywords),
    template_key: f.template_key,
    field_types: types.length ? types : null,
    priority: f.priority,
    is_active: f.is_active,
    note: f.note.trim() || null,
  };
}

async function save() {
  const b = body();
  if (!b.keywords.length || !b.template_key) {
    formErrors.value = ['关键词和模板必填'];
    return;
  }
  const reason = await askL2Reason(editing.value ? '修改自动绑定规则' : '新增自动绑定规则', '规则对所有企业之后的 AI 生成生效。');
  if (!reason) return;
  saving.value = true;
  try {
    if (editing.value) await updateToolBindRule(editing.value.id, b, reason);
    else await createToolBindRule(b, reason);
    ElMessage.success('已保存，下一次 AI 生成起作用');
    dialogOpen.value = false;
    await load();
  } catch (e) {
    const d = contentErrorDetails(e);
    formErrors.value = Array.isArray(d) ? d : [contentErrorMessage(e, '保存失败')];
  } finally {
    saving.value = false;
  }
}

async function toggle(row: AiToolBindRuleRow) {
  const reason = await askL2Reason(row.is_active ? '停用规则' : '启用规则', `「${row.keywords.join('、')} → ${row.template_name ?? row.template_key}」`);
  if (!reason) return;
  try {
    await updateToolBindRule(row.id, { is_active: !row.is_active }, reason);
    ElMessage.success('已更新');
    await load();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '更新失败'));
  }
}

async function remove(row: AiToolBindRuleRow) {
  const last = (listing.value?.items.length ?? 0) <= 1;
  const reason = await askL2Reason(
    '删除规则',
    last
      ? '这是最后一条规则：删掉后表里没有规则，会自动回到代码内置的默认规则。若想全部不绑定，请改为「停用」。'
      : `删除「${row.keywords.join('、')} → ${row.template_name ?? row.template_key}」。`,
  );
  if (!reason) return;
  try {
    await deleteToolBindRule(row.id, reason);
    ElMessage.success('已删除');
    await load();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '删除失败'));
  }
}
</script>

<template>
  <div v-loading="loading">
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert
      v-if="listing?.source === 'constant'"
      type="info"
      :closable="false"
      class="mb-3"
      title="库里还没有规则，当前使用代码内置的默认规则。新增规则时会先把这些默认规则复制入库，再加上新规则。"
    />

    <div class="mb-3 flex items-center gap-2">
      <ElInput v-model="formName" placeholder="输入表单名，预览会命中哪条规则，例如「车辆进场登记」" class="!w-360px" maxlength="100" @keyup.enter="runPreview" />
      <ElButton :loading="previewing" @click="runPreview">命中预览</ElButton>
      <div class="flex-1" />
      <ElButton type="primary" size="small" @click="openCreate">新增规则</ElButton>
    </div>
    <ElAlert v-if="preview" :type="preview.tool?.will_bind ? 'success' : preview.matched ? 'warning' : 'info'" :closable="false" class="mb-3">
      <template #title>
        <template v-if="!preview.matched">「{{ preview.form_name }}」没有命中任何规则，不会自动绑定{{ extName.item }}。</template>
        <template v-else>
          「{{ preview.form_name }}」命中关键词「{{ preview.matched.keyword }}」{{ preview.matched.rule_id ? `（规则 #${preview.matched.rule_id}）` : '（内置默认规则）' }}
          → {{ preview.tool?.name }}：{{ preview.tool?.will_bind ? `会绑定到${preview.tool?.host_field}` : preview.tool?.skip_reason }}
        </template>
      </template>
      <div v-if="preview.shadowed.length" class="text-12px">
        另外也命中但被前面规则挡住：{{ preview.shadowed.map(h => `「${h.keyword}」→ ${h.template_key}`).join('；') }}
      </div>
    </ElAlert>

    <ElTable v-if="listing?.source === 'db'" :data="listing.items" size="small" row-key="id" empty-text="没有规则">
      <ElTableColumn label="优先级" prop="priority" width="80" />
      <ElTableColumn label="关键词（表单名包含）" min-width="200">
        <template #default="{ row }">
          <ElTag v-for="k in row.keywords" :key="k" size="small" class="mr-1">{{ k }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="模板" min-width="160">
        <template #default="{ row }">
          {{ row.template_name ?? row.template_key }}
          <ElTag v-if="!row.template_available" size="small" type="danger" class="ml-1" :title="row.template_issue || ''">不可用</ElTag>
          <div v-if="row.template_issue" class="text-11px text-[var(--el-color-danger)]">{{ row.template_issue }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="挂到字段类型" min-width="150">
        <template #default="{ row }">{{ row.field_types ? row.field_types.join(' / ') : `默认：${listing?.default_field_types.join(' / ')}` }}</template>
      </ElTableColumn>
      <ElTableColumn label="启用" width="70">
        <template #default="{ row }">
          <ElTag size="small" :type="row.is_active ? 'success' : 'info'">{{ row.is_active ? '是' : '否' }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="备注" prop="note" min-width="120" show-overflow-tooltip />
      <ElTableColumn label="" width="170" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" size="small" @click="openEdit(row)">编辑</ElButton>
          <ElButton link type="warning" size="small" @click="toggle(row)">{{ row.is_active ? '停用' : '启用' }}</ElButton>
          <ElButton link type="danger" size="small" @click="remove(row)">删除</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElTable v-else-if="listing" :data="listing.constant_rules" size="small" empty-text="没有规则">
      <ElTableColumn label="顺序" type="index" width="70" />
      <ElTableColumn label="关键词（内置默认）" min-width="220">
        <template #default="{ row }">
          <ElTag v-for="k in row.keywords" :key="k" size="small" class="mr-1">{{ k }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="模板" prop="template" min-width="160" />
    </ElTable>

    <ElDialog v-model="dialogOpen" :title="editing ? `编辑规则 #${editing.id}` : '新增自动绑定规则'" width="620px" :close-on-click-modal="false">
      <ElForm label-width="110px">
        <ElFormItem label="关键词"><ElInput v-model="form.keywords" placeholder="逗号分隔，表单名包含任一即命中，最多 20 个" /></ElFormItem>
        <ElFormItem label="模板">
          <ElSelect v-model="form.template_key" filterable :placeholder="`选择${extName.item}模板`" class="!w-full">
            <ElOption v-for="t in listing?.templates ?? []" :key="t.key" :label="`${t.name}（${t.key}）`" :value="t.key" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="挂到字段类型">
          <ElInput v-model="form.field_types" :placeholder="`留空 = 默认图片字段（${listing?.default_field_types.join(' / ') ?? ''}）`" />
        </ElFormItem>
        <ElFormItem label="优先级"><ElInputNumber v-model="form.priority" :min="0" :max="10000" /> <span class="ml-2 text-12px">小的先匹配</span></ElFormItem>
        <ElFormItem label="启用"><ElSwitch v-model="form.is_active" /></ElFormItem>
        <ElFormItem label="备注"><ElInput v-model="form.note" maxlength="200" /></ElFormItem>
      </ElForm>
      <ElAlert v-if="formErrors.length" type="error" :closable="false" title="保存没通过">
        <div v-for="(e, i) in formErrors" :key="i" class="text-12px">{{ e }}</div>
      </ElAlert>
      <template #footer>
        <ElButton @click="dialogOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>
