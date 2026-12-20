<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import { ElResult } from 'element-plus';
import { formatTime } from '@/service/api/partner-flow';

/**
 * 企业此刻不用办理时的固定页面：平台审核中、等待（定时 / 到某日期 / 外部事件）、在线签署（一期置灰）、系统处理中。
 * P2 §3.3：review → 「平台审核中，预计 X 个工作日」；wait → 倒计时 / 「等待 XX 完成」；esign → 即将开通。
 */
defineOptions({ name: 'PartnerNodeWaiting' });

const props = defineProps<{ page: Api.PartnerFlow.NodePage | null; brief?: Api.PartnerFlow.NodeRunBrief | null; status?: string }>();

const type = computed(() => props.page?.type ?? props.brief?.node_type);
const name = computed(() => props.page?.name ?? props.brief?.name ?? '');
const dueAt = computed(() => props.page?.due_at ?? props.brief?.due_at ?? props.page?.config?.until ?? null);

const now = ref(Date.now());
const timer = setInterval(() => {
  now.value = Date.now();
}, 30_000);
onBeforeUnmount(() => clearInterval(timer));

const countdown = computed(() => {
  if (!dueAt.value) return '';
  const ms = new Date(dueAt.value).getTime() - now.value;
  if (!Number.isFinite(ms) || ms <= 0) return '';
  const h = Math.floor(ms / 3_600_000);
  const d = Math.floor(h / 24);
  return d > 0 ? `约 ${d} 天 ${h % 24} 小时` : `约 ${h} 小时 ${Math.floor((ms % 3_600_000) / 60_000)} 分钟`;
});

const view = computed(() => {
  if (props.status === 'suspended') return { icon: 'warning' as const, title: '申请已被平台挂起', sub: '平台正在处理，恢复后会继续办理。如有疑问请联系平台客服。' };
  switch (type.value) {
    case 'review': {
      const sla = props.page?.config?.sla_hours;
      const days = sla ? Math.max(1, Math.ceil(sla / 24)) : null;
      return {
        icon: 'info' as const,
        title: `${name.value || '平台审核'}：审核中`,
        sub: days ? `预计 ${days} 个工作日内完成，结果会通过站内信通知。` : '平台正在审核，结果会通过站内信通知。',
      };
    }
    case 'wait': {
      const text = props.page?.config?.wait_text;
      return {
        icon: 'info' as const,
        title: text || `${name.value || '等待'}中`,
        sub: countdown.value ? `预计还需 ${countdown.value}（到 ${formatTime(dueAt.value)}）` : '条件满足后流程会自动继续。',
      };
    }
    case 'esign':
      return { icon: 'info' as const, title: '在线签署即将开通', sub: '当前请按平台指引线下签署，平台会代为处理。' };
    default:
      return { icon: 'info' as const, title: `${name.value || '系统'}处理中`, sub: '请稍候，页面会自动刷新。' };
  }
});
</script>

<template>
  <ElResult :icon="view.icon" :title="view.title" :sub-title="view.sub" class="pnw" />
</template>

<style scoped>
.pnw {
  padding: 24px 0;
}
</style>
