<script setup lang="ts">
import { computed, ref } from 'vue';
import type { Question, UploadedFile } from '../../types';

/**
 * 文件上传：选择即上传（由父级注入 upload 函数），值为 UploadedFile[]；
 * 预览模式下 upload 为空 → 只做本地展示不真传。
 */
const props = defineProps<{
  q: Question;
  modelValue: UploadedFile[] | undefined;
  upload: ((questionId: string, file: File) => Promise<UploadedFile>) | null;
  maxFileMb: number;
}>();
const emit = defineEmits<{ (e: 'update:modelValue', v: UploadedFile[] | undefined): void }>();

const files = computed(() => props.modelValue ?? []);
const maxCount = computed(() => Math.max(1, Number(props.q.props?.maxCount) || 1));
const maxMb = computed(() => Math.min(props.maxFileMb || 10, Number(props.q.props?.maxSizeMb) || 10));
const accept = computed(() => (props.q.props?.accept === 'image' ? 'image/*' : undefined));
// 用 id 认「上传中」这一行：ref 数组里的元素读出来是响应式代理，拿原对象比 !== 永远不相等，
// 原来按对象删不掉，上传完还多一行「上传中…」（FD8 E04 P-06）
const uploading = ref<{ id: number; name: string; progress: boolean }[]>([]);
let uploadSeq = 0;
const error = ref('');
const input = ref<HTMLInputElement | null>(null);

function fmt(n: number) {
  const b = Number(n) || 0;
  if (b < 1024) return `${b} B`; // 不足 1KB 的原来显示成「0 KB」
  return b < 1024 * 1024 ? `${Math.round(b / 1024)} KB` : `${(b / 1024 / 1024).toFixed(1)} MB`;
}

async function onPick(e: Event) {
  const list = Array.from((e.target as HTMLInputElement).files ?? []);
  (e.target as HTMLInputElement).value = '';
  error.value = '';
  for (const f of list) {
    if (files.value.length + uploading.value.length >= maxCount.value) {
      error.value = `最多上传 ${maxCount.value} 个文件`;
      break;
    }
    if (f.size > maxMb.value * 1024 * 1024) {
      error.value = `「${f.name}」超过 ${maxMb.value}MB`;
      continue;
    }
    if (!props.upload) {
      emit('update:modelValue', [...files.value, { file_id: `preview_${Date.now()}`, name: f.name, size: f.size, mime: f.type }]);
      continue;
    }
    const id = ++uploadSeq;
    uploading.value.push({ id, name: f.name, progress: true });
    try {
      const up = await props.upload(props.q.id, f);
      emit('update:modelValue', [...(props.modelValue ?? []), { ...up, size: Number(up.size) > 0 ? up.size : f.size }]);
    } catch (err) {
      error.value = (err as Error).message || '上传失败';
    } finally {
      uploading.value = uploading.value.filter((x) => x.id !== id);
    }
  }
}

function remove(i: number) {
  const v = [...files.value];
  v.splice(i, 1);
  emit('update:modelValue', v.length ? v : undefined);
}
</script>

<template>
  <div class="file">
    <ul v-if="files.length || uploading.length" class="file__list">
      <li v-for="(f, i) in files" :key="f.file_id" class="file__item">
        <span class="file__icon">{{ f.mime.startsWith('image/') ? '🖼️' : '📄' }}</span>
        <span class="file__name">{{ f.name }}</span>
        <span class="file__size">{{ fmt(f.size) }}</span>
        <button type="button" class="file__x" aria-label="删除" @click="remove(i)">×</button>
      </li>
      <li v-for="u in uploading" :key="`u${u.id}`" class="file__item is-uploading">
        <span class="spinner" style="width: 18px; height: 18px; border-width: 2px" />
        <span class="file__name">{{ u.name }}</span>
        <span class="file__size">上传中…</span>
      </li>
    </ul>
    <button v-if="files.length + uploading.length < maxCount" type="button" class="file__add" @click="input?.click()">
      <svg viewBox="0 0 24 24" width="22" height="22"><path d="M12 16V4m0 0l-4 4m4-4l4 4M4 16v3a1 1 0 001 1h14a1 1 0 001-1v-3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" /></svg>
      <span>{{ accept ? '选择图片' : '选择文件' }}</span>
      <small>最多 {{ maxCount }} 个，单个 ≤ {{ maxMb }}MB</small>
    </button>
    <input ref="input" type="file" :accept="accept" :multiple="maxCount > 1" hidden @change="onPick" />
    <div v-if="error" class="err" style="margin-top: 6px">{{ error }}</div>
  </div>
</template>

<style scoped>
.file__list {
  margin: 0 0 8px;
  padding: 0;
  list-style: none;
}
.file__item {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 6px;
  padding: 9px 12px;
  border: 1.5px solid var(--line);
  border-radius: var(--radius-sm);
  background: var(--card);
  font-size: 14px;
}
.file__item.is-uploading {
  opacity: 0.75;
}
.file__name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}
.file__size {
  flex-shrink: 0;
  font-size: 12px;
  color: var(--text-3);
}
.file__x {
  width: 26px;
  height: 26px;
  border-radius: 50%;
  color: var(--text-3);
  font-size: 18px;
}
.file__add {
  display: flex;
  width: 100%;
  flex-direction: column;
  align-items: center;
  gap: 4px;
  padding: 18px 12px;
  border: 1.5px dashed var(--line-2);
  border-radius: var(--radius-sm);
  background: var(--card);
  color: var(--c);
  font-size: 15px;
  font-weight: 500;
}
.file__add small {
  font-size: 12px;
  font-weight: 400;
  color: var(--text-3);
}
</style>
