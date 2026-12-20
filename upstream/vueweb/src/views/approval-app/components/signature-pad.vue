<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue';

defineOptions({ name: 'ApprovalSignaturePad' });

const props = withDefaults(defineProps<{ height?: number }>(), { height: 160 });

/** 导出时四周留的透明边，免得笔画贴着图片边缘 */
const TRIM_PADDING = 8;
const STROKE_WIDTH = 2.5;
const STROKE_COLOR = '#1f1f1f';

const canvasRef = ref<HTMLCanvasElement | null>(null);
const empty = ref(true);

let drawing = false;
let last: { x: number; y: number } | null = null;
let observer: ResizeObserver | null = null;

function context(): CanvasRenderingContext2D | null {
  return canvasRef.value?.getContext('2d') ?? null;
}

/** 画布的像素尺寸跟着显示尺寸和屏幕倍率走，否则高分屏上笔画发虚；改尺寸会清空画布 */
function fitSize(): void {
  const canvas = canvasRef.value;
  if (!canvas) return;
  const ratio = window.devicePixelRatio || 1;
  const width = Math.round(canvas.clientWidth * ratio);
  const height = Math.round(props.height * ratio);
  if (width === 0 || (canvas.width === width && canvas.height === height)) return;

  canvas.width = width;
  canvas.height = height;
  const ctx = context();
  if (ctx) {
    ctx.scale(ratio, ratio);
    ctx.lineWidth = STROKE_WIDTH;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    ctx.strokeStyle = STROKE_COLOR;
  }
  empty.value = true;
}

function pointOf(e: PointerEvent): { x: number; y: number } {
  const rect = canvasRef.value!.getBoundingClientRect();
  return { x: e.clientX - rect.left, y: e.clientY - rect.top };
}

function onPointerDown(e: PointerEvent): void {
  const ctx = context();
  if (!ctx) return;
  fitSize();
  canvasRef.value!.setPointerCapture(e.pointerId);
  drawing = true;
  last = pointOf(e);
  // 只点一下也要留下一个点，不然「签了个点」会被当成没签
  ctx.beginPath();
  ctx.arc(last.x, last.y, STROKE_WIDTH / 2, 0, Math.PI * 2);
  ctx.fillStyle = STROKE_COLOR;
  ctx.fill();
  empty.value = false;
}

function onPointerMove(e: PointerEvent): void {
  const ctx = context();
  if (!drawing || !ctx || !last) return;
  const point = pointOf(e);
  ctx.beginPath();
  ctx.moveTo(last.x, last.y);
  ctx.lineTo(point.x, point.y);
  ctx.stroke();
  last = point;
}

function onPointerUp(e: PointerEvent): void {
  drawing = false;
  last = null;
  if (canvasRef.value?.hasPointerCapture(e.pointerId)) {
    canvasRef.value.releasePointerCapture(e.pointerId);
  }
}

function clear(): void {
  const canvas = canvasRef.value;
  const ctx = context();
  if (canvas && ctx) {
    ctx.save();
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.restore();
  }
  empty.value = true;
}

/** 有笔画的最小矩形；全透明时返回 null */
function inkBounds(
  canvas: HTMLCanvasElement,
): { x: number; y: number; w: number; h: number } | null {
  const { data, width, height } = canvas
    .getContext('2d')!
    .getImageData(0, 0, canvas.width, canvas.height);
  let minX = width;
  let minY = height;
  let maxX = -1;
  let maxY = -1;
  for (let y = 0; y < height; y += 1) {
    for (let x = 0; x < width; x += 1) {
      if (data[(y * width + x) * 4 + 3] > 0) {
        if (x < minX) minX = x;
        if (x > maxX) maxX = x;
        if (y < minY) minY = y;
        if (y > maxY) maxY = y;
      }
    }
  }
  if (maxX < 0) return null;

  const x = Math.max(0, minX - TRIM_PADDING);
  const y = Math.max(0, minY - TRIM_PADDING);
  return {
    x,
    y,
    w: Math.min(width, maxX + TRIM_PADDING + 1) - x,
    h: Math.min(height, maxY + TRIM_PADDING + 1) - y,
  };
}

/** 裁掉四周空白后导出透明底 PNG；没签时返回 null */
async function toFile(): Promise<File | null> {
  const canvas = canvasRef.value;
  if (!canvas || empty.value) return null;
  const box = inkBounds(canvas);
  if (!box) return null;

  const out = document.createElement('canvas');
  out.width = box.w;
  out.height = box.h;
  out.getContext('2d')!.drawImage(canvas, box.x, box.y, box.w, box.h, 0, 0, box.w, box.h);

  const blob = await new Promise<Blob | null>((resolve) => {
    out.toBlob(resolve, 'image/png');
  });
  return blob ? new File([blob], 'signature.png', { type: 'image/png' }) : null;
}

onMounted(() => {
  fitSize();
  if (canvasRef.value && typeof ResizeObserver !== 'undefined') {
    observer = new ResizeObserver(() => fitSize());
    observer.observe(canvasRef.value);
  }
});

onBeforeUnmount(() => observer?.disconnect());

defineExpose({ clear, toFile, isEmpty: () => empty.value });
</script>

<template>
  <div class="signature-pad">
    <canvas
      ref="canvasRef"
      class="signature-pad__canvas"
      :style="{ height: `${height}px` }"
      @pointerdown.prevent="onPointerDown"
      @pointermove.prevent="onPointerMove"
      @pointerup="onPointerUp"
      @pointercancel="onPointerUp"
    />
    <span v-if="empty" class="signature-pad__placeholder">请在此处手写签名</span>
    <ElButton class="signature-pad__clear" link type="primary" :disabled="empty" @click="clear">
      清除
    </ElButton>
  </div>
</template>

<style scoped lang="scss">
.signature-pad {
  position: relative;
  border: 1px dashed var(--el-border-color);
  border-radius: 4px;
  background: var(--el-fill-color-lighter);

  &__canvas {
    display: block;
    width: 100%;
    cursor: crosshair;
    touch-action: none;
  }

  &__placeholder {
    position: absolute;
    inset: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 13px;
    color: var(--el-text-color-placeholder);
    pointer-events: none;
  }

  &__clear {
    position: absolute;
    right: 8px;
    bottom: 6px;
  }
}
</style>
