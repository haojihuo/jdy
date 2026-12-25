<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElInputNumber, ElMessage, ElOption, ElSelect, ElTable, ElTableColumn } from 'element-plus';
import {
  type AiToolTemplateDetail,
  type AiToolTemplateInput,
  contentErrorDetails,
  contentErrorMessage,
  createToolTemplate,
  reviseToolTemplate,
  validateToolTemplate,
} from '@/service/api/ai-content';
import { TEMPLATE_ACTION_LABELS, parseDefinition, splitList } from '../../sys-ai-quota/components/quota-model';
import { askL2Reason } from './l2-confirm';
import { extName } from '@/utils/ext-name';
import NoSecret from '@/views/ai-tools/shared/no-secret.vue';

/** 平台后台 Y4：小工具模板 新增 / 改版 弹窗（定义 JSON 与企业端工具定义同一套校验 ToolDefinition） */
defineOptions({ name: 'AiToolTemplateEditorDialog' });

const props = defineProps<{
  /** null = 新增 */
  template: AiToolTemplateDetail | null;
  categories: string[];
}>();
const open = defineModel<boolean>({ required: true });
const emit = defineEmits<{ saved: [key: string] }>();

const LEVELS = ['L1', 'L2', 'L3', 'L4', 'L5'];

const form = ref({ key: '', name: '', description: '', icon: 'MagicStick', category: 'custom', level: 'L1', scenes: '', order: 100, definition: '', note: '' });
const errors = ref<string[]>([]);
const saving = ref(false);
const isCreate = computed(() => props.template === null);

watch(
  () => [open.value, props.template] as const,
  ([o, t]) => {
    if (!o) return;
    errors.value = [];
    form.value = t
      ? {
          key: t.key,
          name: t.name,
          description: t.description,
          icon: t.icon,
          category: t.category,
          level: t.level,
          scenes: t.scenes.join('，'),
          order: t.order,
          definition: JSON.stringify(t.definition ?? {}, null, 2),
          note: '',
        }
      : {
          key: '',
          name: '',
          description: '',
          icon: 'MagicStick',
          category: 'custom',
          level: 'L1',
          scenes: '',
          order: 100,
          definition: '{\n  "inputs": [],\n  "outputs": [],\n  "logic": { "mode": "prompt" }\n}',
          note: '',
        };
  },
  { immediate: true },
);

function body(definition: Record<string, unknown>): AiToolTemplateInput {
  const f = form.value;
  return {
    ...(isCreate.value ? { key: f.key.trim() } : {}),
    name: f.name.trim(),
    description: f.description.trim(),
    icon: f.icon.trim() || 'MagicStick',
    category: f.category,
    level: f.level,
    scenes: splitList(f.scenes),
    sort_order: f.order,
    definition,
    note: f.note.trim() || undefined,
  };
}

async function check(): Promise<Record<string, unknown> | null> {
  const parsed = parseDefinition(form.value.definition);
  if (parsed.error || !parsed.value) {
    errors.value = [parsed.error ?? '定义不合法'];
    return null;
  }
  try {
    const r = await validateToolTemplate(parsed.value);
    errors.value = r.errors;
    return r.ok ? parsed.value : null;
  } catch (e) {
    errors.value = [contentErrorMessage(e, '校验失败')];
    return null;
  }
}

async function onCheck() {
  if (await check()) ElMessage.success('定义校验通过');
}

async function save() {
  const def = await check();
  if (!def) return;
  const t = props.template;
  const reason = await askL2Reason(
    t ? `改版「${t.name}」` : `新增${extName.item}模板`,
    t
      ? `保存后版本 +1，所有企业「从模板创建」立即用新内容${t.follow_builtin && t.is_builtin ? '（不再跟随发版的内置 JSON，可随时「恢复内置」）' : ''}；已创建的${extName.tool}不受影响。`
      : '保存后所有企业都能在「从模板创建」里看到它。',
  );
  if (!reason) return;
  saving.value = true;
  try {
    const r = t ? await reviseToolTemplate(t.key, body(def), reason) : await createToolTemplate(body(def), reason);
    ElMessage.success('已保存');
    open.value = false;
    emit('saved', r.key);
  } catch (e) {
    const d = contentErrorDetails(e);
    errors.value = Array.isArray(d) ? d : [contentErrorMessage(e, '保存失败')];
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="open" :title="template ? `改版：${template.name}（v${template.version}）` : `新增${extName.item}模板`" width="860px" :close-on-click-modal="false">
    <ElForm label-width="96px">
      <ElFormItem label="模板标识">
        <ElInput v-model="form.key" :disabled="!isCreate" placeholder="小写字母开头，小写字母 / 数字 / 下划线，例如 invoice_check" maxlength="48" />
      </ElFormItem>
      <ElFormItem label="名称"><ElInput v-model="form.name" maxlength="64" /></ElFormItem>
      <ElFormItem label="说明"><ElInput v-model="form.description" type="textarea" :rows="2" maxlength="500" /></ElFormItem>
      <div class="flex gap-2">
        <ElFormItem label="分类" class="flex-1">
          <ElSelect v-model="form.category">
            <ElOption v-for="c in categories" :key="c" :label="c" :value="c" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="复杂度" class="flex-1">
          <ElSelect v-model="form.level">
            <ElOption v-for="l in LEVELS" :key="l" :label="l" :value="l" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="排序" class="flex-1"><ElInputNumber v-model="form.order" :min="0" :max="10000" /></ElFormItem>
      </div>
      <ElFormItem label="图标"><ElInput v-model="form.icon" maxlength="64" placeholder="Element Plus 图标名，例如 MagicStick" /></ElFormItem>
      <ElFormItem label="适用场景"><ElInput v-model="form.scenes" placeholder="逗号分隔，最多 20 个" /></ElFormItem>
      <ElFormItem label="定义 JSON">
        <ElInput v-model="form.definition" type="textarea" :rows="16" class="font-mono" />
        <NoSecret />
      </ElFormItem>
      <ElFormItem label="改版说明"><ElInput v-model="form.note" maxlength="500" placeholder="可选" /></ElFormItem>
    </ElForm>
    <ElAlert v-if="errors.length" type="error" :closable="false" title="校验没通过">
      <div v-for="(e, i) in errors" :key="i" class="text-12px">{{ e }}</div>
    </ElAlert>
    <div v-if="template?.versions?.length" class="mt-3">
      <div class="mb-1 text-13px font-600">版本记录</div>
      <ElTable :data="template.versions" size="small" max-height="220">
        <ElTableColumn label="版本" width="70"><template #default="{ row }">v{{ row.version }}</template></ElTableColumn>
        <ElTableColumn label="动作" width="100"><template #default="{ row }">{{ TEMPLATE_ACTION_LABELS[row.action] ?? row.action }}</template></ElTableColumn>
        <ElTableColumn label="原因" prop="reason" min-width="200" show-overflow-tooltip />
        <ElTableColumn label="操作人" width="120"><template #default="{ row }">{{ row.created_by_name || row.created_by || '系统' }}</template></ElTableColumn>
        <ElTableColumn label="时间" width="150"><template #default="{ row }">{{ (row.created_at || '').slice(0, 16).replace('T', ' ') }}</template></ElTableColumn>
        <ElTableColumn label="定义摘要" prop="definition_sha1" width="120" />
      </ElTable>
    </div>
    <template #footer>
      <ElButton @click="open = false">取消</ElButton>
      <ElButton @click="onCheck">校验</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </ElDialog>
</template>
