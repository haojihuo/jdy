<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';
import QRCode from 'qrcode';
import { ElButton, ElDialog, ElInput, ElMessage } from 'element-plus';
import type { DistLink } from '@/service/api/distribution';
import { safeLink } from '@/service/api/distribution';
import { absoluteLink, posterLines } from './distribution-view';

/**
 * Q5：分销链接与海报。链接带 dist=<code>（Q4 生成、签名与归因在服务端）；海报 = 本地 canvas 画（商品名 + 卖家 + 价格 + 二维码），
 * 不上传、不调外部服务；下载 PNG。
 */
defineOptions({ name: 'DistributionPosterDialog' });

const props = defineProps<{ link: DistLink | null; seller?: string; priceText?: string }>();
const visible = defineModel<boolean>({ required: true });

const canvas = ref<HTMLCanvasElement | null>(null);
const url = ref('');
const qr = ref('');

async function draw(): Promise<void> {
  const l = props.link;
  url.value = l ? absoluteLink(safeLink(l.url), window.location.origin) : '';
  qr.value = '';
  if (!l || !url.value) return;
  qr.value = await QRCode.toDataURL(url.value, { width: 280, margin: 1, errorCorrectionLevel: 'M' });
  await nextTick();
  const c = canvas.value;
  const ctx = c?.getContext('2d');
  if (!c || !ctx) return;
  const W = 600;
  const H = 900;
  c.width = W;
  c.height = H;
  const g = ctx.createLinearGradient(0, 0, 0, H);
  g.addColorStop(0, '#1F5FBF');
  g.addColorStop(1, '#0E3A7A');
  ctx.fillStyle = g;
  ctx.fillRect(0, 0, W, H);
  ctx.fillStyle = '#ffffff';
  ctx.fillRect(40, 140, W - 80, H - 200);
  ctx.fillStyle = '#ffffff';
  ctx.font = 'bold 30px sans-serif';
  ctx.fillText('津点云 · 应用市场', 40, 90);
  ctx.fillStyle = '#1f2937';
  ctx.font = 'bold 34px sans-serif';
  const lines = posterLines(l.product_title, 14);
  lines.forEach((t, i) => ctx.fillText(t, 70, 210 + i * 46));
  const y = 210 + lines.length * 46;
  ctx.font = '22px sans-serif';
  ctx.fillStyle = '#6b7280';
  if (props.seller) ctx.fillText(`推荐人：${props.seller.slice(0, 20)}`, 70, y + 10);
  if (props.priceText) {
    ctx.fillStyle = '#dc2626';
    ctx.font = 'bold 30px sans-serif';
    ctx.fillText(props.priceText, 70, y + 60);
  }
  const img = new Image();
  img.src = qr.value;
  await new Promise<void>((resolve) => {
    img.onload = () => resolve();
    img.onerror = () => resolve();
  });
  ctx.drawImage(img, (W - 280) / 2, H - 400, 280, 280);
  ctx.fillStyle = '#6b7280';
  ctx.font = '20px sans-serif';
  ctx.textAlign = 'center';
  ctx.fillText('扫码查看并下单', W / 2, H - 90);
  ctx.textAlign = 'left';
}

watch(
  () => [visible.value, props.link?.id] as const,
  ([open]) => {
    if (open) draw();
  },
);

async function copy(): Promise<void> {
  try {
    await navigator.clipboard.writeText(url.value);
    ElMessage.success('链接已复制');
  } catch {
    ElMessage.warning('复制失败，请手动选中复制');
  }
}

function download(): void {
  const c = canvas.value;
  if (!c || !props.link) return;
  const a = document.createElement('a');
  a.href = c.toDataURL('image/png');
  a.download = `分销海报-${props.link.code || 'link'}.png`;
  a.click();
}
</script>

<template>
  <ElDialog v-model="visible" title="分销链接与海报" width="560px" destroy-on-close>
    <div v-if="link" class="pd">
      <p class="pd-tip">买家 30 天内经这个链接下单（最后一次点击为准），佣金按下单时的比例从卖家收入里扣给你；自己买自己卖的商品不计佣金。</p>
      <ElInput :model-value="url" readonly>
        <template #append>
          <ElButton @click="copy">复制</ElButton>
        </template>
      </ElInput>
      <div v-if="!url" class="pd-empty">链接地址不可用，请刷新后重试</div>
      <canvas v-show="url" ref="canvas" class="pd-canvas" />
    </div>
    <template #footer>
      <ElButton @click="visible = false">关闭</ElButton>
      <ElButton type="primary" :disabled="!url" @click="download">下载海报</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.pd {
  display: flex;
  flex-direction: column;
  gap: 10px;
  align-items: center;
}
.pd-tip {
  margin: 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
  line-height: 18px;
}
.pd-canvas {
  width: 300px;
  height: 450px;
  border-radius: 6px;
  box-shadow: 0 2px 10px rgba(0, 0, 0, 0.12);
}
.pd-empty {
  color: var(--el-color-danger);
  font-size: 12px;
}
</style>
