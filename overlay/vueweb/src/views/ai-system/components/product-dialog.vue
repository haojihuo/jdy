<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { Picture, Upload } from '@element-plus/icons-vue';
import type { AiSystemItem } from '@/service/api/ai-system';
import { resolveAiSystemError, updateAiSystemProduct } from '@/service/api/ai-system';
import StandardDialog from '@/components/common/standard-dialog.vue';
import SystemPrototype from './system-prototype.vue';

/**
 * 产品编辑：卡片上展示的名称、一句话简介、封面图。
 *
 * 名称会一并成为工作台 / AI 问数里的系统名；封面不传就用自动画的原型缩略图。
 * 封面以 data URL 随 JSON 走（网关只透传 JSON），所以限制 300KB。
 */
defineOptions({ name: 'AiSystemProductDialog' });

const emit = defineEmits<{ saved: [] }>();

const COVER_MAX = 300 * 1024;

const visible = ref(false);
const saving = ref(false);
const item = ref<AiSystemItem | null>(null);

const name = ref('');
const summary = ref('');
/** undefined = 没动封面；null = 删掉；string = 新封面 */
const cover = ref<string | null | undefined>(undefined);
const fileInput = ref<HTMLInputElement | null>(null);

const effectiveCover = computed(() => (cover.value === undefined ? item.value?.product?.cover ?? null : cover.value));

/** 预览用：把当前编辑态拼成一个 item 喂给原型组件 */
const preview = computed<AiSystemItem | null>(() => {
  if (!item.value) return null;
  return {
    ...item.value,
    name: name.value.trim() || item.value.name,
    product: { summary: summary.value, cover: effectiveCover.value },
  };
});

function open(target: AiSystemItem) {
  item.value = target;
  name.value = target.name;
  summary.value = target.product?.summary ?? '';
  cover.value = undefined;
  visible.value = true;
}

function pickFile() {
  fileInput.value?.click();
}

function onFile(e: Event) {
  const input = e.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  if (!/^image\/(png|jpeg|webp|gif)$/.test(file.type)) {
    ElMessage.warning('封面只支持 PNG / JPG / WebP / GIF');
    return;
  }
  if (file.size > COVER_MAX) {
    ElMessage.warning('封面图请控制在 300KB 以内');
    return;
  }
  const reader = new FileReader();
  reader.onload = () => {
    cover.value = typeof reader.result === 'string' ? reader.result : undefined;
  };
  reader.readAsDataURL(file);
}

function clearCover() {
  cover.value = null;
}

async function save() {
  if (!item.value) return;
  const n = name.value.trim();
  if (!n) {
    ElMessage.warning('请填写产品名称');
    return;
  }
  saving.value = true;
  try {
    const body: { name: string; summary: string | null; cover?: string | null } = {
      name: n,
      summary: summary.value.trim() || null,
    };
    if (cover.value !== undefined) body.cover = cover.value;
    await updateAiSystemProduct(item.value.session_id, body);
    ElMessage.success('产品信息已保存');
    visible.value = false;
    emit('saved');
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '保存失败'));
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="产品编辑"
    width="760px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
  >
    <div v-if="item" class="flex gap-24px lt-sm:flex-col">
      <!-- 左：封面 / 原型预览 -->
      <div class="w-300px shrink-0 lt-sm:w-full">
        <SystemPrototype v-if="preview" :item="preview" />
        <div class="mt-10px flex items-center gap-8px">
          <ElButton size="small" @click="pickFile">
            <ElIcon class="mr-4px"><Upload /></ElIcon>
            上传封面
          </ElButton>
          <ElButton v-if="effectiveCover" size="small" text type="danger" @click="clearCover">恢复自动原型图</ElButton>
          <input ref="fileInput" type="file" accept="image/png,image/jpeg,image/webp,image/gif" class="hidden" @change="onFile" />
        </div>
        <p class="m-0 mt-6px flex items-start gap-4px text-12px text-[var(--el-text-color-placeholder)] leading-relaxed">
          <ElIcon class="mt-2px shrink-0"><Picture /></ElIcon>
          <span>建议 16:10、300KB 以内。不上传则按系统的目录与仪表盘自动绘制原型图。</span>
        </p>
      </div>

      <!-- 右：名称 / 简介 -->
      <div class="min-w-0 flex-1">
        <ElForm label-position="top" @submit.prevent="save">
          <ElFormItem label="产品名称" required>
            <ElInput v-model="name" maxlength="50" show-word-limit placeholder="例如：安全生产管理系统" />
            <p class="m-0 mt-4px text-12px text-[var(--el-text-color-placeholder)]">
              卡片、工作台与 AI 问数里显示的名字。
            </p>
          </ElFormItem>
          <ElFormItem label="产品简介">
            <ElInput
              v-model="summary"
              type="textarea"
              :rows="4"
              maxlength="200"
              show-word-limit
              resize="none"
              placeholder="一两句话说明这套系统解决什么问题。留空则显示生成时的需求描述。"
            />
          </ElFormItem>
        </ElForm>
        <div class="rd-8px bg-[var(--el-fill-color-lighter)] px-12px py-10px text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
          <div class="mb-2px font-600 text-[var(--el-text-color-regular)]">生成时的需求</div>
          <div class="line-clamp-3">{{ item.intent_text || '—' }}</div>
        </div>
      </div>
    </div>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="save">保存</ElButton>
    </template>
  </StandardDialog>
</template>
