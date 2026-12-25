<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElButton, ElResult, ElTag } from 'element-plus';
import { ensurePartnerMenu } from '@/components/partner/use-partner-entry';
import { INSTANCE_STATUS, PURPOSES, formatTime } from '@/service/api/partner-flow';

/**
 * 结束页（P2 §3.3 end_pass / end_reject）：通过 → 成功 + 权益清单 + 下一步引导；驳回 → 原因 + 何时可再申请；
 * 撤回、终止、过期也走这里，只是文案不同。
 */
defineOptions({ name: 'PartnerNodeResult' });

const props = defineProps<{ detail: Api.PartnerFlow.ApplicationDetail; page?: Api.PartnerFlow.NodePage | null }>();
const emit = defineEmits<{ reapply: [] }>();

const router = useRouter();

const passed = computed(() => props.detail.status === 'approved');
const purposeText = computed(() => PURPOSES[props.detail.purpose]?.label ?? '申请');

const view = computed(() => {
  const d = props.detail;
  const text = props.page?.config?.message || props.page?.config?.end_text || d.end_text || '';
  switch (d.status) {
    case 'approved':
      return { icon: 'success' as const, title: `${purposeText.value}成功`, sub: text || `${d.role_name ?? ''}${d.tier_name ? ` · ${d.tier_name}` : ''} 已生效` };
    case 'rejected':
      return {
        icon: 'error' as const,
        title: `${purposeText.value}未通过`,
        sub: [d.reject_comment ? `原因：${d.reject_comment}` : text || d.end_reason || '', d.reapply_at ? `${formatTime(d.reapply_at)} 以后可以再申请` : ''].filter(Boolean).join('；'),
      };
    default:
      return { icon: 'info' as const, title: `申请${INSTANCE_STATUS[d.status]?.label ?? d.status}`, sub: d.end_reason || text || '' };
  }
});

const benefits = computed(() => props.page?.config?.benefits ?? []);
const nextSteps = computed(() => props.page?.config?.next_steps ?? []);

async function go(route?: string | null) {
  if (!route) return;
  // 刚通过时手里的菜单可能还是旧的，先补拉，否则进伙伴中心是 403
  if (/^\/?partner-center/.test(route) && !(await ensurePartnerMenu())) return;
  if (route.startsWith('/')) router.push(route);
  else if (router.hasRoute(route)) router.push({ name: route as never });
}
</script>

<template>
  <ElResult :icon="view.icon" :title="view.title" :sub-title="view.sub">
    <template #extra>
      <div v-if="passed && benefits.length" class="pnr-benefits">
        <ElTag v-for="b in benefits" :key="b" type="success" effect="plain">{{ b }}</ElTag>
      </div>
      <div class="pnr-actions">
        <template v-if="passed">
          <ElButton v-for="s in nextSteps" :key="s.text" @click="go(s.route)">{{ s.text }}</ElButton>
          <ElButton v-if="router.hasRoute('partner-center_overview')" type="primary" @click="go('partner-center_overview')">进入合作伙伴中心</ElButton>
        </template>
        <ElButton v-else-if="detail.status !== 'terminated'" type="primary" plain @click="emit('reapply')">返回角色列表</ElButton>
      </div>
    </template>
  </ElResult>
</template>

<style scoped>
.pnr-benefits {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 6px;
  margin-bottom: 12px;
}

.pnr-actions {
  display: flex;
  justify-content: center;
  gap: 8px;
}
</style>
