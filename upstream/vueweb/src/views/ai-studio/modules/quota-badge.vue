<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElTag, ElTooltip } from 'element-plus';
import { AI_QUOTA_CHANGED, fetchAiQuota, formatPoints } from '@/service/api/ai-quota';
import type { AiQuotaSummary } from '@/service/api/ai-quota';
import { useSubscriptionStore } from '@/store/modules/subscription';

/**
 * 「本月 AI 额度 1,250 / 5,000 点」徽章。
 *
 * 工作台顶栏和问数侧栏共用。80% 变橙、用完变红、不限额显示「不限」；套餐里没有 AI（额度 0）也显示出来，
 * 让用户在动手前就知道，而不是点了生成才看到 403。点击跳套餐中心。
 * 数据来源 GET /api/v1/ai-generator/quota；写请求成功 / 被拒后 ai-quota.ts 广播事件，这里刷新；兜底 60 s 轮询。
 */
// 根节点是 ElTooltip（渲染成片段），class / style 透传到标签本身
defineOptions({ name: 'AiQuotaBadge', inheritAttrs: false });

// live：生成 / 修改进行中（工作台 busy）时每 8 秒刷新一次，扣点随进度跟上（E05 P2-6）；平时 60 s 兜底
const props = withDefaults(defineProps<{ compact?: boolean; live?: boolean }>(), { compact: false, live: false });

const router = useRouter();
const quota = ref<AiQuotaSummary | null>(null);
const failed = ref(false);
let timer: ReturnType<typeof setInterval> | null = null;
let inflight: Promise<void> | null = null;

async function refresh() {
  if (inflight) return inflight;
  inflight = fetchAiQuota()
    .then((q) => {
      quota.value = q;
      failed.value = false;
    })
    .catch(() => {
      failed.value = true;
    })
    .finally(() => {
      inflight = null;
    });
  return inflight;
}

const onChanged = () => {
  // 账本写入与接口返回有先后，稍等再取，避免拿到旧值
  window.setTimeout(refresh, 800);
};

function startTimer() {
  if (timer) clearInterval(timer);
  timer = setInterval(refresh, props.live ? 8 * 1000 : 60 * 1000);
}

onMounted(() => {
  refresh();
  window.addEventListener(AI_QUOTA_CHANGED, onChanged);
  startTimer();
});

watch(
  () => props.live,
  (live, was) => {
    startTimer();
    // 刚跑完：再取一次最终值
    if (!live && was) onChanged();
  },
);

onBeforeUnmount(() => {
  window.removeEventListener(AI_QUOTA_CHANGED, onChanged);
  if (timer) clearInterval(timer);
});

const visible = computed(() => quota.value !== null && !failed.value);

// 复核 R3-08：平台企业不适用套餐，套餐中心对它们没有内容，角标只显示用量、不再当入口
const isPlatformCompany = computed(() => Boolean(useSubscriptionStore().snapshot.is_platform));

const tagType = computed<'info' | 'success' | 'warning' | 'danger'>(() => {
  const q = quota.value;
  if (!q) return 'info';
  if (q.points_mode && !q.unlimited) {
    // FXQ：点数模式按点数钱包上色
    if (q.exhausted) return 'danger';
    return q.warn ? 'warning' : 'success';
  }
  if (q.unlimited || !q.enforced) return 'info';
  if (!q.in_plan || q.exhausted) return 'danger';
  if (q.warn) return 'warning';
  return 'success';
});

const label = computed(() => {
  const q = quota.value;
  if (!q) return '';
  // FXQ：点数模式显示「现在可用」，和费用中心「点数」页同一个数
  if (q.points_mode) {
    if (q.unlimited) return props.compact ? 'AI 点数 不限' : 'AI 点数 · 不限';
    const n = formatPoints(q.available ?? 0);
    return props.compact ? `可用 ${n} 点` : `AI 点数 可用 ${n} 点`;
  }
  if (q.unlimited || !q.enforced) return props.compact ? 'AI 额度 不限' : `本月 AI 已用 ${formatPoints(q.used)} 点 · 不限额`;
  if (!q.in_plan) return '套餐不含 AI';
  const body = `${formatPoints(q.used)} / ${formatPoints(q.limit)} 点`;
  return props.compact ? body : `本月算力点 ${body}`; // jdy2-billing: E badge label
});

const tip = computed(() => {
  const q = quota.value;
  if (!q) return '';
  const lines: string[] = [];
  if (q.points_mode) {
    // FXQ：点数模式按动作扣点（开工先冻结，做成结算，失败全退），不再讲 token 折算
    if (q.unlimited) {
      lines.push('当前企业 AI 点数不限。');
    } else {
      lines.push(`现在可用 ${formatPoints(q.available ?? 0)} 点。`);
      lines.push(
        `本月套餐赠送还剩 ${formatPoints(q.plan_left ?? 0)} 点${q.resets_at_label ? `（${q.resets_at_label}重新送满）` : ''}，买的点还剩 ${formatPoints(q.pack_left ?? 0)} 点。`,
      );
      if ((q.held ?? 0) > 0) lines.push(`冻结中 ${formatPoints(q.held ?? 0)} 点：做完按实际结算，没做成全退。`);
      if (q.exhausted) lines.push('点数用完了：买点数或升级套餐后就能接着用。');
    }
    lines.push(`按动作扣点（问一个问题、改一处、搭一套系统各有价），开工前先冻结。${isPlatformCompany.value ? '' : '点击查看费用中心。'}`);
    return lines.join('\n');
  }
  if (q.unlimited || !q.enforced) {
    lines.push(q.unlimited ? '当前企业 AI 额度不限。' : '当前未启用额度限制。');
  } else if (!q.in_plan) {
    lines.push('当前套餐不包含 AI 能力，升级套餐后即可使用 AI 生成 / 问数 / 报告。');
  } else {
    lines.push(`本月已用 ${formatPoints(q.used)} 点，上限 ${formatPoints(q.limit)} 点（${q.percent}%），${q.resets_at_label}重置。`);
  }
  const scenes = Object.entries(q.scenes ?? {}).filter(([, v]) => (v ?? 0) > 0);
  if (scenes.length) {
    lines.push(
      scenes.map(([k, v]) => `${q.scene_labels?.[k] ?? k} ${formatPoints(v ?? 0)} 点`).join(' · '),
    );
  }
  lines.push(`1 点 ≈ ${q.tokens_per_point.toLocaleString('zh-CN')} token（推理模型加权）。${isPlatformCompany.value ? '' : '点击查看费用中心。' /* jdy2-billing: E badge tip */}`);
  return lines.join('\n');
});


function goPlanCenter() {
  if (isPlatformCompany.value) return;
  router.push({ name: 'plan-center' as never }).catch(() => undefined);
}

defineExpose({ refresh });
</script>

<template>
  <ElTooltip v-if="visible" placement="bottom">
    <template #content>
      <div class="ai-quota-badge__tip">{{ tip }}</div>
    </template>
    <ElTag
      v-bind="$attrs"
      size="small"
      effect="plain"
      round
      :type="tagType"
      class="ai-quota-badge whitespace-nowrap"
      :class="{ 'cursor-pointer': !isPlatformCompany }"
      @click="goPlanCenter"
    >
      {{ label }}
    </ElTag>
  </ElTooltip>
</template>

<style scoped>
.ai-quota-badge {
  user-select: none;
}

.ai-quota-badge__tip {
  max-width: 320px;
  white-space: pre-line;
  line-height: 1.6;
}
</style>
