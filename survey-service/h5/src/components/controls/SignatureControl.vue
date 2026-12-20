<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Question, UploadedFile } from '../../types';

/**
 * 手写签名：白底画板（按 devicePixelRatio 放大保证清晰），pointer 事件 + 二次贝塞尔平滑；
 * 「确认签名」时裁掉空白导出 PNG 上传，值为 [UploadedFile]（与文件题同一套附件机制）。
 * 预览模式 upload 为空 → 只本地展示。
 */
const props = defineProps<{
  q: Question;
  modelValue: UploadedFile[] | undefined;
  upload: ((questionId: string, file: File) => Promise<UploadedFile>) | null;
}>();
const emit = defineEmits<{ (e: 'update:modelValue', v: UploadedFile[] | undefined): void }>();

const canvas = ref<HTMLCanvasElement | null>(null);
const drawing = ref(false);
const dirty = ref(false);
const uploading = ref(false);
const error = ref('');
const signedUrl = ref('');
const editing = ref(!props.modelValue?.length);

let ctx: CanvasRenderingContext2D | null = null;
let points: { x: number; y: number }[] = [];
let bounds = { minX: Infinity, minY: Infinity, maxX: -Infinity, maxY: -Infinity };

function setup() {
  const el = canvas.value;
  if (!el) return;
  const dpr = Math.min(3, window.devicePixelRatio || 1);
  const rect = el.getBoundingClientRect();
  el.width = Math.round(rect.width * dpr);
  el.height = Math.round(rect.height * dpr);
  ctx = el.getContext('2d');
  if (!ctx) return;
  ctx.scale(dpr, dpr);
  ctx.lineCap = 'round';
  ctx.lineJoin = 'round';
  ctx.strokeStyle = '#1b1f2a';
  ctx.lineWidth = 2.6;
  clearPad();
}

function clearPad() {
  if (!ctx || !canvas.value) return;
  ctx.save();
  ctx.setTransform(1, 0, 0, 1, 0, 0);
  ctx.clearRect(0, 0, canvas.value.width, canvas.value.height);
  ctx.restore();
  dirty.value = false;
  bounds = { minX: Infinity, minY: Infinity, maxX: -Infinity, maxY: -Infinity };
}

function pos(e: PointerEvent) {
  const r = canvas.value!.getBoundingClientRect();
  return { x: e.clientX - r.left, y: e.clientY - r.top };
}

function track(p: { x: number; y: number }) {
  bounds.minX = Math.min(bounds.minX, p.x);
  bounds.minY = Math.min(bounds.minY, p.y);
  bounds.maxX = Math.max(bounds.maxX, p.x);
  bounds.maxY = Math.max(bounds.maxY, p.y);
}

function onDown(e: PointerEvent) {
  if (!ctx) return;
  e.preventDefault();
  canvas.value?.setPointerCapture(e.pointerId);
  drawing.value = true;
  const p = pos(e);
  points = [p];
  track(p);
  ctx.beginPath();
  ctx.arc(p.x, p.y, ctx.lineWidth / 2, 0, Math.PI * 2);
  ctx.fillStyle = '#1b1f2a';
  ctx.fill();
}

function onMove(e: PointerEvent) {
  if (!drawing.value || !ctx) return;
  e.preventDefault();
  const p = pos(e);
  points.push(p);
  track(p);
  if (points.length < 3) return;
  const [a, b, c] = points.slice(-3);
  ctx.beginPath();
  ctx.moveTo((a.x + b.x) / 2, (a.y + b.y) / 2);
  ctx.quadraticCurveTo(b.x, b.y, (b.x + c.x) / 2, (b.y + c.y) / 2);
  ctx.stroke();
  dirty.value = true;
}

function onUp() {
  drawing.value = false;
  if (points.length > 0) dirty.value = true;
  points = [];
}

/** 裁到笔迹外接框（四周留白 12px），减小图片体积 */
function exportBlob(): Promise<Blob | null> {
  const el = canvas.value!;
  const dpr = el.width / el.getBoundingClientRect().width;
  const pad = 12;
  const x = Math.max(0, (bounds.minX - pad) * dpr);
  const y = Math.max(0, (bounds.minY - pad) * dpr);
  const w = Math.min(el.width - x, (bounds.maxX - bounds.minX + pad * 2) * dpr);
  const h = Math.min(el.height - y, (bounds.maxY - bounds.minY + pad * 2) * dpr);
  const out = document.createElement('canvas');
  out.width = Math.max(1, Math.round(w));
  out.height = Math.max(1, Math.round(h));
  const octx = out.getContext('2d')!;
  octx.fillStyle = '#fff';
  octx.fillRect(0, 0, out.width, out.height);
  octx.drawImage(el, x, y, w, h, 0, 0, out.width, out.height);
  signedUrl.value = out.toDataURL('image/png');
  return new Promise((resolve) => out.toBlob((b) => resolve(b), 'image/png'));
}

async function confirm() {
  if (!dirty.value || uploading.value) return;
  error.value = '';
  const blob = await exportBlob();
  if (!blob) {
    error.value = '签名导出失败，请重试';
    return;
  }
  if (!props.upload) {
    emit('update:modelValue', [{ file_id: `preview_${Date.now()}`, name: 'signature.png', size: blob.size, mime: 'image/png' }]);
    editing.value = false;
    return;
  }
  uploading.value = true;
  try {
    const up = await props.upload(props.q.id, new File([blob], 'signature.png', { type: 'image/png' }));
    emit('update:modelValue', [up]);
    editing.value = false;
  } catch (e) {
    error.value = (e as Error).message || '上传失败，请重试';
  } finally {
    uploading.value = false;
  }
}

async function resign() {
  emit('update:modelValue', undefined);
  signedUrl.value = '';
  editing.value = true;
  await nextTick();
  setup();
}

watch(editing, async (v) => {
  if (v) {
    await nextTick();
    setup();
  }
});

let resizeTimer: ReturnType<typeof setTimeout> | null = null;
function onResize() {
  if (!editing.value || dirty.value) return;
  if (resizeTimer) clearTimeout(resizeTimer);
  resizeTimer = setTimeout(setup, 150);
}

onMounted(() => {
  if (editing.value) setup();
  window.addEventListener('resize', onResize);
});
onBeforeUnmount(() => window.removeEventListener('resize', onResize));
</script>

<template>
  <div class="sig">
    <template v-if="editing">
      <div class="sig__pad" :class="{ 'is-dirty': dirty }">
        <canvas
          ref="canvas"
          class="sig__canvas"
          @pointerdown="onDown"
          @pointermove="onMove"
          @pointerup="onUp"
          @pointercancel="onUp"
          @pointerleave="onUp"
        />
        <div v-if="!dirty" class="sig__placeholder">
          <svg viewBox="0 0 24 24" width="22" height="22"><path d="M4 20h16M6 16l9.5-9.5a2.1 2.1 0 013 3L9 19H6v-3z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
          <span>{{ q.props?.hint || '请在此区域手写签名' }}</span>
        </div>
        <div class="sig__baseline" />
      </div>
      <div class="sig__actions">
        <button type="button" class="btn btn--plain sig__btn" :disabled="!dirty || uploading" @click="clearPad">清除重写</button>
        <button type="button" class="btn btn--primary sig__btn" :disabled="!dirty || uploading" @click="confirm">
          <span v-if="uploading" class="spinner" style="width: 16px; height: 16px; border-width: 2px; border-top-color: #fff" />
          确认签名
        </button>
      </div>
    </template>
    <div v-else class="sig__done">
      <img v-if="signedUrl" :src="signedUrl" class="sig__img" alt="签名" />
      <div v-else class="sig__ok">
        <svg viewBox="0 0 24 24" width="18" height="18"><path d="M5 12.5l4.5 4.5L19 7.5" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round" /></svg>
        已签名
      </div>
      <button type="button" class="sig__resign" @click="resign">重新签名</button>
    </div>
    <p v-if="error" class="err" style="margin: 8px 0 0">{{ error }}</p>
  </div>
</template>

<style scoped>
.sig__pad {
  position: relative;
  height: 180px;
  border: 1.5px dashed var(--line-2);
  border-radius: var(--radius-sm);
  background: #fff;
  overflow: hidden;
  transition: border-color 0.15s;
}
.sig__pad.is-dirty {
  border-style: solid;
  border-color: var(--c);
}
.sig__canvas {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  touch-action: none;
  cursor: crosshair;
  z-index: 1;
}
.sig__placeholder {
  position: absolute;
  inset: 0;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 6px;
  color: #a3a9b6;
  font-size: 14px;
  pointer-events: none;
}
.sig__baseline {
  position: absolute;
  left: 22px;
  right: 22px;
  bottom: 42px;
  border-bottom: 1px solid #e3e6ee;
  pointer-events: none;
}
.sig__actions {
  display: grid;
  grid-template-columns: 1fr 1.4fr;
  gap: 10px;
  margin-top: 10px;
}
.sig__btn {
  min-height: 42px;
  font-size: 15px;
}
.sig__done {
  display: flex;
  align-items: center;
  gap: 12px;
  padding: 10px 12px;
  border: 1.5px solid var(--c);
  border-radius: var(--radius-sm);
  background: var(--c-soft);
}
.sig__img {
  flex: 1;
  min-width: 0;
  max-height: 90px;
  object-fit: contain;
  object-position: left center;
  border-radius: 6px;
  background: #fff;
}
.sig__ok {
  display: flex;
  flex: 1;
  align-items: center;
  gap: 6px;
  color: var(--c);
  font-weight: 600;
}
.sig__resign {
  flex-shrink: 0;
  padding: 8px 12px;
  border-radius: 999px;
  background: var(--card);
  color: var(--text-2);
  font-size: 13.5px;
}
</style>
