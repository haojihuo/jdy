<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElButton, ElDescriptions, ElDescriptionsItem, ElProgress, ElTag, ElTooltip } from 'element-plus';
import {
  ACTIVITY,
  CERT_STATUS,
  COMPANY_STATUS,
  DASH,
  LEVEL3,
  POTENTIAL,
  SUB_STATUS,
  cycleText,
  daysLeftText,
  formatCents,
  formatDate,
  formatMb,
  formatNum,
  formatTime,
  healthLevel,
  labelOf,
  partsList,
  riskReasonText,
  sectionData,
  sourceText,
  tagType,
} from '../customer-center-utils';
import SectionBlock from './section-block.vue';
import TagEditor from './tag-editor.vue';
import HealthTrend from './health-trend.vue';

/**
 * 概况页签（C0 §4.5 overview：snapshot / company / activity / billing 四个区块；A2 的「跟进与标签」并在这里：
 * 快照里的手工标签与 company 的跟进人）。数据由详情页统一取（页头也要用）。
 * X3：可以改标签（L1，custops 审计）；健康分区块加五个子分与规则版本、健康分日趋势（cs_health_daily）。「刷新快照」在详情页头。
 */
defineOptions({ name: 'CustomerCenterTabOverview' });

const props = defineProps<{ env: Api.CustomerCenter.TabEnvelope; companyId: number }>();
const emit = defineEmits<{ jump: [tab: Api.CustomerCenter.TabKey]; 'tags-changed': [tags: Api.CustomerCenter.Tag[]] }>();

const tagOpen = ref(false);
const healthTrend = computed(() => sectionData<Api.CustomerCenter.HealthTrend>(props.env, 'health_trend')?.items ?? null);

const snap = computed(() => sectionData<Api.CustomerCenter.CustomerRow>(props.env, 'snapshot'));
const company = computed(() => sectionData<Api.CustomerCenter.CompanyMaster>(props.env, 'company'));
const activity = computed(() => sectionData<Api.CustomerCenter.PartnerInventory>(props.env, 'activity'));
const billing = computed(() => sectionData<Api.CustomerCenter.BillingStats>(props.env, 'billing'));

const trend = computed(() => activity.value?.active_trend_30d ?? []);
const trendMax = computed(() => Math.max(1, ...trend.value.map((t) => t.users)));

const counters = computed(() => {
  const s = snap.value;
  return [
    { label: '成员(30天活跃/总)', value: `${formatNum(s?.members_active_30d)} / ${formatNum(s?.members_total)}`, tab: 'members' as const },
    { label: '30天活跃天数', value: formatNum(s?.active_days_30d), tab: 'partner' as const },
    { label: '系统', value: formatNum(s?.systems), tab: 'build' as const },
    { label: '表单', value: formatNum(s?.forms_total), tab: 'build' as const },
    { label: '记录', value: formatNum(s?.records_total), tab: 'storage' as const },
    { label: 'AI 点(本月)', value: formatNum(s?.ai_points_month), tab: 'ai' as const },
    { label: '存储', value: formatMb(s?.storage_mb), tab: 'storage' as const },
    { label: '有效授权', value: formatNum(s?.licenses_active), tab: 'apps' as const },
    { label: '未结投诉', value: formatNum(s?.complaints_open), tab: 'tickets' as const },
  ];
});

const COLORS = { green: '#3fae63', yellow: '#e6a23c', red: '#f56c6c', gray: '#c0c4cc' } as const;
const healthColor = computed(() => COLORS[healthLevel(snap.value?.health_score, snap.value?.health_color)]);
const activityColor = computed(() => COLORS[healthLevel(snap.value?.activity_score)]);
const followers = computed(() => company.value?.follower_names ?? snap.value?.follower_names ?? []);
const parts = computed(() => partsList(snap.value?.score_parts));
</script>

<template>
  <div class="cc-overview">
    <template v-if="snap">
      <ElAlert
        v-for="r in snap.risk_reasons"
        :key="r"
        :type="r === 'overage' || r === 'complaint_high' ? 'error' : 'warning'"
        :title="riskReasonText(r)"
        show-icon
        :closable="false"
        class="mb-8px"
      />
      <ElAlert
        v-if="snap.data_gaps && snap.data_gaps.length"
        type="info"
        show-icon
        :closable="false"
        class="mb-8px"
        :title="`快照里这几项当次没取到：${snap.data_gaps.join('、')}（显示「—」）`"
      />
    </template>

    <div class="cc-grid-2">
      <SectionBlock title="企业名片" :env="env" section-key="company">
        <ElDescriptions v-if="company" :column="2" border size="small">
          <ElDescriptionsItem label="企业">{{ company.name }}（ID {{ company.id }}<template v-if="company.code"> · {{ company.code }}</template>）</ElDescriptionsItem>
          <ElDescriptionsItem label="状态">
            <ElTag size="small" :type="labelOf(COMPANY_STATUS, company.status).type">{{ labelOf(COMPANY_STATUS, company.status).text }}</ElTag>
            <ElTag size="small" class="ml-4px" :type="labelOf(CERT_STATUS, company.cert_status).type" effect="plain">
              {{ labelOf(CERT_STATUS, company.cert_status).text }}
            </ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="注册时间">{{ formatTime(company.registered_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="行业 / 地区">{{ company.industry || DASH }} / {{ company.region || DASH }}</ElDescriptionsItem>
          <ElDescriptionsItem label="来源">
            {{ sourceText(snap?.source) }}<span v-if="snap?.subject_name" class="cc-muted">（{{ snap.subject_name }}）</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="跟进人">{{ followers.length ? followers.join('、') : DASH }}</ElDescriptionsItem>
          <ElDescriptionsItem label="标签" :span="2">
            <div class="cc-tags">
              <ElTag v-for="t in snap?.tags ?? []" :key="t.id" size="small" :type="tagType(t.color)">{{ t.name }}</ElTag>
              <span v-if="!snap?.tags?.length" class="cc-muted">{{ DASH }}</span>
              <ElButton v-if="snap" link type="primary" size="small" @click="tagOpen = true">改标签</ElButton>
            </div>
          </ElDescriptionsItem>
        </ElDescriptions>
      </SectionBlock>

      <SectionBlock title="版本与钱包" :env="env" section-key="billing">
        <ElDescriptions v-if="billing" :column="2" border size="small">
          <ElDescriptionsItem label="版本">
            {{ billing.edition_name || billing.edition_code || DASH }}
            <span class="cc-muted">· {{ cycleText(billing.cycle) }} · {{ billing.is_paid ? '付费' : '未付费' }}</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="订阅">
            <ElTag size="small" :type="labelOf(SUB_STATUS, billing.sub_status).type">{{ labelOf(SUB_STATUS, billing.sub_status).text }}</ElTag>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="到期">
            {{ billing.expires_at ? formatDate(billing.expires_at) : '永不过期' }}
            <span v-if="snap" class="cc-muted">（{{ daysLeftText(snap.days_left, billing.expires_at) }}）</span>
          </ElDescriptionsItem>
          <ElDescriptionsItem label="宽限至">{{ formatDate(billing.grace_ends_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="现金 / 赠送金">{{ formatCents(billing.wallet_cash_cents) }} / {{ formatCents(billing.wallet_gift_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="待结超额">{{ formatCents(billing.overage_pending_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="近 12 月实付">{{ formatCents(billing.paid_12m_cents) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="配额最高占用">{{ billing.quota_max_ratio === null || billing.quota_max_ratio === undefined ? DASH : `${Math.round(billing.quota_max_ratio * 100)}%` }}</ElDescriptionsItem>
        </ElDescriptions>
      </SectionBlock>
    </div>

    <SectionBlock title="健康分与画像" :env="env" section-key="snapshot">
      <div v-if="snap" class="cc-health-box">
        <ElProgress type="dashboard" :percentage="Math.max(0, Math.min(100, Number(snap.health_score ?? 0)))" :color="healthColor" :width="110">
          <template #default>
            <div class="cc-health-score">{{ snap.health_score ?? DASH }}</div>
            <div class="cc-muted">健康分</div>
          </template>
        </ElProgress>
        <ElProgress type="dashboard" :percentage="Math.max(0, Math.min(100, Number(snap.activity_score ?? 0)))" :color="activityColor" :width="110">
          <template #default>
            <div class="cc-health-score">{{ snap.activity_score ?? DASH }}</div>
            <div class="cc-muted">活跃分 A</div>
          </template>
        </ElProgress>
        <div class="cc-levels">
          <div>活跃度 <ElTag size="small" :type="labelOf(ACTIVITY, snap.activity).type">{{ labelOf(ACTIVITY, snap.activity).text }}</ElTag></div>
          <div>流失风险 <ElTag size="small" :type="labelOf(LEVEL3, snap.risk).type">{{ labelOf(LEVEL3, snap.risk).text }}</ElTag></div>
          <div>付费潜力 <ElTag size="small" :type="labelOf(POTENTIAL, snap.potential).type">{{ labelOf(POTENTIAL, snap.potential).text }}</ElTag></div>
          <div v-if="snap.health_color === 'gray'" class="cc-muted">活跃数据不足，健康分仅供参考</div>
          <div class="cc-muted">快照时间 {{ formatTime(snap.snapshot_at) }} · 评分规则 v{{ snap.rules_version ?? 1 }}</div>
        </div>
        <div class="cc-parts">
          <div v-for="p in parts" :key="p.key" class="cc-part">
            <ElTooltip :content="p.hint" placement="top">
              <span class="cc-part__label">{{ p.label }} {{ p.key }}</span>
            </ElTooltip>
            <ElProgress :percentage="p.value ?? 0" :stroke-width="8" :show-text="false" :color="p.value === null ? COLORS.gray : COLORS[healthLevel(p.value)]" />
            <span class="cc-part__value">{{ p.value ?? DASH }}</span>
          </div>
        </div>
      </div>
    </SectionBlock>

    <SectionBlock title="健康分趋势" :env="env" section-key="health_trend">
      <HealthTrend :company-id="companyId" :initial="healthTrend" />
    </SectionBlock>

    <div class="cc-section-title">关键计数</div>
    <div class="cc-cards">
      <div v-for="c in counters" :key="c.label" class="cc-card is-clickable" @click="emit('jump', c.tab)">
        <div class="cc-stat-label">{{ c.label }}</div>
        <div class="cc-stat-value">{{ c.value }}</div>
      </div>
    </div>

    <SectionBlock title="近 30 天活跃趋势（每日活跃成员数）" :env="env" section-key="activity">
      <div v-if="trend.length" class="cc-trend">
        <ElTooltip v-for="t in trend" :key="t.day" :content="`${t.day}：${t.users} 人`" placement="top">
          <div class="cc-trend-bar" :style="{ height: `${Math.max(2, (t.users / trendMax) * 100)}%` }" />
        </ElTooltip>
      </div>
      <div v-else class="cc-muted">暂无活跃数据</div>
    </SectionBlock>

    <TagEditor v-if="snap" v-model="tagOpen" :company-id="companyId" :current="snap.tags ?? []" @saved="(tags) => emit('tags-changed', tags)" />
  </div>
</template>

<style scoped lang="scss">
.cc-health-box {
  display: flex;
  align-items: center;
  gap: 24px;
}

.cc-health-score {
  font-size: 26px;
  font-weight: 700;
}

.cc-levels {
  display: flex;
  flex-direction: column;
  gap: 8px;
  font-size: 13px;
}

.cc-parts {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 6px;
  min-width: 220px;
  max-width: 360px;
  margin-left: auto;
}

.cc-part {
  display: grid;
  grid-template-columns: 84px 1fr 32px;
  align-items: center;
  gap: 8px;
  font-size: 12px;
}

.cc-part__value {
  text-align: right;
}

.cc-trend {
  display: flex;
  align-items: flex-end;
  gap: 3px;
  height: 90px;
  padding: 6px 8px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.cc-trend-bar {
  flex: 1;
  min-width: 4px;
  border-radius: 2px 2px 0 0;
  background: rgb(var(--primary-color) / 70%);
}
</style>
