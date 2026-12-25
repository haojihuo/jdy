<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import type { FormInstance, FormRules, UploadFile, UploadProps } from 'element-plus';
import { extractSystemAppErrorMessage } from '@/service/api/system-app';
import { uploadSystemAppIconUrl } from '@/service/api/oss';
import {
  type SystemConfigItem,
  createSystemConfig,
  getSystemConfigDetail,
  updateSystemConfig,
} from '@/service/mock/system-config';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'CubeSystemConfigDialog' });

const emit = defineEmits<{
  saved: [];
  /** jdy2-cube-ai: created event */
  created: [item: SystemConfigItem];
}>();

const formVisible = ref(false);
const formMode = ref<'create' | 'edit'>('create');
const editingItemId = ref<number | null>(null);
const formDetailLoading = ref(false);
const formSubmitLoading = ref(false);
/** 编辑回显时的原始 icon，用于 PUT 时判断是否变更 */
const editingOriginalIcon = ref<string | undefined>(undefined);
const iconTouched = ref(false);
/** 待上传的本地图片文件（提交时走 OSS，icon 字段只存 URL） */
const pendingIconFile = ref<File | null>(null);
let iconPreviewObjectUrl: string | null = null;

const MAX_ICON_SIZE_MB = 2;

const formModel = reactive({
  name: '',
  iconUrl: '',
});

const formRef = ref<FormInstance>();

const formRules: FormRules = {
  name: [
    { required: true, message: '请输入名称', trigger: ['blur', 'change'] },
    {
      validator: (_rule, value, callback) => {
        if (typeof value === 'string' && !value.trim()) {
          callback(new Error('请输入名称'));
        } else {
          callback();
        }
      },
      trigger: ['blur', 'change'],
    },
  ],
};

const dialogTitle = computed(() => (formMode.value === 'create' ? '自主搭建系统' : '修改系统'));

function onFormDialogOpened() {
  formRef.value?.clearValidate();
}

function revokeIconPreviewObjectUrl() {
  if (iconPreviewObjectUrl) {
    URL.revokeObjectURL(iconPreviewObjectUrl);
    iconPreviewObjectUrl = null;
  }
}

function resetFormModel() {
  formModel.name = '';
  revokeIconPreviewObjectUrl();
  pendingIconFile.value = null;
  formModel.iconUrl = '';
  editingItemId.value = null;
  editingOriginalIcon.value = undefined;
  iconTouched.value = false;
  formDetailLoading.value = false;
  formSubmitLoading.value = false;
}

function openCreateDialog() {
  formMode.value = 'create';
  resetFormModel();
  formVisible.value = true;
}

async function openEditDialog(item: SystemConfigItem) {
  formMode.value = 'edit';
  revokeIconPreviewObjectUrl();
  pendingIconFile.value = null;
  editingItemId.value = item.id;
  formModel.name = item.name;
  formModel.iconUrl = item.iconUrl || '';
  editingOriginalIcon.value = item.iconUrl;
  iconTouched.value = false;
  formVisible.value = true;
  formDetailLoading.value = true;
  try {
    const detail = await getSystemConfigDetail(item.id);
    if (!detail) {
      ElMessage.error('系统不存在或已被删除');
      formVisible.value = false;
      emit('saved');
      return;
    }
    formModel.name = detail.name;
    formModel.iconUrl = detail.iconUrl || '';
    editingOriginalIcon.value = detail.iconUrl;
  } catch (error) {
    ElMessage.error(extractSystemAppErrorMessage(error));
    formVisible.value = false;
  } finally {
    formDetailLoading.value = false;
  }
}

function closeFormDialog() {
  revokeIconPreviewObjectUrl();
  pendingIconFile.value = null;
  formVisible.value = false;
}

const handleIconChange: UploadProps['onChange'] = (uploadFile: UploadFile) => {
  const raw = uploadFile.raw;
  if (!raw) return;
  if (!raw.type.startsWith('image/')) {
    ElMessage.warning('请上传图片文件');
    return;
  }
  if (raw.size > MAX_ICON_SIZE_MB * 1024 * 1024) {
    ElMessage.warning(`图片大小不能超过 ${MAX_ICON_SIZE_MB}MB`);
    return;
  }
  revokeIconPreviewObjectUrl();
  pendingIconFile.value = raw;
  iconPreviewObjectUrl = URL.createObjectURL(raw);
  formModel.iconUrl = iconPreviewObjectUrl;
  iconTouched.value = true;
};

function clearIcon() {
  revokeIconPreviewObjectUrl();
  pendingIconFile.value = null;
  formModel.iconUrl = '';
  iconTouched.value = true;
}

/** 解析提交用的 icon：新选图走 OSS；未改图编辑时不传；清空传 null */
async function resolveIconForSubmit(): Promise<{ iconUrl?: string; iconTouched: boolean }> {
  if (pendingIconFile.value) {
    const url = await uploadSystemAppIconUrl(pendingIconFile.value);
    return { iconUrl: url, iconTouched: true };
  }
  if (formMode.value === 'edit' && !iconTouched.value) {
    return { iconTouched: false };
  }
  if (iconTouched.value) {
    const trimmed = formModel.iconUrl.trim();
    return { iconUrl: trimmed || undefined, iconTouched: true };
  }
  return { iconTouched: false };
}

async function submitForm() {
  const form = formRef.value;
  if (!form || formSubmitLoading.value) return;

  try {
    await form.validate();
  } catch {
    return;
  }

  const name = formModel.name.trim();

  formSubmitLoading.value = true;
  try {
    const { iconUrl, iconTouched: submitIconTouched } = await resolveIconForSubmit();
    if (formMode.value === 'create') {
      const created = await createSystemConfig({
        name,
        iconUrl: submitIconTouched ? iconUrl : undefined,
      });
      emit('saved');
      ElMessage.success('已添加');
      emit('created', created);
    } else if (editingItemId.value !== null) {
      const updated = await updateSystemConfig(editingItemId.value, {
        name,
        iconUrl,
        iconTouched: submitIconTouched,
      });
      if (!updated) {
        ElMessage.error('系统不存在或已被删除');
        formVisible.value = false;
        emit('saved');
        return;
      }
      emit('saved');
      ElMessage.success('已更新');
    }
    closeFormDialog();
  } catch (error) {
    ElMessage.error(extractSystemAppErrorMessage(error));
  } finally {
    formSubmitLoading.value = false;
  }
}

defineExpose({ openCreateDialog, openEditDialog });
</script>

<template>
  <StandardDialog
    v-model="formVisible"
    :title="dialogTitle"
    width="480px"
    :show-fullscreen="false"
    align-center
    @opened="onFormDialogOpened"
    @closed="resetFormModel"
  >
    <div v-loading="formDetailLoading">
      <ElForm
        ref="formRef"
        :model="formModel"
        :rules="formRules"
        label-width="88px"
        label-position="right"
        @submit.prevent
      >
        <ElFormItem label="名称" prop="name">
          <ElInput
            v-model="formModel.name"
            placeholder="请输入系统名称"
            maxlength="50"
            show-word-limit
            clearable
          />
        </ElFormItem>
        <ElFormItem label="上传图标">
          <div class="flex flex-wrap items-center gap-12px">
            <ElUpload
              class="icon-uploader"
              :show-file-list="false"
              :auto-upload="false"
              accept="image/*"
              :on-change="handleIconChange"
            >
              <template v-if="formModel.iconUrl">
                <div
                  class="relative h-88px w-88px cursor-pointer overflow-hidden border border-[var(--el-border-color)] rd-full border-solid"
                >
                  <img :src="formModel.iconUrl" alt="" class="h-full w-full object-cover" />
                  <div
                    class="absolute inset-0 flex items-center justify-center bg-black/40 text-12px text-white opacity-0 transition-opacity hover:opacity-100"
                  >
                    更换
                  </div>
                </div>
              </template>
              <ElButton v-else type="primary" plain>选择图片</ElButton>
            </ElUpload>
            <ElButton v-if="formModel.iconUrl" text type="danger" @click="clearIcon">清除</ElButton>
          </div>
          <p class="m-0 mt-8px text-12px text-[var(--el-text-color-secondary)]">
            支持常见图片格式，建议正方形图标
          </p>
        </ElFormItem>
      </ElForm>
    </div>
    <template #footer>
      <ElButton @click="closeFormDialog">取消</ElButton>
      <ElButton type="primary" :loading="formSubmitLoading" @click="submitForm">确定</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.icon-uploader {
  :deep(.el-upload) {
    border: none;
    background: transparent;
  }
}
</style>
