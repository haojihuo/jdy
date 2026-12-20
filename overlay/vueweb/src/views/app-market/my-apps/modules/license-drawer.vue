<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElDivider, ElDrawer, ElInputNumber, ElMessage, ElOption, ElSelect, ElSkeleton, ElTag, ElTimeline, ElTimelineItem } from 'element-plus';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import { assignLicenseSeats, fetchMarketLicense, fetchMarketProduct } from '@/service/api/market';
import MarketAutoRenew from '@/components/market/market-auto-renew.vue';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import {
  INSTALL_MODE,
  LICENSE_SOURCE,
  LICENSE_TYPE,
  LIMITED_STATES,
  installationStateMeta,
  licenseStateMeta,
} from '@/components/market/market-dict';
import { formatDate, formatDateTime, pricingModeText, remainingDays, stashCheckout } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 授权详情抽屉：状态与到期、席位分配（超管）、续费 / 升档 / 加席位 / 续更新服务（财务 → 确认订单）、子授权（组合）、安装实例、事件。
 * 商品被锁（locked）：不能续费；copy_convert_at 到点转为永久副本（托管 → 复制），数据保留。
 * 自动续费：MarketAutoRenew（默认关，客户看清金额后勾选同意才开，随时能关）。
 */
defineOptions({ name: 'MarketLicenseDrawer' });

const props = defineProps<{ licenseId: number | null }>();
const emit = defineEmits<{ close: []; changed: [] }>();

const router = useRouter();
const features = useMarketFeatures();
const loading = ref(false);
const lic = ref<Api.Market.LicenseDetail | null>(null);
const product = ref<Api.Market.ProductDetail | null>(null);
const renewSku = ref<number | null>(null);
const renewQty = ref(1);
const seats = ref<number | null>(null);
const savingSeats = ref(false);

const open = computed({
  get: () => props.licenseId !== null,
  set: (v) => {
    if (!v) emit('close');
  },
});

async function load(id: number) {
  loading.value = true;
  product.value = null;
  try {
    lic.value = await fetchMarketLicense(id);
    renewSku.value = lic.value.sku_id;
    seats.value = lic.value.seats;
    if (lic.value.product_code) {
      fetchMarketProduct(lic.value.product_code)
        .then((p) => {
          product.value = p;
        })
        .catch(() => undefined);
    }
  } catch (e) {
    lic.value = null;
    handleMarketError(e, '授权加载失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.licenseId,
  (id) => {
    if (id) load(id);
  },
  { immediate: true },
);

const limited = computed(() => Boolean(lic.value && (LIMITED_STATES.includes(lic.value.state) || lic.value.state === 'EXPIRED')));
const renewable = computed(() => Boolean(lic.value && !lic.value.locked && ['SUBSCRIPTION', 'TRIAL'].includes(lic.value.type)));
const subscriptionSkus = computed(() => (product.value?.skus ?? []).filter((s) => ['SUBSCRIPTION', 'PER_SEAT'].includes(s.pricing_mode)));
const updateSkus = computed(() => (product.value?.skus ?? []).filter((s) => s.update_months || s.spec?.update_service));
const updateExpired = computed(() => Boolean(lic.value?.update_until && remainingDays(lic.value.update_until) !== null && (remainingDays(lic.value.update_until) ?? 0) < 0));
const days = computed(() => (lic.value?.expires_at ? remainingDays(lic.value.expires_at) : null));

function toCheckout(from: 'renew' | 'change' | 'update', extra: { skuId?: number | null; seats?: number | null; qty?: number } = {}) {
  if (!lic.value) return;
  const k = stashCheckout({ from, licenseId: lic.value.id, ...extra });
  router.push({ name: 'app-market_checkout' as never, query: { k } });
}

async function pickSeats() {
  if (!lic.value) return;
  try {
    const { members } = await openMemberPicker({
      title: `分配席位（共 ${lic.value.seats ?? '不限'} 个）`,
      selectedIds: lic.value.seats_assigned.map(String),
      maxSelection: lic.value.seats ?? undefined,
      params: { scene: 'market-license-seats' },
    });
    savingSeats.value = true;
    // 席位按平台 user_id 记（M1 §3.4 席位 = 能打开这个应用的人）；选人弹框 id 多为 iam_user_id，优先用 platformUserId
    const ids = members.map((m) => m.platformUserId ?? Number(m.id)).filter((x) => Number.isFinite(x) && x > 0);
    await assignLicenseSeats(lic.value.id, ids);
    ElMessage.success(`已分配 ${ids.length} 个席位`);
    await load(lic.value.id);
  } catch (e) {
    if (e instanceof MemberPickerCancelledError) return;
    handleMarketError(e, '分配失败');
  } finally {
    savingSeats.value = false;
  }
}

function install() {
  if (lic.value) router.push({ name: 'app-market_install' as never, query: { license: String(lic.value.id) } });
}

function afterSale() {
  if (lic.value?.source_order_no) router.push({ name: 'app-market_after-sales' as never, query: { order: lic.value.source_order_no } });
}

const EVENT_TEXT: Record<string, string> = {
  ISSUED: '发放授权',
  STATE: '状态变化',
  RENEWED: '续费',
  CHANGED: '升档 / 调整席位',
  SEATS: '席位分配',
  INSTALLED: '安装',
  UPGRADED: '升级',
  ROLLED_BACK: '回滚',
  UNINSTALLED: '卸载',
  REFUNDED: '退款',
  REVOKED: '收回',
  LOCKED: '商品停售',
  CONVERTED: '转为永久副本',
  AUTO_RENEW: '自动续费',
  AUTO_RENEW_ON: '开启自动续费',
  AUTO_RENEW_OFF: '关闭自动续费',
  AUTO_RENEW_PRICE: '自动续费暂停',
};
</script>

<template>
  <ElDrawer v-model="open" :title="lic?.product_title ?? '授权详情'" size="560px" append-to-body>
    <ElSkeleton v-if="loading" :rows="8" animated />
    <template v-else-if="lic">
      <ElAlert v-if="lic.locked" type="error" show-icon :closable="false" class="mb-12px">
        <template #title>
          这个商品已停止销售，不能续费。
          <template v-if="lic.copy_convert_at">{{ formatDate(lic.copy_convert_at) }} 起自动转成你企业自己的永久副本，数据保留，之后可以自己改。</template>
        </template>
      </ElAlert>
      <ElAlert v-else-if="limited" type="warning" show-icon :closable="false" class="mb-12px" :title="licenseStateMeta(lic.state).desc ?? '授权受限，续费后恢复'" />

      <dl class="mk-kv">
        <dt>授权编号</dt>
        <dd>{{ lic.license_no }}</dd>
        <dt>状态</dt>
        <dd><MarketStatusTag :meta="licenseStateMeta(lic.state)" /></dd>
        <dt>类型</dt>
        <dd>{{ LICENSE_TYPE[lic.type] ?? lic.type }} · {{ INSTALL_MODE[lic.mode]?.label ?? lic.mode }}</dd>
        <dt>来源</dt>
        <dd>
          {{ LICENSE_SOURCE[lic.source] ?? lic.source }}
          <a v-if="lic.source_order_no" class="mkld__link" @click="router.push({ name: 'app-market_orders' as never, query: { no: lic.source_order_no } })">{{ lic.source_order_no }}</a>
        </dd>
        <dt>有效期</dt>
        <dd>
          {{ formatDate(lic.starts_at ?? '') || '—' }} ~ {{ lic.expires_at ? formatDate(lic.expires_at) : '永久' }}
          <ElTag v-if="days !== null && days >= 0 && days <= 30" size="small" type="warning" effect="plain">剩 {{ days }} 天</ElTag>
        </dd>
        <template v-if="lic.update_until">
          <dt>免费更新至</dt>
          <dd>
            {{ formatDate(lic.update_until) }}
            <ElTag v-if="updateExpired" size="small" type="info" effect="plain">已到期，已装的照常用</ElTag>
          </dd>
        </template>
        <dt>可装实例</dt>
        <dd>{{ lic.installations.filter((i) => i.state !== 'UNINSTALLED').length }} / {{ lic.max_instances }}</dd>
      </dl>

      <div class="mkld__actions">
        <ElButton v-if="['ACTIVE', 'GRACE'].includes(lic.state)" type="primary" @click="install">安装</ElButton>
        <ElButton v-if="lic.source_order_no" @click="afterSale">申请售后</ElButton>
      </div>

      <!-- 席位 -->
      <template v-if="lic.seats">
        <ElDivider content-position="left">席位</ElDivider>
        <p class="mk-muted">已分配 {{ lic.seats_assigned.length }} / {{ lic.seats }}；没分配到席位的成员打开这个应用会提示「席位已满」。</p>
        <ElButton size="small" :loading="savingSeats" @click="pickSeats">分配席位</ElButton>
      </template>

      <!-- 续费 / 升档 -->
      <template v-if="renewable">
        <ElDivider content-position="left">续费</ElDivider>
        <div class="mkld__row">
          <ElSelect v-model="renewSku" placeholder="规格" class="w-220px" size="small">
            <ElOption v-for="s in subscriptionSkus" :key="s.id" :value="s.id" :label="`${s.name}（${pricingModeText(s.pricing_mode)}）`" />
          </ElSelect>
          <ElInputNumber v-model="renewQty" :min="1" :max="10" size="small" />
          <span class="mk-muted">期</span>
          <ElButton type="warning" size="small" @click="toCheckout('renew', { skuId: renewSku, qty: renewQty })">去续费</ElButton>
        </div>
        <template v-if="features.on('subscription') && lic.state === 'ACTIVE'">
          <div class="mkld__row mt-8px">
            <span class="mk-muted">升档 / 加席位：</span>
            <ElInputNumber v-if="lic.seats" v-model="seats" :min="lic.seats_assigned.length || 1" size="small" />
            <ElButton size="small" @click="toCheckout('change', { skuId: renewSku, seats })">算差价</ElButton>
          </div>
          <p class="mk-muted">升档按剩余天数折算差价；降档在下个周期生效。</p>
        </template>
        <MarketAutoRenew v-if="lic.type === 'SUBSCRIPTION'" :license-id="lic.id" :can-finance="features.finance.value !== false" @changed="emit('changed')" />
      </template>

      <template v-if="lic.type === 'PERPETUAL' && lic.update_until && !lic.locked">
        <ElDivider content-position="left">更新服务</ElDivider>
        <p class="mk-muted">买断的应用含一段免费更新期；到期后已装的照常用，想升级到新版本需要续更新服务。</p>
        <div class="mkld__row">
          <ElSelect v-model="renewSku" placeholder="选更新服务规格" class="w-220px" size="small">
            <ElOption v-for="s in updateSkus.length ? updateSkus : product?.skus ?? []" :key="s.id" :value="s.id" :label="s.name" />
          </ElSelect>
          <ElButton size="small" :disabled="!renewSku" @click="toCheckout('update', { skuId: renewSku })">续更新服务</ElButton>
        </div>
      </template>

      <!-- 子授权 -->
      <template v-if="lic.children.length">
        <ElDivider content-position="left">组合包含</ElDivider>
        <ul class="mkld__list">
          <li v-for="c in lic.children" :key="c.id">
            <span>{{ c.product_title }}</span>
            <MarketStatusTag :meta="licenseStateMeta(c.state)" />
          </li>
        </ul>
      </template>

      <!-- 实例 -->
      <template v-if="lic.installations.length">
        <ElDivider content-position="left">安装实例</ElDivider>
        <ul class="mkld__list">
          <li v-for="i in lic.installations" :key="i.installation_id">
            <span>{{ i.installation_id }} <small class="mk-muted">{{ formatDate(i.installed_at ?? '') }}</small></span>
            <MarketStatusTag :meta="installationStateMeta(i.state)" />
          </li>
        </ul>
      </template>

      <template v-if="lic.events.length">
        <ElDivider content-position="left">记录</ElDivider>
        <ElTimeline>
          <ElTimelineItem v-for="(e, i) in lic.events" :key="i" :timestamp="formatDateTime(e.created_at)">
            {{ EVENT_TEXT[e.type] ?? e.type }}
            <template v-if="e.to_state">：{{ licenseStateMeta(e.from_state).label }} → {{ licenseStateMeta(e.to_state).label }}</template>
            <span v-if="e.reason" class="mk-muted">（{{ e.reason }}）</span>
          </ElTimelineItem>
        </ElTimeline>
      </template>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkld {
  &__link {
    margin-left: 6px;
    color: var(--el-color-primary);
    cursor: pointer;
  }

  &__actions {
    display: flex;
    gap: 8px;
    margin-top: 16px;
  }

  &__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 6px 0;
      border-bottom: 1px solid var(--el-border-color-extra-light);
      font-size: 13px;
    }
  }
}
</style>
