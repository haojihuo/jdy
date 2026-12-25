<script setup lang="ts">
import { computed, ref } from 'vue';
import type { FormInstance, FormRules, UploadRequestOptions } from 'element-plus';
import {
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDatePicker,
  ElDivider,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElUpload,
} from 'element-plus';
import { Upload } from '@element-plus/icons-vue';
import { uploadOssFile } from '@/service/api/oss';
import { registerPartnerFile } from '@/service/api/partner-flow';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import FileList from './file-list.vue';

/**
 * 轻量表单渲染（P2 §3.4 一期 14 种字段）。
 *
 * 为什么不直接用平台的 FormRuntime：它的 scope 要 systemId / columnId，附件、图片控件依赖栏目上下文（P2 风险 R6），
 * 伙伴申请是平台级数据、不属于任何系统。字段定义仍按 fieldSchema 的子集（field / label / type / required / options），
 * 二期若给 FormRuntime 做了 scope.mode='partner' 适配，可以整块替换本组件。
 * 附件上传到 oss-service 非公开盘（biz_domain=partner-apply），值存 {id, name, size, type}（与引擎 FormSchema 一致）。
 */
defineOptions({ name: 'PartnerFormFields' });

const props = defineProps<{
  fields: Api.PartnerFlow.FormField[];
  model: Record<string, any>;
  readonly?: boolean;
  labelWidth?: string;
  /** 所属流程实例号：附件登记时带上（A 据此给审核人授权读附件） */
  instanceNo?: string;
}>();

const formRef = ref<FormInstance>();
const uploading = ref<string | null>(null);
/** 正在上传的个数：几个字段可能同时在传 */
const uploadCount = ref(0);

const MOBILE = /^1\d{10}$/;
const EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

const rules = computed<FormRules>(() => {
  const r: FormRules = {};
  props.fields.forEach((f) => {
    if (f.type === 'divider') return;
    const list: any[] = [];
    if (f.required) {
      list.push({
        required: true,
        trigger: ['blur', 'change'],
        validator: (_: unknown, v: unknown, cb: (e?: Error) => void) => {
          const empty = v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0);
          cb(empty ? new Error(`请填写${f.label}`) : undefined);
        },
      });
    }
    if (f.type === 'mobile') list.push({ pattern: MOBILE, message: '手机号格式不对', trigger: 'blur' });
    if (f.type === 'email') list.push({ pattern: EMAIL, message: '邮箱格式不对', trigger: 'blur' });
    if (list.length) r[f.field] = list;
  });
  return r;
});

function files(field: string): Api.PartnerFlow.FileRef[] {
  const v = props.model[field];
  return Array.isArray(v) ? v : [];
}

function removeFile(field: string, idx: number) {
  const list = [...files(field)];
  list.splice(idx, 1);
  props.model[field] = list;
}

async function upload(f: Api.PartnerFlow.FormField, opts: UploadRequestOptions) {
  const max = f.max_count ?? 5;
  if (files(f.field).length >= max) {
    ElMessage.warning(`${f.label}最多 ${max} 个`);
    return;
  }
  if (f.type === 'image' && !opts.file.type.startsWith('image/')) {
    ElMessage.warning('请上传图片');
    return;
  }
  uploading.value = f.field;
  uploadCount.value += 1;
  try {
    const rec = await uploadOssFile(opts.file, 'partner-apply', { visibility: 'private' });
    await registerPartnerFile(rec.id, props.instanceNo);
    props.model[f.field] = [...files(f.field), { id: rec.id, name: rec.origin_filename || opts.file.name, size: rec.size ?? opts.file.size, type: opts.file.type || undefined }];
    formRef.value?.validateField(f.field).catch(() => undefined);
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '上传失败'));
  } finally {
    uploadCount.value -= 1;
    uploading.value = null;
  }
}

async function validate(): Promise<boolean> {
  if (!formRef.value) return true;
  try {
    await formRef.value.validate();
    return true;
  } catch {
    return false;
  }
}

defineExpose({ validate, uploadCount });
</script>

<template>
  <ElForm ref="formRef" :model="model" :rules="readonly ? undefined : rules" :label-width="labelWidth ?? '120px'" class="pff" :disabled="readonly">
    <template v-for="f in fields" :key="f.field">
      <ElDivider v-if="f.type === 'divider'" content-position="left">
        <span class="pff-divider">{{ f.label }}</span>
      </ElDivider>
      <ElFormItem v-else :label="f.label" :prop="f.field" :required="f.required">
        <ElInput v-if="f.type === 'input' || f.type === 'mobile' || f.type === 'email' || f.type === 'region'" v-model="model[f.field]" :placeholder="f.placeholder" :maxlength="f.max_length ?? undefined" clearable />
        <ElInput v-else-if="f.type === 'textarea'" v-model="model[f.field]" type="textarea" :rows="3" :placeholder="f.placeholder" :maxlength="f.max_length ?? 2000" show-word-limit />
        <ElInputNumber
          v-else-if="f.type === 'number' || f.type === 'money'"
          v-model="model[f.field]"
          :min="f.min ?? undefined"
          :max="f.max ?? undefined"
          :precision="f.type === 'money' ? 2 : undefined"
          controls-position="right"
          class="w-220px"
        />
        <ElDatePicker v-else-if="f.type === 'date'" v-model="model[f.field]" type="date" value-format="YYYY-MM-DD" :placeholder="f.placeholder" />
        <ElRadioGroup v-else-if="f.type === 'radio'" v-model="model[f.field]">
          <ElRadio v-for="o in f.options ?? []" :key="o.value" :value="o.value">{{ o.label }}</ElRadio>
        </ElRadioGroup>
        <ElCheckboxGroup v-else-if="f.type === 'checkbox'" v-model="model[f.field]">
          <ElCheckbox v-for="o in f.options ?? []" :key="o.value" :value="o.value">{{ o.label }}</ElCheckbox>
        </ElCheckboxGroup>
        <ElSelect v-else-if="f.type === 'select'" v-model="model[f.field]" :placeholder="f.placeholder ?? '请选择'" clearable filterable class="w-260px">
          <ElOption v-for="o in f.options ?? []" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
        <div v-else-if="f.type === 'attachment' || f.type === 'image'" class="pff-files">
          <ElUpload
            v-if="!readonly"
            :show-file-list="false"
            :http-request="(o: UploadRequestOptions) => upload(f, o)"
            :accept="f.type === 'image' ? 'image/*' : undefined"
          >
            <ElButton :icon="Upload" :loading="uploading === f.field">{{ f.type === 'image' ? '上传图片' : '上传附件' }}</ElButton>
          </ElUpload>
          <FileList :files="files(f.field)" :removable="!readonly" @remove="(i: number) => removeFile(f.field, i)" />
        </div>
        <div v-if="f.help" class="pff-help">{{ f.help }}</div>
      </ElFormItem>
    </template>
  </ElForm>
</template>

<style scoped>
.pff-divider {
  font-weight: 600;
}

.pff-files {
  display: flex;
  flex-direction: column;
  gap: 4px;
}

.pff-help {
  width: 100%;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}
</style>
