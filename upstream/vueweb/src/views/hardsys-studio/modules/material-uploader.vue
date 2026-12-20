<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElMessage, ElTag } from 'element-plus';
import { UploadFilled } from '@element-plus/icons-vue';
import { extractText, isAcceptedFile } from '@/views/ai-system/components/expert-library/extract-text';

/**
 * 需求材料上传（新建系统 / 工作台）：docx / pdf / txt / md / xlsx 在浏览器里解析成文字（复用专家库的 mammoth / pdfjs），
 * 图片（流程图、表单截图、手绘草图）转 data URL，由后端多模态模型读成文字。
 * 这里只负责解析，真正上传由父组件在拿到 systemId 后调 uploadHsMaterial。
 */
export interface PendingMaterial {
  key: string;
  filename: string;
  mime: string;
  size: number;
  kind: 'doc' | 'image';
  text?: string;
  image?: string;
  chars: number;
  status: 'ready' | 'uploading' | 'done' | 'failed';
  error?: string;
}

const props = defineProps<{ modelValue: PendingMaterial[]; disabled?: boolean }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: PendingMaterial[]): void }>();

const inputRef = ref<HTMLInputElement | null>(null);
const parsing = ref(false);

const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/webp', 'image/gif'];
const MAX_IMAGE = 8 * 1024 * 1024;

function pick() {
  inputRef.value?.click();
}

function readDataUrl(file: File): Promise<string> {
  return new Promise((resolve, reject) => {
    const r = new FileReader();
    r.onload = () => resolve(String(r.result));
    r.onerror = () => reject(new Error('读取图片失败'));
    r.readAsDataURL(file);
  });
}

async function onFiles(e: Event) {
  const files = Array.from((e.target as HTMLInputElement).files ?? []);
  (e.target as HTMLInputElement).value = '';
  if (!files.length) return;
  parsing.value = true;
  const next = [...props.modelValue];
  for (const f of files) {
    const key = `${f.name}-${f.size}-${f.lastModified}`;
    if (next.some((m) => m.key === key)) continue;
    try {
      if (IMAGE_TYPES.includes(f.type)) {
        if (f.size > MAX_IMAGE) throw new Error('图片超过 8MB');
        const image = await readDataUrl(f);
        next.push({ key, filename: f.name, mime: f.type, size: f.size, kind: 'image', image, chars: 0, status: 'ready' });
      } else if (isAcceptedFile(f.name)) {
        const { text, truncated } = await extractText(f);
        if (!text.trim()) throw new Error('没有解析出文字（扫描件 PDF 请截图上传）');
        next.push({ key, filename: f.name, mime: f.type || 'application/octet-stream', size: f.size, kind: 'doc', text, chars: text.length, status: 'ready' });
        if (truncated) ElMessage.warning(`${f.name} 太长，只保留了前面部分`);
      } else {
        throw new Error('只支持 docx / pdf / txt / md / xlsx / 图片');
      }
    } catch (err) {
      ElMessage.error(`${f.name}：${(err as Error).message}`);
    }
  }
  emit('update:modelValue', next);
  parsing.value = false;
}

function remove(key: string) {
  emit(
    'update:modelValue',
    props.modelValue.filter((m) => m.key !== key),
  );
}

function sizeText(n: number) {
  return n > 1024 * 1024 ? `${(n / 1024 / 1024).toFixed(1)} MB` : `${Math.ceil(n / 1024)} KB`;
}
</script>

<template>
  <div>
    <input ref="inputRef" type="file" multiple class="hidden" accept=".docx,.pdf,.txt,.md,.xlsx,.xls,.csv,image/png,image/jpeg,image/webp,image/gif" @change="onFiles" />
    <div class="flex items-center gap-8px">
      <ElButton size="small" :icon="UploadFilled" :loading="parsing" :disabled="disabled" @click="pick">上传材料</ElButton>
      <span class="text-12px text-#909399">需求文档（docx / pdf）、表单截图、流程图、手绘草图都可以，在浏览器里解析，图片由多模态模型转写</span>
    </div>
    <div v-if="modelValue.length" class="mt-8px flex flex-col gap-4px">
      <div v-for="m in modelValue" :key="m.key" class="flex items-center gap-8px rounded-6px bg-#f7f8fa px-8px py-4px text-12px">
        <span>{{ m.kind === 'image' ? '🖼' : '📄' }}</span>
        <span class="truncate font-500">{{ m.filename }}</span>
        <span class="text-#909399">{{ sizeText(m.size) }}<template v-if="m.chars"> · {{ m.chars }} 字</template></span>
        <ElTag v-if="m.status === 'done'" size="small" type="success" effect="plain">已上传</ElTag>
        <ElTag v-else-if="m.status === 'uploading'" size="small" type="warning" effect="plain">上传中</ElTag>
        <ElTag v-else-if="m.status === 'failed'" size="small" type="danger" effect="plain" :title="m.error">失败</ElTag>
        <span class="flex-1" />
        <ElButton v-if="m.status !== 'uploading' && m.status !== 'done'" size="small" text type="danger" :disabled="disabled" @click="remove(m.key)">移除</ElButton>
      </div>
    </div>
  </div>
</template>
