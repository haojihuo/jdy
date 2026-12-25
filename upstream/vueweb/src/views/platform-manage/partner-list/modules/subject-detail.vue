<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElButton,
  ElCard,
  ElDescriptions,
  ElDescriptionsItem,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { ArrowLeft, Refresh, Tickets } from '@element-plus/icons-vue';
import { formatCents, formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  GIFT_ITEM_TYPES,
  GIFT_STATUS,
  MEMBERSHIP_OPS,
  PENALTY_STATUS,
  PartnerStatusTag,
  REVIEW_STATUS,
  SUBJECT_TYPES,
  handlePartnerError,
  membershipStatusMeta,
  metaOf,
} from '@/components/partner';
import { approveOutcome } from '@/components/partner/approve-outcome';
import { approveAdminReview, fetchAdminSubject, rejectAdminReview } from '@/service/api/partner-core';
import MembershipCard from './membership-card.vue';
import MembershipOpDialog from './membership-op-dialog.vue';
import type { OpAction } from './types';

/**
 * 伙伴详情（P1 §9.1「伙伴详情」、12 §7.2、契约 Z5）：
 *   身份（每个身份一张卡 + 平台操作）/ 钱包（类型化钱包余额、应缴、欠款、违约账单）/ 礼包记录 / 操作审计 / 待复核。
 * 「新增违约账单」不在这里建单：跳 E 包的投诉与违约账单页（platform-manage_partner-complaints?partner=&action=penalty），
 * 由那边走双人审核再调 billing 生成 PENALTY 账单。
 */
defineOptions({ name: 'PartnerSubjectDetail' });

const props = defineProps<{ subjectId: number }>();
const emit = defineEmits<{ back: [] }>();

const router = useRouter();
const loading = ref(false);
const loadError = ref('');
const detail = ref<Api.PartnerCore.SubjectDetail | null>(null);
const tab = ref('memberships');

const opVisible = ref(false);
const opMembership = ref<Api.PartnerCore.Membership | null>(null);
const opAction = ref<OpAction | null>(null);
const reviewBusy = ref<number | null>(null);

const subject = computed(() => detail.value?.subject ?? null);
const pendingReviews = computed(() => (detail.value?.reviews ?? []).filter((r) => r.status === 'PENDING'));

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    detail.value = await fetchAdminSubject(props.subjectId);
  } catch (e) {
    loadError.value = '伙伴详情加载失败';
    handlePartnerError(e, '伙伴详情加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

function openOp(m: Api.PartnerCore.Membership, action: OpAction) {
  opMembership.value = m;
  opAction.value = action;
  opVisible.value = true;
}

function goPenalty() {
  router
    .push({
      name: 'platform-manage_partner-complaints' as never,
      query: { partner: String(props.subjectId), action: 'penalty' },
    })
    .catch(() => undefined);
}

function membershipLabel(id: number | null | undefined): string {
  if (!id) return '主体';
  const m = detail.value?.memberships.find((x) => x.id === id);
  return m ? `${m.role_type_name}${m.plan_name ? ` · ${m.plan_name}` : ''}` : `身份 #${id}`;
}

/** 审计动作名：身份操作用中文名，其余原样 */
function actionLabel(action: string): string {
  const review = ({ FLAG_ON: '打上限制标记', DEACTIVATE: '停用', UNFLAG: '解除限制标记', FORCE_EXIT: '强制退出', EXPEL: '清退' } as Record<string, string>)[action];
  if (review) return review;
  const op = (MEMBERSHIP_OPS as Record<string, { label: string }>)[action];
  return op?.label ?? action;
}

async function approve(r: Api.PartnerCore.PendingReview) {
  try {
    await ElMessageBox.confirm(`确认通过「${actionLabel(r.action)}」？通过后立即生效。`, '复核通过', {
      type: 'warning',
      confirmButtonText: '通过',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  reviewBusy.value = r.id;
  try {
    const o = approveOutcome(await approveAdminReview(r.id), '已通过');
    ElMessage({ type: o.type, message: o.text, duration: o.type === 'success' ? 3000 : 6000 });
    await load();
  } catch (e) {
    // DUAL_REVIEW_REQUIRED（发起人自己复核）在这里统一出文案
    handlePartnerError(e, '复核失败');
  } finally {
    reviewBusy.value = null;
  }
}

async function reject(r: Api.PartnerCore.PendingReview) {
  let reason = '';
  try {
    const res = await ElMessageBox.prompt('请填写驳回原因', '驳回复核', {
      confirmButtonText: '驳回',
      cancelButtonText: '取消',
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
    });
    reason = (res as { value: string }).value.trim();
  } catch {
    return;
  }
  reviewBusy.value = r.id;
  try {
    await rejectAdminReview(r.id, reason);
    ElMessage.success('已驳回');
    await load();
  } catch (e) {
    handlePartnerError(e, '驳回失败');
  } finally {
    reviewBusy.value = null;
  }
}
</script>

<template>
  <ElCard class="card-wrapper" shadow="never">
    <div class="page-head">
      <div class="page-head__left">
        <ElButton :icon="ArrowLeft" text @click="emit('back')">返回列表</ElButton>
        <h1 class="page-title">{{ subject?.name ?? '伙伴详情' }}</h1>
        <PartnerStatusTag v-if="subject" kind="subject" :status="subject.status" size="default" />
      </div>
      <div class="page-head__right">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
        <ElButton type="danger" :icon="Tickets" @click="goPenalty">新增违约账单</ElButton>
      </div>
    </div>

    <ElSkeleton v-if="loading && !detail" :rows="6" animated />
    <ElEmpty v-else-if="!detail" :description="loadError || '没有找到该伙伴'">
      <ElButton type="primary" @click="load">重试</ElButton>
    </ElEmpty>

    <template v-else-if="subject">
      <ElDescriptions :column="3" border size="small" class="mb-14px">
        <ElDescriptionsItem label="主体类型">
          {{ SUBJECT_TYPES[subject.subject_type] ?? subject.subject_type }}
        </ElDescriptionsItem>
        <ElDescriptionsItem label="企业 ID">{{ subject.company_id ?? '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="用户 ID">{{ subject.user_id ?? '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="统一社会信用代码">{{ subject.credit_code || '—' }}</ElDescriptionsItem>
        <ElDescriptionsItem label="首次入驻">{{ formatDate(subject.first_joined_at) }}</ElDescriptionsItem>
        <ElDescriptionsItem label="主体 ID">{{ subject.id }}</ElDescriptionsItem>
      </ElDescriptions>

      <ElTabs v-model="tab">
        <ElTabPane :label="`身份（${detail.memberships.length}）`" name="memberships">
          <ElEmpty v-if="!detail.memberships.length" description="没有身份" />
          <MembershipCard
            v-for="m in detail.memberships"
            :key="m.id"
            :membership="m"
            @op="(a: OpAction) => openOp(m, a)"
          />
        </ElTabPane>

        <ElTabPane label="钱包" name="wallets">
          <h4 class="sec-title">类型化钱包</h4>
          <ElTable :data="detail.wallets" border size="small" empty-text="没有类型化钱包">
            <ElTableColumn label="钱包" min-width="140">
              <template #default="{ row }">
                {{ row.name }} <span class="muted">{{ row.code }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="可用" align="right" min-width="120">
              <template #default="{ row }">{{ formatCents(row.available_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="赠送" align="right" min-width="110">
              <template #default="{ row }">{{ formatCents(row.gift_cents ?? 0) }}</template>
            </ElTableColumn>
            <ElTableColumn label="冻结" align="right" min-width="110">
              <template #default="{ row }">{{ formatCents(row.frozen_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="应缴" align="right" min-width="110">
              <template #default="{ row }">
                <span :class="{ 'is-short': (row.required_cents ?? 0) > row.available_cents }">
                  {{ formatCents(row.required_cents ?? 0) }}
                </span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="欠款" align="right" min-width="110">
              <template #default="{ row }">
                <span :class="{ 'is-short': (row.arrears_cents ?? 0) > 0 }">{{ formatCents(row.arrears_cents ?? 0) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="退出冻结至" min-width="110">
              <template #default="{ row }">{{ formatDate(row.hold_until) }}</template>
            </ElTableColumn>
          </ElTable>

          <h4 class="sec-title mt-16px">违约账单</h4>
          <ElTable :data="detail.penalties ?? []" border size="small" empty-text="没有违约账单">
            <ElTableColumn prop="penalty_no" label="账单号" min-width="160" />
            <ElTableColumn label="金额" align="right" min-width="110">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="已冻结 / 待缴" min-width="150">
              <template #default="{ row }">
                {{ formatCents(row.frozen_cents ?? 0) }} / {{ formatCents(row.unpaid_cents ?? 0) }}
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="130">
              <template #default="{ row }">
                <ElTag size="small" :type="metaOf(PENALTY_STATUS, row.status).type">{{ metaOf(PENALTY_STATUS, row.status).label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="原因" min-width="200" show-overflow-tooltip>
              <template #default="{ row }">{{ row.violation_type ? `[${row.violation_type}] ` : '' }}{{ row.reason }}</template>
            </ElTableColumn>
            <ElTableColumn label="申诉截止" width="110">
              <template #default="{ row }">{{ formatDate(row.appeal_until) }}</template>
            </ElTableColumn>
            <ElTableColumn label="发起" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="礼包记录" name="gifts">
          <ElTable :data="detail.gifts" border size="small" empty-text="没有礼包记录">
            <ElTableColumn label="礼包项" min-width="160">
              <template #default="{ row }">
                {{ row.name || row.bundle_item_code }}
                <span class="muted">{{ row.bundle_item_code }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="类型" min-width="150">
              <template #default="{ row }">
                {{ GIFT_ITEM_TYPES[row.item_type as Api.PartnerCore.GiftItemType] ?? row.item_type }}
              </template>
            </ElTableColumn>
            <ElTableColumn label="数量" width="100" align="right">
              <template #default="{ row }">{{ row.amount ?? '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="身份" min-width="150">
              <template #default="{ row }">{{ membershipLabel(row.membership_id) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }">
                <ElTag size="small" :type="metaOf(GIFT_STATUS, row.status).type">{{ metaOf(GIFT_STATUS, row.status).label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="计划发放" width="110">
              <template #default="{ row }">{{ formatDate(row.release_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="发放时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.granted_at) }}</template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane label="操作审计" name="events">
          <ElEmpty v-if="!detail.events.length" description="没有操作记录" />
          <ElTimeline v-else class="audit">
            <ElTimelineItem v-for="ev in detail.events" :key="ev.id" :timestamp="formatDateTime(ev.created_at)" placement="top">
              <div class="audit__line">
                <strong>{{ actionLabel(ev.action) }}</strong>
                <span class="muted">{{ membershipLabel(ev.membership_id) }}</span>
                <template v-if="ev.from_status || ev.to_status">
                  <ElTag size="small" :type="membershipStatusMeta(ev.from_status).type">{{ membershipStatusMeta(ev.from_status).label }}</ElTag>
                  <span>→</span>
                  <ElTag size="small" :type="membershipStatusMeta(ev.to_status).type">{{ membershipStatusMeta(ev.to_status).label }}</ElTag>
                </template>
              </div>
              <div class="audit__meta">
                {{ ev.operator_name || (ev.operator_type === 'SYSTEM' ? '系统' : ev.operator_type === 'FLOW' ? '流程' : ev.operator_id ? `用户 #${ev.operator_id}` : '—') }}
                <template v-if="ev.reason"> · {{ ev.reason }}</template>
              </div>
            </ElTimelineItem>
          </ElTimeline>
        </ElTabPane>

        <ElTabPane name="reviews">
          <template #label>
            待复核
            <ElTag v-if="pendingReviews.length" size="small" type="danger" round class="ml-4px">{{ pendingReviews.length }}</ElTag>
          </template>
          <p class="muted mb-8px">强制退出、清退、解冻、延期、恢复需要双人：发起人不能复核自己发起的操作。</p>
          <ElTable :data="detail.reviews" border size="small" empty-text="没有复核单">
            <ElTableColumn label="操作" min-width="110">
              <template #default="{ row }">
                {{ actionLabel(row.action) }}
                <ElTag v-if="row.payload && row.payload.expel" size="small" type="danger" class="ml-4px">清退</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="身份" min-width="150">
              <template #default="{ row }">{{ membershipLabel(row.membership_id) }}</template>
            </ElTableColumn>
            <ElTableColumn prop="reason" label="原因" min-width="200" show-overflow-tooltip />
            <ElTableColumn label="发起人" width="120">
              <template #default="{ row }">{{ row.initiator_name || (row.initiator_id ? `#${row.initiator_id}` : '—') }}</template>
            </ElTableColumn>
            <ElTableColumn label="发起时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="90">
              <template #default="{ row }">
                <ElTag size="small" :type="metaOf(REVIEW_STATUS, row.status).type">{{ metaOf(REVIEW_STATUS, row.status).label }}</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="复核" width="150" fixed="right">
              <template #default="{ row }">
                <template v-if="row.status === 'PENDING'">
                  <ElButton size="small" type="primary" link :loading="reviewBusy === row.id" @click="approve(row)">通过</ElButton>
                  <ElButton size="small" type="danger" link :disabled="reviewBusy === row.id" @click="reject(row)">驳回</ElButton>
                </template>
                <span v-else class="muted">—</span>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </template>

    <MembershipOpDialog v-model="opVisible" :membership="opMembership" :action="opAction" @done="load" />
  </ElCard>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-head__left,
.page-head__right {
  display: flex;
  align-items: center;
  gap: 10px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.sec-title {
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.is-short {
  font-weight: 600;
  color: var(--el-color-danger);
}

.audit__line {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.audit__meta {
  margin-top: 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
