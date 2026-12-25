<script setup lang="ts">
import { computed, nextTick, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElAlert, ElButton, ElCollapse, ElCollapseItem, ElEmpty, ElMessage, ElMessageBox, ElSkeleton } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import BillingCheckout from '@/components/billing/billing-checkout.vue';
import { formatDate, formatDateTime } from '@/components/billing/billing-format';
import { GIFT_ITEM_TYPES, GIFT_STATUS, PartnerStatusTag, handlePartnerError, metaOf } from '@/components/partner';
import { cancelMembershipChange, fetchPartnerGifts, fetchPartnerMe, setMembershipAutoRenew } from '@/service/api/partner-core';
import MembershipCard from './modules/membership-card.vue';

/**
 * 合作伙伴中心 · 身份与套餐（契约 §8 partner-center_memberships；P1 §6.3、§9.2）。
 *
 * 续费 / 升级 / 降级 / 加身份 / 退出都要走 P2 流程（门槛、审核、缴费节点），统一跳 C 包的
 * `partner-join?purpose=<用途>&membership=<id>`；本页只直接做三件不走流程的事：
 *   自动续费开关、撤销已排期的降级（cancel-change）、系统已建好的待付订单（自动续费失败时）直接打开收银台付款。
 * 谁能操作（P6 B.3.2）：企业超管、伙伴事务管理员；退出只有超管。
 * ?membership=<id> 定位到某个身份（额度不足弹窗「升级伙伴套餐」会带过来）。
 */
defineOptions({ name: 'PartnerCenterMemberships' });

const route = useRoute();
const router = useRouter();

const loading = ref(true);
const me = ref<Api.PartnerCore.Me | null>(null);
const gifts = ref<Api.PartnerCore.Gift[]>([]);
const checkoutOrder = ref<string | null>(null);
const checkoutVisible = ref(false);
const busy = ref<number | null>(null);

const OPEN = ['APPLYING', 'ONBOARDING', 'ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];
const current = computed(() => (me.value?.memberships ?? []).filter((m) => OPEN.includes(m.status)));
const history = computed(() => (me.value?.memberships ?? []).filter((m) => !OPEN.includes(m.status)));

const roles = computed(() => me.value?.staff_roles ?? []);
const isOwner = computed(() => roles.value.includes('SUPER_ADMIN'));
const canManage = computed(() => isOwner.value || roles.value.includes('PARTNER_ADMIN'));
const focusId = computed(() => Number(route.query.membership) || null);

async function load() {
  loading.value = true;
  try {
    me.value = await fetchPartnerMe();
  } catch (e) {
    handlePartnerError(e, '身份信息加载失败');
  } finally {
    loading.value = false;
  }
  fetchPartnerGifts()
    .then((g) => {
      gifts.value = g;
    })
    .catch(() => {
      gifts.value = [];
    });
  if (focusId.value) {
    await nextTick();
    document.getElementById(`pm-ms-${focusId.value}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
}

onMounted(load);

function goJoin(purpose: Api.PartnerCore.FlowPurpose, m?: Api.PartnerCore.Membership) {
  router.push({
    name: 'partner-join' as never,
    query: { purpose, ...(m ? { membership: String(m.id) } : {}) },
  });
}

function goFlow(m: Api.PartnerCore.Membership) {
  router.push({
    name: 'partner-join' as never,
    query: { membership: String(m.id), ...(m.current_flow_instance_no ? { instance: m.current_flow_instance_no } : {}) },
  });
}

/** 续费：系统已建好待付订单（自动续费扣款失败）→ 直接收银台；否则走续费流程 */
function renew(m: Api.PartnerCore.Membership) {
  if (m.pending_order_no) {
    checkoutOrder.value = m.pending_order_no;
    checkoutVisible.value = true;
    return;
  }
  goJoin('renew', m);
}

async function exit(m: Api.PartnerCore.Membership) {
  try {
    await ElMessageBox.confirm(
      [
        `确定要退出「${m.role_type_name}」身份吗？提交后进入退出流程：`,
        '· 名录立即下架，不能再接新合作、新委托；在途委托需在期限内完成或交回；',
        '· 已产生的推广佣金按结算规则照常结算；',
        '· 退出流程未结束前可以撤回。',
      ].join('\n'),
      '退出身份',
      { type: 'warning', confirmButtonText: '继续退出', cancelButtonText: '再想想', customStyle: { whiteSpace: 'pre-line' } },
    );
  } catch {
    return;
  }
  goJoin('exit', m);
}

async function toggleAutoRenew(m: Api.PartnerCore.Membership, v: boolean) {
  busy.value = m.id;
  try {
    await setMembershipAutoRenew(m.id, v);
    m.auto_renew = v;
    ElMessage.success(v ? '已开启自动续费' : '已关闭自动续费');
  } catch (e) {
    handlePartnerError(e, '设置失败');
  } finally {
    busy.value = null;
  }
}

async function cancelChange(m: Api.PartnerCore.Membership) {
  try {
    await ElMessageBox.confirm('撤销后按当前档位续费，确定撤销吗？', '撤销降级', { type: 'warning' });
  } catch {
    return;
  }
  busy.value = m.id;
  try {
    await cancelMembershipChange(m.id);
    ElMessage.success('已撤销');
    await load();
  } catch (e) {
    handlePartnerError(e, '撤销失败');
  } finally {
    busy.value = null;
  }
}

function onPaid() {
  checkoutVisible.value = false;
  ElMessage.success('支付成功，身份状态稍后更新');
  // 支付回调异步到 partner-service（H2），稍等再刷新
  setTimeout(load, 1500);
}
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>合作身份与等级</h2>
        <p>合作伙伴身份免费、长期有效，合作等级按推广成果自动调整。退出会进入退出流程，按提示办理即可。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </header>

    <ElAlert
      v-if="me?.subject && !canManage"
      type="info"
      :closable="false"
      show-icon
      title="你可以查看身份与权益；续费、升级、退出等操作需要企业超管或伙伴事务管理员办理。"
    />

    <ElSkeleton v-if="loading && !me" :rows="8" animated />

    <section v-else-if="!me?.subject" class="pp-card">
      <ElEmpty description="当前企业还不是合作伙伴">
        <ElButton type="primary" @click="goJoin('onboard')">成为合作伙伴</ElButton>
      </ElEmpty>
    </section>

    <template v-else>
      <ElEmpty v-if="!current.length" description="没有进行中的身份" class="pp-card" />
      <MembershipCard
        v-for="m in current"
        :id="`pm-ms-${m.id}`"
        :key="m.id"
        :membership="m"
        :can-manage="canManage"
        :is-owner="isOwner"
        :focused="focusId === m.id"
        :busy="busy === m.id"
        @renew="renew(m)"
        @upgrade="goJoin('upgrade', m)"
        @downgrade="goJoin('downgrade', m)"
        @exit="exit(m)"
        @flow="goFlow(m)"
        @cancel-change="cancelChange(m)"
        @auto-renew="(v: boolean) => toggleAutoRenew(m, v)"
      />

      <section class="pp-card">
        <div class="pp-card__head">
          <h3 class="pp-card__title">入驻礼包 <small>同一角色的礼包终身只发一次；升级只补发差额</small></h3>
        </div>
        <ElEmpty v-if="!gifts.length" :image-size="64" description="暂无礼包记录" />
        <table v-else class="pm-gifts">
          <thead>
            <tr>
              <th>礼包项</th>
              <th>类型</th>
              <th>数量</th>
              <th>状态</th>
              <th>发放时间</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="g in gifts" :key="g.id">
              <td>{{ g.name || g.bundle_item_code }}</td>
              <td>{{ GIFT_ITEM_TYPES[g.item_type as Api.PartnerCore.GiftItemType] ?? g.item_type }}</td>
              <td>{{ g.amount ?? '—' }}</td>
              <td>
                <span :class="`pm-gifts__st is-${metaOf(GIFT_STATUS, g.status).type}`">{{ metaOf(GIFT_STATUS, g.status).label }}</span>
              </td>
              <td>{{ g.granted_at ? formatDateTime(g.granted_at) : g.release_at ? `预计 ${formatDate(g.release_at)}` : '—' }}</td>
            </tr>
          </tbody>
        </table>
      </section>

      <ElCollapse v-if="history.length" class="pm-history">
        <ElCollapseItem :title="`历史身份（${history.length}）`" name="h">
          <ul class="pm-history__list">
            <li v-for="m in history" :key="m.id">
              <strong>{{ m.role_type_name }}<template v-if="m.plan_name"> · {{ m.plan_name }}</template></strong>
              <PartnerStatusTag :status="m.status" :flags="m.flags" />
              <span class="pp-muted">
                {{ m.exited_at ? `退出于 ${formatDate(m.exited_at)}` : m.applied_at ? `申请于 ${formatDate(m.applied_at)}` : '' }}
              </span>
            </li>
          </ul>
        </ElCollapseItem>
      </ElCollapse>
    </template>

    <BillingCheckout v-model="checkoutVisible" :order-no="checkoutOrder" @paid="onPaid" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pm-gifts {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;

  th,
  td {
    padding: 8px 10px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    text-align: left;
  }

  th {
    font-weight: 500;
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-lighter);
  }

  &__st {
    font-size: 12px;

    &.is-success {
      color: var(--el-color-success);
    }

    &.is-warning {
      color: var(--el-color-warning);
    }

    &.is-info {
      color: var(--el-text-color-secondary);
    }
  }
}

.pm-history {
  border-radius: 12px;
  overflow: hidden;

  &__list {
    margin: 0;
    padding: 0 12px;
    list-style: none;

    li {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 10px;
      padding: 8px 0;
    }
  }
}
</style>
