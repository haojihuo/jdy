<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElButton, ElSwitch, ElTabPane, ElTabs, ElTag, ElTimeline, ElTimelineItem, ElTooltip } from 'element-plus';
import { formatDate, formatDateTime, remainingDays } from '@/components/billing/billing-format';
import {
  PartnerEntitlementTable,
  PartnerStatusTag,
  capabilityName,
  membershipStatusMeta,
} from '@/components/partner';
import { fetchMembership, fetchMembershipEvents } from '@/service/api/partner-core';

/**
 * 一个身份的卡片：状态、档位、到期、自动续费、进行中的变更、权益用量、事件时间线、操作按钮。
 * 按钮可用性照 P1 §6.1 状态机 / §6.3：
 *   续费   ACTIVE / GRACE / SUSPENDED（DEACTIVATED 只能平台恢复）
 *   升级   仅 ACTIVE（宽限期内引导「换档续费」）
 *   降级   ACTIVE / GRACE，且没有未完成的变更单
 *   退出   ACTIVE / GRACE / SUSPENDED，仅超管
 */
defineOptions({ name: 'PartnerMembershipCard' });

const props = defineProps<{
  membership: Api.PartnerCore.Membership;
  canManage: boolean;
  isOwner: boolean;
  focused?: boolean;
  busy?: boolean;
}>();

const emit = defineEmits<{
  renew: [];
  upgrade: [];
  downgrade: [];
  exit: [];
  flow: [];
  'cancel-change': [];
  'auto-renew': [v: boolean];
}>();

const m = computed(() => props.membership);
const tab = ref<'ent' | 'caps' | 'events'>('ent');
const detail = ref<Api.PartnerCore.Membership | null>(null);
const events = ref<Api.PartnerCore.AuditEvent[] | null>(null);
const loadingDetail = ref(false);

const entitlements = computed(() => detail.value?.entitlements ?? m.value.entitlements ?? null);

/** 详情（A：GET /memberships/{id}）带本身份的权益与待生效换档；/me 里只有企业级权益快照 */
async function ensureDetail() {
  if (detail.value || loadingDetail.value) return;
  loadingDetail.value = true;
  try {
    detail.value = await fetchMembership(m.value.id);
  } catch {
    detail.value = { ...m.value, entitlements: [] };
  } finally {
    loadingDetail.value = false;
  }
}

async function onTab(name: string | number) {
  if (name === 'events' && events.value === null) {
    try {
      events.value = await fetchMembershipEvents(m.value.id);
    } catch {
      events.value = [];
    }
  }
}

const expanded = ref(Boolean(props.focused));
function toggle() {
  expanded.value = !expanded.value;
  if (expanded.value) ensureDetail();
}
// 生效中 / 宽限期的身份要知道有没有待生效的换档（决定升降级按钮与「撤销变更」），挂载即取详情
if (expanded.value || ['ACTIVE', 'GRACE'].includes(m.value.status)) ensureDetail();

const pendingChange = computed(() => detail.value?.pending_change ?? m.value.pending_change ?? null);

const inFlow = computed(() => m.value.status === 'APPLYING' || m.value.status === 'ONBOARDING' || Boolean(m.value.current_flow_instance_no));
/** 服务商体系 V2：合作伙伴身份免费、长期有效（无到期），等级按推广自动调整 —— 不显示续费 / 升降级 / 自动续费 */
const permanent = computed(() => m.value.role_type_code === 'PARTNER' || (!m.value.expires_at && Boolean(m.value.activated_at)));
const canRenew = computed(() => !permanent.value && ['ACTIVE', 'GRACE', 'SUSPENDED'].includes(m.value.status));
const canUpgrade = computed(() => m.value.status === 'ACTIVE' && !pendingChange.value);
const canDowngrade = computed(() => ['ACTIVE', 'GRACE'].includes(m.value.status) && !pendingChange.value);
const canExit = computed(() => ['ACTIVE', 'GRACE', 'SUSPENDED'].includes(m.value.status));
const showAutoRenew = computed(() => !permanent.value && ['ACTIVE', 'GRACE'].includes(m.value.status));
const days = computed(() => (m.value.status === 'ACTIVE' ? remainingDays(m.value.expires_at) : null));

const changeText = computed(() => {
  const c = pendingChange.value;
  if (!c) return '';
  const kind = c.type === 'DOWNGRADE' ? '降级' : c.type === 'UPGRADE' ? '升级' : '换档';
  const to = c.to_plan_name || c.to_plan_code || '';
  return `${kind}到「${to}」${c.effective_at ? `，${formatDate(c.effective_at)} 生效` : ''}`;
});

function eventText(e: Api.PartnerCore.AuditEvent) {
  const parts = [e.action];
  if (e.from_status || e.to_status) {
    parts.push(`${e.from_status ? membershipStatusMeta(e.from_status).label : '—'} → ${e.to_status ? membershipStatusMeta(e.to_status).label : '—'}`);
  }
  return parts.join(' · ');
}
</script>

<template>
  <article class="pp-card mc" :class="{ 'is-focused': focused }">
    <div class="mc__head">
      <div class="mc__title">
        <h3>{{ m.role_type_name }}</h3>
        <ElTag v-if="m.plan_name" effect="plain" size="small">{{ m.plan_name }}</ElTag>
        <PartnerStatusTag :status="m.status" :flags="m.flags" />
      </div>
      <ElButton link type="primary" @click="toggle">{{ expanded ? '收起' : '权益与记录' }}</ElButton>
    </div>

    <dl class="pp-kv">
      <div v-if="m.activated_at">
        <dt>生效</dt>
        <dd>{{ formatDate(m.activated_at) }}</dd>
      </div>
      <div>
        <dt>到期</dt>
        <dd v-if="permanent && !m.expires_at">长期有效</dd>
        <dd v-else>
          {{ formatDate(m.expires_at) }}
          <small v-if="days !== null" class="pp-muted" :class="{ 'mc__soon': days <= 30 }">（{{ days }} 天）</small>
        </dd>
      </div>
      <div v-if="m.status === 'GRACE'">
        <dt>宽限至</dt>
        <dd class="mc__warn">{{ formatDate(m.grace_ends_at) }}</dd>
      </div>
      <div v-if="m.status === 'SUSPENDED'">
        <dt>暂停至（之后停用）</dt>
        <dd class="mc__warn">{{ formatDate(m.suspend_ends_at) }}</dd>
      </div>
      <div v-if="showAutoRenew">
        <dt>自动续费</dt>
        <dd>
          <ElTooltip content="到期前 7 天起按「预存款 → 企业余额」顺序自动扣款，不使用赠送金" placement="top">
            <ElSwitch
              :model-value="Boolean(m.auto_renew)"
              :disabled="!canManage"
              :loading="busy"
              size="small"
              @update:model-value="(v: string | number | boolean) => emit('auto-renew', Boolean(v))"
            />
          </ElTooltip>
        </dd>
      </div>
    </dl>

    <p class="pp-muted mc__desc">{{ membershipStatusMeta(m.status).desc }}</p>

    <div v-if="changeText" class="mc__change">
      <span>已排期：{{ changeText }}</span>
      <ElButton v-if="canManage" link type="primary" size="small" :loading="busy" @click="emit('cancel-change')">撤销</ElButton>
    </div>
    <div v-if="m.pending_order_no" class="mc__change is-pay">
      <span>有一笔待支付的年费订单 {{ m.pending_order_no }}</span>
      <ElButton v-if="canManage" link type="primary" size="small" @click="emit('renew')">去支付</ElButton>
    </div>

    <div v-if="canManage" class="pp-actions">
      <ElButton v-if="inFlow" type="primary" @click="emit('flow')">查看办理进度</ElButton>
      <template v-else>
        <template v-if="!permanent">
          <ElButton v-if="canRenew" type="primary" @click="emit('renew')">{{ m.status === 'SUSPENDED' ? '续费恢复' : '续费' }}</ElButton>
          <ElTooltip :disabled="canUpgrade" :content="m.status === 'GRACE' ? '宽限期内不能升级，可在续费时直接选择更高档位' : '当前状态不能升级'" placement="top">
            <span><ElButton :disabled="!canUpgrade" @click="emit('upgrade')">升级</ElButton></span>
          </ElTooltip>
          <ElButton :disabled="!canDowngrade" @click="emit('downgrade')">降级</ElButton>
        </template>
        <span v-else class="pp-muted mc__auto">合作等级按近 12 个月有效推广组织数自动调整，无需续费或手动升降级</span>
        <ElTooltip :disabled="isOwner" content="只有企业超管可以退出身份" placement="top">
          <span><ElButton v-if="canExit" type="danger" plain :disabled="!isOwner" @click="emit('exit')">退出</ElButton></span>
        </ElTooltip>
      </template>
    </div>

    <ElTabs v-if="expanded" v-model="tab" class="mc__tabs" @tab-change="onTab">
      <ElTabPane label="权益用量" name="ent">
        <p v-if="loadingDetail" class="pp-muted">加载中…</p>
        <PartnerEntitlementTable v-else :usage="entitlements ?? []" empty-text="该身份当前没有生效的权益" />
      </ElTabPane>
      <ElTabPane :label="`能力（${m.capabilities.length}）`" name="caps">
        <div class="mc__caps">
          <ElTag v-for="c in m.capabilities" :key="c" type="info" effect="plain">{{ capabilityName(c) }}</ElTag>
          <span v-if="!m.capabilities.length" class="pp-muted">当前状态下没有可用能力</span>
        </div>
      </ElTabPane>
      <ElTabPane label="变更记录" name="events">
        <p v-if="events === null" class="pp-muted">加载中…</p>
        <p v-else-if="!events.length" class="pp-muted">暂无记录</p>
        <ElTimeline v-else>
          <ElTimelineItem v-for="e in events" :key="e.id" :timestamp="formatDateTime(e.created_at)" placement="top">
            <span>{{ eventText(e) }}</span>
            <small v-if="e.reason" class="pp-muted">　{{ e.reason }}</small>
          </ElTimelineItem>
        </ElTimeline>
      </ElTabPane>
    </ElTabs>
  </article>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.mc {
  transition: box-shadow 0.2s;

  &.is-focused {
    border-color: var(--el-color-primary-light-5);
    box-shadow: 0 0 0 3px var(--el-color-primary-light-9);
  }

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-bottom: 12px;
  }

  &__title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;

    h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 600;
      color: var(--el-text-color-primary);
    }
  }

  &__desc {
    margin: 10px 0 0;
  }

  &__soon,
  &__auto {
    align-self: center;
    font-size: 12px;
  }

  &__warn {
    color: var(--el-color-warning-dark-2);
  }

  &__change {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: 10px;
    padding: 6px 10px;
    border-radius: 6px;
    font-size: 13px;
    color: var(--el-color-warning-dark-2);
    background: var(--el-color-warning-light-9);

    &.is-pay {
      color: var(--el-color-primary-dark-2);
      background: var(--el-color-primary-light-9);
    }
  }

  &__tabs {
    margin-top: 12px;
  }

  &__caps {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
  }
}
</style>
