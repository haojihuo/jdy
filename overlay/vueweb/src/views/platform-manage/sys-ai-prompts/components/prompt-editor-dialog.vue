<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElSwitch, ElTag } from 'element-plus';
import type { PromptBuiltin, PromptVersion, PromptVersionInput } from '@/service/api/ai-content';
import { parseJsonObject, placeholderCheck } from './prompt-view';

/**
 * 提示词草稿编辑（新建 / 修改 / 从某版本复制）。system / user 留空 = 沿用内置版；{{key}} 只能用本阶段登记的占位符。
 */
const props = defineProps<{
  /** null = 新建；有值 = 编辑这个草稿 */
  version: PromptVersion | null;
  /** 新建时的初始内容（从内置版 / 某版本复制） */
  seed: { name: string; system: string; user: string; json_schema: Record<string, unknown> | null; model: string | null; use_reasoner: boolean } | null;
  builtin: PromptBuiltin | null;
  placeholders: string[];
  note?: string | null;
  saving?: boolean;
}>();
const emit = defineEmits<{ submit: [input: PromptVersionInput] }>();
const visible = defineModel<boolean>({ required: true });

const form = ref({ name: '', system: '', user: '', schema: '', model: '', reasoner: false, note: '' });
const error = ref('');

watch(visible, v => {
  if (!v) return;
  error.value = '';
  const src = props.version
    ? {
        name: props.version.name,
        system: props.version.system_prompt,
        user: props.version.user_prompt_tpl ?? '',
        json_schema: props.version.json_schema,
        model: props.version.model,
        use_reasoner: props.version.use_reasoner,
      }
    : props.seed;
  form.value = {
    name: src?.name ?? '',
    system: src?.system ?? '',
    user: src?.user ?? '',
    schema: src?.json_schema ? JSON.stringify(src.json_schema, null, 2) : '',
    model: src?.model ?? '',
    reasoner: src?.use_reasoner ?? false,
    note: props.version?.note ?? '',
  };
});

const check = computed(() => placeholderCheck(`${form.value.system}\n${form.value.user}`, props.placeholders));

function insert(key: string) {
  form.value.system += `{{${key}}}`;
}

function submit() {
  if (!form.value.name.trim()) {
    error.value = '请给这个版本起个名字';
    return;
  }
  if (!form.value.system.trim() && !form.value.user.trim()) {
    error.value = '系统提示词和 user 模板至少写一个';
    return;
  }
  if (check.value.unknown.length) {
    error.value = `这些占位符本阶段没有：${check.value.unknown.map(k => `{{${k}}}`).join('、')}`;
    return;
  }
  const schema = parseJsonObject(form.value.schema);
  if (schema.error) {
    error.value = `json_schema ${schema.error}`;
    return;
  }
  if (form.value.model && !/^[A-Za-z0-9._:/-]{1,64}$/.test(form.value.model)) {
    error.value = '模型名只能是字母、数字和 . _ : / -';
    return;
  }
  emit('submit', {
    name: form.value.name.trim(),
    system_prompt: form.value.system,
    user_prompt_tpl: form.value.user.trim() ? form.value.user : null,
    json_schema: schema.value,
    model: form.value.model.trim() || null,
    use_reasoner: form.value.reasoner,
    note: form.value.note.trim() || null,
  });
}
</script>

<template>
  <ElDialog v-model="visible" :title="version ? `编辑草稿 v${version.version}` : '新建草稿'" width="900px" append-to-body :close-on-click-modal="false">
    <ElAlert v-if="note" type="warning" :closable="false" :title="note" class="mb-2" />
    <ElForm label-width="110px" label-position="right">
      <ElFormItem label="版本名称" required>
        <ElInput v-model="form.name" maxlength="128" placeholder="例如：澄清问题更聚焦" />
      </ElFormItem>
      <ElFormItem label="可用占位符">
        <div class="flex flex-wrap gap-1">
          <ElTag v-for="k in placeholders" :key="k" size="small" class="cursor-pointer" @click="insert(k)">{{ `\{\{${k}\}\}` }}</ElTag>
          <span class="text-12px text-[var(--el-text-color-secondary)]">点一下插到系统提示词末尾；生成时换成真实内容</span>
        </div>
      </ElFormItem>
      <ElFormItem label="系统提示词">
        <ElInput v-model="form.system" type="textarea" :rows="14" placeholder="留空 = 沿用内置版的系统提示词" class="mono" />
      </ElFormItem>
      <ElFormItem label="user 模板">
        <ElInput v-model="form.user" type="textarea" :rows="6" placeholder="留空 = 沿用内置版的 user 消息（推荐）" class="mono" />
      </ElFormItem>
      <ElFormItem label="输出契约">
        <ElInput v-model="form.schema" type="textarea" :rows="4" placeholder="json_schema（可选，JSON 对象；目前只做记录，生成侧仍按代码校验）" class="mono" />
      </ElFormItem>
      <ElFormItem label="模型">
        <div class="flex items-center gap-3 w-full">
          <ElInput v-model="form.model" class="w-260px" placeholder="留空 = 默认模型" />
          <span class="text-13px">推理档</span>
          <ElSwitch v-model="form.reasoner" />
        </div>
      </ElFormItem>
      <ElFormItem label="备注">
        <ElInput v-model="form.note" maxlength="500" placeholder="改了什么、为什么" />
      </ElFormItem>
    </ElForm>
    <div v-if="check.unknown.length" class="text-12px text-[var(--el-color-danger)]">
      未登记的占位符：{{ check.unknown.map(k => `\{\{${k}\}\}`).join('、') }}
    </div>
    <div v-if="error" class="text-12px text-[var(--el-color-danger)]">{{ error }}</div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="submit">保存草稿</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.mono :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  font-size: 12px;
}
</style>
