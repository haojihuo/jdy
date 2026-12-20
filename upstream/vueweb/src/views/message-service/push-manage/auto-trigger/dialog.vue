<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import type { FormInstance, FormRules } from 'element-plus';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'MessagePushAutoTriggerDialog' });

export interface AutoTriggerForm {
  id?: string;
  title: string;
  triggerCondition: string;
  receiveTargets: string;
  pushChannels: string[];
  clickAction: string;
  clickActionUrl: string;
  templateContent: string;
}

const visible = defineModel<boolean>({ required: true });

const props = withDefaults(
  defineProps<{
    form?: AutoTriggerForm | null;
    saving?: boolean;
  }>(),
  {
    form: null,
    saving: false,
  },
);

const emit = defineEmits<{
  confirm: [form: AutoTriggerForm];
}>();

const formRef = ref<FormInstance>();

const localForm = ref<AutoTriggerForm>({
  title: '',
  triggerCondition: '',
  receiveTargets: '',
  pushChannels: [],
  clickAction: '',
  clickActionUrl: '',
  templateContent: '',
});

const dialogTitle = computed(() => (props.form?.id ? '编辑自动触发规则' : '新增自动触发规则'));

const formRules: FormRules<AutoTriggerForm> = {
  title: [{ required: true, message: '请输入规则名称', trigger: 'blur' }],
  triggerCondition: [{ required: true, message: '请输入触发条件', trigger: 'blur' }],
  receiveTargets: [{ required: true, message: '请输入接收对象', trigger: 'blur' }],
  pushChannels: [{ type: 'array', required: true, message: '请选择推送渠道', trigger: 'change' }],
  templateContent: [{ required: true, message: '请输入模板内容', trigger: 'blur' }],
};

function closeDialog() {
  visible.value = false;
}

async function handleConfirm() {
  if (!formRef.value) return;
  try {
    await formRef.value.validate();
  } catch {
    return;
  }
  emit('confirm', { ...localForm.value });
}

watch(
  () => [visible.value, props.form] as const,
  ([open, form]) => {
    if (!open) {
      formRef.value?.clearValidate();
      return;
    }
    if (!form) return;
    localForm.value = {
      id: form.id,
      title: form.title,
      triggerCondition: form.triggerCondition,
      receiveTargets: form.receiveTargets,
      pushChannels: [...form.pushChannels],
      clickAction: form.clickAction,
      clickActionUrl: form.clickActionUrl,
      templateContent: form.templateContent,
    };
  },
  { immediate: true },
);
</script>

<template>
  <StandardDialog v-model="visible" :title="dialogTitle" width="720px" top="8vh">
    <ElForm
      ref="formRef"
      :model="localForm"
      :rules="formRules"
      label-position="top"
      class="message-push-dialog-form"
    >
      <ElFormItem label="规则名称" prop="title">
        <ElInput v-model="localForm.title" placeholder="请输入规则名称" maxlength="50" />
      </ElFormItem>
      <ElFormItem label="触发条件" prop="triggerCondition">
        <ElInput
          v-model="localForm.triggerCondition"
          type="textarea"
          :rows="3"
          placeholder="请输入触发条件"
        />
      </ElFormItem>
      <ElFormItem label="接收对象" prop="receiveTargets">
        <ElInput v-model="localForm.receiveTargets" placeholder="请输入接收对象" />
      </ElFormItem>
      <ElFormItem label="推送渠道" prop="pushChannels">
        <ElCheckboxGroup v-model="localForm.pushChannels">
          <ElCheckbox value="站内信">站内信</ElCheckbox>
          <ElCheckbox value="短信">短信</ElCheckbox>
          <ElCheckbox value="邮件">邮件</ElCheckbox>
        </ElCheckboxGroup>
      </ElFormItem>
      <ElFormItem label="点击后打开" prop="clickAction">
        <ElInput v-model="localForm.clickAction" placeholder="请输入跳转地址或页面" />
      </ElFormItem>
      <ElFormItem label="模板" prop="templateContent">
        <ElInput
          v-model="localForm.templateContent"
          type="textarea"
          :rows="5"
          placeholder="请输入模板内容"
        />
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="closeDialog">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="handleConfirm">确认</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
@use '../styles.scss';
</style>
