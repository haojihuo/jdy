<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import type { FormInstance, FormRules } from 'element-plus';
import type { AiExpert, AiExpertInput } from '@/service/api/ai-expert';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'AiWorkflowExpertDialog' });

const props = defineProps<{
  /** null = 新建 */
  expert: AiExpert | null;
  saving?: boolean;
}>();

const emit = defineEmits<{
  submit: [input: AiExpertInput & { code?: string }];
}>();

const visible = defineModel<boolean>({ required: true });

const formRef = ref<FormInstance>();

interface FormState {
  code: string;
  name: string;
  description: string;
  domain: string;
  persona: string;
  status: 'active' | 'disabled';
  sortOrder: number;
  /** 三组路由线索在界面上是多行文本，一行一条，提交时拆成数组 */
  keywords: string;
  scenarios: string;
  notFor: string;
}

const form = reactive<FormState>({
  code: '',
  name: '',
  description: '',
  domain: '',
  persona: '',
  status: 'active',
  sortOrder: 0,
  keywords: '',
  scenarios: '',
  notFor: '',
});

const isCreate = computed(() => props.expert === null);

const rules: FormRules<FormState> = {
  code: [
    { required: true, message: '请填写专家编码', trigger: 'blur' },
    {
      pattern: /^[a-z][a-z0-9_]*$/,
      message: '只能用小写字母、数字和下划线，且以字母开头',
      trigger: 'blur',
    },
  ],
  name: [{ required: true, message: '请填写专家名称', trigger: 'blur' }],
};

function toLines(list?: string[]): string {
  return (list ?? []).join('\n');
}

function fromLines(text: string): string[] {
  return text
    .split('\n')
    .map((line) => line.trim())
    .filter(Boolean);
}

watch(
  () => [visible.value, props.expert] as const,
  ([open, expert]) => {
    if (!open) return;

    const hints = expert?.routing_hints ?? {};
    Object.assign(form, {
      code: expert?.code ?? '',
      name: expert?.name ?? '',
      description: expert?.description ?? '',
      domain: expert?.domain ?? '',
      persona: expert?.persona ?? '',
      status: expert?.status ?? 'active',
      sortOrder: expert?.sort_order ?? 0,
      keywords: toLines(hints.keywords),
      scenarios: toLines(hints.scenarios),
      notFor: toLines(hints.not_for),
    });
    formRef.value?.clearValidate();
  },
  { immediate: true },
);

async function submit() {
  const valid = await formRef.value?.validate().catch(() => false);
  if (!valid) return;

  const input: AiExpertInput & { code?: string } = {
    name: form.name.trim(),
    description: form.description.trim() || null,
    domain: form.domain.trim() || null,
    persona: form.persona.trim() || null,
    status: form.status,
    sort_order: form.sortOrder,
    routing_hints: {
      keywords: fromLines(form.keywords),
      scenarios: fromLines(form.scenarios),
      not_for: fromLines(form.notFor),
    },
  };

  // code 只在新建时可设：知识包与历史会话都靠它对上号
  if (isCreate.value) input.code = form.code.trim();

  emit('submit', input);
}
</script>

<template>
  <StandardDialog v-model="visible" :title="isCreate ? '新建专家' : '编辑专家'" width="720px">
    <ElForm ref="formRef" :model="form" :rules="rules" label-width="96px">
      <ElFormItem label="专家编码" prop="code">
        <ElInput v-model="form.code" :disabled="!isCreate" placeholder="如 discrete_erp" />
        <div class="hint">创建后不可修改，知识包与历史会话都靠它对应</div>
      </ElFormItem>

      <ElFormItem label="专家名称" prop="name">
        <ElInput v-model="form.name" placeholder="如 离散型 ERP 专家" />
      </ElFormItem>

      <ElFormItem label="一句话简介">
        <ElInput
          v-model="form.description"
          type="textarea"
          :rows="2"
          maxlength="512"
          show-word-limit
        />
      </ElFormItem>

      <ElFormItem label="业务域">
        <ElInput v-model="form.domain" placeholder="如 erp / crm / safety" />
      </ElFormItem>

      <ElFormItem label="专家人设">
        <ElInput
          v-model="form.persona"
          type="textarea"
          :rows="6"
          maxlength="4000"
          show-word-limit
          placeholder="这段话会拼进每个生成阶段的提示词。写清这位专家的经验背景与判断习惯，比写一堆规则更管用。"
        />
      </ElFormItem>

      <ElDivider content-position="left">意图路由线索</ElDivider>
      <div class="hint hint--block">
        用户提一句需求时，AI 靠这三组线索判断该不该交给这位专家。每行一条。
      </div>

      <ElFormItem label="关键词">
        <ElInput
          v-model="form.keywords"
          type="textarea"
          :rows="4"
          placeholder="离散制造&#10;BOM&#10;工单&#10;派工&#10;领料"
        />
      </ElFormItem>

      <ElFormItem label="典型场景">
        <ElInput
          v-model="form.scenarios"
          type="textarea"
          :rows="3"
          placeholder="服装厂要按订单采购备件并缝制成衣&#10;机加工厂要管工单与工序流转"
        />
      </ElFormItem>

      <ElFormItem label="不适用于">
        <ElInput
          v-model="form.notFor"
          type="textarea"
          :rows="3"
          placeholder="流程型生产（化工、食品连续生产）&#10;纯贸易与分销"
        />
        <div class="hint">反例同样重要：它把容易混淆的需求挡在门外</div>
      </ElFormItem>

      <ElFormItem label="状态">
        <ElRadioGroup v-model="form.status">
          <ElRadio value="active">启用</ElRadio>
          <ElRadio value="disabled">停用</ElRadio>
        </ElRadioGroup>
      </ElFormItem>

      <ElFormItem label="排序">
        <ElInputNumber v-model="form.sortOrder" :min="0" :max="9999" />
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="submit">保存</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.hint {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.5;
  color: #94a3b8;
}

.hint--block {
  margin: -8px 0 16px 96px;
}
</style>
