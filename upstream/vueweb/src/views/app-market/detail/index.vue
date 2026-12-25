<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElIcon,
  ElImage,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElRate,
  ElSkeleton,
  ElTabPane,
  ElTabs,
  ElTag,
  ElTimeline,
  ElTimelineItem,
  ElTooltip,
} from 'element-plus';
import { Share, Star, StarFilled } from '@element-plus/icons-vue';
import {
  addMarketCartItem,
  createDemoTrial,
  createNotifySub,
  deleteNotifySub,
  fetchMarketProduct,
  fetchMarketRecommend,
  fetchNotifySubs,
  startMarketTrial,
} from '@/service/api/market';
import MarketProductCard from '@/components/market/market-product-card.vue';
import MarketPrecheckCard from '@/components/market/market-precheck-card.vue';
import MarketStructureViewer from '@/components/market/market-structure-viewer.vue';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import MarketPurchaseRequestDialog from '@/components/market/market-purchase-request-dialog.vue';
import {
  BUNDLE_KIND,
  INSTALL_MODE,
  LIMITED_STATES,
  SERVICE_PENDING,
  licenseStateMeta,
  productKindText,
  productTypeMeta,
} from '@/components/market/market-dict';
import { copyText, formatCents, formatDate, priceText, pricingModeText, skuShowPrice, skuUnit, stashCheckout } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';
import { looksLikeHtml, sanitizeMarketHtml } from '@/components/market/market-rich-text';
import ReviewsPanel from './modules/reviews-panel.vue';
import QaPanel from './modules/qa-panel.vue';
import SiteItemPanel from '../site-items/site-item-panel.vue'; // Q1：官网主题 / 区块的在线预览与「适用于你的官网」
import { isSiteItem } from '../site-items/api';
import { landDistribution } from '@/service/api/distribution'; // jdy2-site: Q5 分销落地

/**
 * 商品详情（M1 §6.4 ~ §6.7）：
 *   头部（名称、类型、出品方、评分、在用数）→ 规格与价格 → 预检徽标 → 按钮组（按拥有情况 / 计价方式 / 角色 / 开关切换）；
 *   标签页：介绍 / 系统结构 / 流程 / 打印与看板 / 工具说明 / 组合明细 / 服务内容 / 评价 / 问答 / 版本记录；
 *   右栏：服务商卡片、看了又看、买了还买。
 * 结构可视化只读 inventory.json（M3 §9.3），不加载包正文。
 */
defineOptions({ name: 'AppMarketDetail' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const code = computed(() => (typeof route.query.code === 'string' ? route.query.code : ''));
/** 安装前用量自检的结果（徽标查一次，明细共用） */
const precheck = ref<Api.Market.Precheck | null>(null);
const loading = ref(true);
const failed = ref('');
const d = ref<Api.Market.ProductDetail | null>(null);
const descIsHtml = computed(() => looksLikeHtml(d.value?.description));
const descHtml = computed(() => (descIsHtml.value ? sanitizeMarketHtml(d.value?.description) : ''));
const skuId = ref<number | null>(null);
const qty = ref(1);
const tab = ref('intro');
const similar = ref<Api.Market.ProductCard[]>([]);
const alsoBought = ref<Api.Market.ProductCard[]>([]);
const favId = ref<number | null>(null);
const prOpen = ref(false);
const busy = ref('');

async function load() {
  if (!code.value) {
    failed.value = '缺少商品编码';
    loading.value = false;
    return;
  }
  loading.value = true;
  failed.value = '';
  try {
    d.value = await fetchMarketProduct(code.value);
    skuId.value = d.value.skus[0]?.id ?? null;
    qty.value = Math.max(1, d.value.skus[0]?.min_qty ?? 1);
    tab.value = typeof route.query.tab === 'string' ? route.query.tab : 'intro';
    features.load();
    loadSide();
    landDistribution(route.query.dist, d.value.id); // jdy2-site: Q5 ?dist= 登录态记归因（失败静默）
  } catch (e) {
    d.value = null;
    failed.value = '商品不存在或已下架';
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

function loadSide() {
  fetchMarketRecommend('similar', { code: code.value, limit: 4 })
    .then((x) => {
      similar.value = x;
    })
    .catch(() => undefined);
  fetchMarketRecommend('also_bought', { code: code.value, limit: 4 })
    .then((x) => {
      alsoBought.value = x;
    })
    .catch(() => undefined);
  fetchNotifySubs('PRODUCT_FAVORITE')
    .then((p) => {
      favId.value = p.items.find((x) => x.target === code.value)?.id ?? null;
    })
    .catch(() => undefined);
}

watch(code, load, { immediate: true });

const sku = computed(() => d.value?.skus.find((s) => s.id === skuId.value) ?? null);
const show = computed(() => (sku.value ? skuShowPrice(sku.value) : null));
const typeMeta = computed(() => productTypeMeta(d.value?.product_type));
const inv = computed(() => d.value?.version?.inventory ?? null);
const isSystemLike = computed(() => ['APP_SYSTEM', 'TEMPLATE', 'BUNDLE'].includes(d.value?.product_type ?? ''));
const isService = computed(() => d.value?.product_type === 'SERVICE' || d.value?.product_type === 'ADDON');
const installable = computed(() => ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL'].includes(d.value?.product_type ?? ''));
const isQuote = computed(() => sku.value?.pricing_mode === 'QUOTE' || (!d.value?.skus.length && d.value?.price_status === 'QUOTE'));
const isFree = computed(() => sku.value?.pricing_mode === 'FREE' || (show.value?.now ?? 1) === 0);
const qtyEditable = computed(() => sku.value?.pricing_mode === 'PER_SEAT' || sku.value?.pricing_mode === 'PER_MANDAY');
const owned = computed(() => d.value?.owned ?? null);
const ownedLimited = computed(() => Boolean(owned.value && LIMITED_STATES.includes(owned.value.state)));
const ownedActive = computed(() => Boolean(owned.value && ['ACTIVE', 'GRACE'].includes(owned.value.state)));
const finance = computed(() => features.finance.value);
const servicePending = computed(() => isService.value && !features.on('service_products'));

const ownerName = computed(() => {
  const p = (d.value?.partner ?? null) as Api.Market.AnyRec | null;
  if (d.value?.self_run || !d.value?.owner_partner_id) return '平台官方';
  return p?.name ?? d.value?.partner_name ?? '服务商';
});
const ownerSubjectId = computed(() => {
  const p = (d.value?.partner ?? null) as Api.Market.AnyRec | null;
  return (p?.subject_id ?? d.value?.partner_subject_id ?? null) as number | null;
});

const media = computed(() => {
  const m = d.value?.media;
  return Array.isArray(m) ? m.filter((x) => x && typeof x.url === 'string') : [];
});

const ratingInfo = computed(() => {
  const r = Number(d.value?.rating ?? 0);
  const n = Number(d.value?.rating_count ?? 0);
  return n >= 3 && r ? { r, n } : null;
});

const installs = computed(() => Number(d.value?.install_count ?? d.value?.sales_count ?? 0));

const counts = computed(() => {
  const i = inv.value;
  if (!i) return null;
  const forms = i.forms ?? [];
  return {
    forms: forms.length,
    fields: forms.reduce((s, f) => s + (f.field_count ?? f.fields?.length ?? 0), 0),
    nodes: forms.reduce((s, f) => s + (f.flow?.nodes?.length ?? 0), 0),
    prints: forms.reduce((s, f) => s + (f.prints?.length ?? 0), 0),
    pages: i.pages?.length ?? 0,
    tools: i.ai_tools?.length ?? 0,
  };
});

const tabs = computed(() => {
  const out: { name: string; label: string }[] = [{ name: 'intro', label: '介绍' }];
  if (inv.value && isSystemLike.value) {
    out.push({ name: 'structure', label: '系统结构' });
    if (counts.value?.nodes) out.push({ name: 'flow', label: '流程' });
    if (counts.value?.prints || counts.value?.pages) out.push({ name: 'prints', label: '打印与看板' });
  }
  if (inv.value?.ai_tools?.length) out.push({ name: 'tools', label: '工具说明' });
  if (d.value?.product_type === 'BUNDLE') out.push({ name: 'bundle', label: '组合明细' });
  if (isService.value) out.push({ name: 'service', label: '服务内容' });
  out.push({ name: 'reviews', label: '评价' });
  if (features.on('qa')) out.push({ name: 'qa', label: '问答' });
  if ((d.value?.versions.length ?? 0) > 0) out.push({ name: 'versions', label: '版本记录' });
  return out;
});

function milestones(s: Api.Market.Sku) {
  return Array.isArray(s.milestones) ? s.milestones : [];
}

function pickSku(s: Api.Market.Sku) {
  skuId.value = s.id;
  qty.value = Math.max(1, s.min_qty ?? 1);
}

// —— 动作 ——
function items(): Api.Market.CheckoutItem[] {
  return sku.value ? [{ sku_id: sku.value.id, qty: qty.value }] : [];
}

function buy() {
  if (!sku.value) return;
  const k = stashCheckout({ from: 'items', input: { items: items() }, productCode: code.value });
  router.push({ name: 'app-market_checkout' as never, query: { k } });
}

function goInstall() {
  if (!owned.value) return;
  router.push({ name: 'app-market_install' as never, query: { license: String(owned.value.id) } });
}

function goRenew() {
  if (!owned.value) return;
  router.push({ name: 'app-market_my-apps' as never, query: { license: String(owned.value.id) } });
}

async function trial() {
  if (!sku.value) return;
  busy.value = 'trial';
  try {
    const lic = await startMarketTrial(code.value, sku.value.id);
    ElMessage.success(`已开通 ${sku.value.trial_days ?? ''} 天试用，接着装到你的企业`);
    router.push({ name: 'app-market_install' as never, query: { license: String(lic.id) } });
  } catch (e) {
    handleMarketError(e, '开通试用失败');
  } finally {
    busy.value = '';
  }
}

async function addCart() {
  if (!sku.value) return;
  busy.value = 'cart';
  try {
    await addMarketCartItem({ sku_id: sku.value.id, qty: qty.value });
    ElMessage({ type: 'success', message: '已加入采购清单' });
  } catch (e) {
    handleMarketError(e, '加入失败');
  } finally {
    busy.value = '';
  }
}

async function demo() {
  busy.value = 'demo';
  try {
    const t = await createDemoTrial(code.value);
    if (t.enter_url) {
      window.open(t.enter_url, '_blank', 'noopener');
    } else {
      await ElMessageBox.alert(
        `演示环境正在准备，一般 1~2 分钟；准备好后会发站内信，${t.expires_at ? `${formatDate(t.expires_at)} 前` : '72 小时内'}可以随便点、随便填，不影响你的企业数据。`,
        '试装演示',
        { confirmButtonText: '知道了' },
      );
    }
  } catch (e) {
    handleMarketError(e, '试装演示暂不可用');
  } finally {
    busy.value = '';
  }
}

function inquire() {
  router.push({ name: 'app-market_quotes' as never, query: { create: '1', product: code.value, title: d.value?.title } });
}

async function toggleFav() {
  try {
    if (favId.value) {
      await deleteNotifySub(favId.value);
      favId.value = null;
      ElMessage.success('已取消收藏');
    } else {
      const s = await createNotifySub('PRODUCT_FAVORITE', code.value);
      favId.value = s?.id ?? -1;
      ElMessage.success('已收藏，降价和新版本会通知你');
    }
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

async function share() {
  const ok = await copyText(window.location.href);
  if (ok) ElMessage.success('链接已复制');
  else ElMessage.info(window.location.href);
}

function openPartner() {
  if (ownerSubjectId.value) router.push({ name: 'service-provider_profile' as never, query: { id: String(ownerSubjectId.value) } });
}

function openChild(c: Api.Market.ProductBase) {
  router.push({ name: 'app-market_detail' as never, query: { code: c.code } });
}
</script>

<template>
  <div class="mk-page mkd">
    <ElSkeleton v-if="loading" :rows="10" animated />
    <ElEmpty v-else-if="!d" :description="failed">
      <ElButton @click="router.push({ name: 'app-market_home' as never })">回市场首页</ElButton>
    </ElEmpty>

    <template v-else>
      <!-- 头部 -->
      <section class="mk-card mkd__head">
        <div class="mkd__icon" :class="`is-${typeMeta.tone}`">
          <img v-if="d.icon" :src="d.icon" alt="" />
          <span v-else>{{ d.title.slice(0, 1) }}</span>
        </div>
        <div class="mkd__info">
          <div class="mkd__title-row">
            <h1>{{ d.title }}</h1>
            <ElTag size="small" :type="typeMeta.tone" effect="light">{{ productKindText(d) }}</ElTag>
            <ElTag v-if="d.bundle_kind" size="small" type="danger" effect="plain">{{ BUNDLE_KIND[d.bundle_kind] ?? d.bundle_kind }}</ElTag>
            <ElTag v-if="d.install_mode" size="small" :type="INSTALL_MODE[d.install_mode]?.tone ?? 'info'" effect="plain">
              {{ INSTALL_MODE[d.install_mode]?.label ?? d.install_mode }}
            </ElTag>
            <ElTooltip v-if="d.ai_generated" content="作品由 AI 生成后经服务商调整，已通过平台审核" placement="top">
              <ElTag size="small" type="warning" effect="plain">AI 辅助生成</ElTag>
            </ElTooltip>
          </div>
          <p v-if="d.subtitle" class="mkd__sub">{{ d.subtitle }}</p>
          <div class="mkd__meta">
            <span>出品：<a v-if="ownerSubjectId" @click="openPartner">{{ ownerName }}</a><template v-else>{{ ownerName }}</template></span>
            <span v-if="ratingInfo" class="mkd__rate">
              <ElRate :model-value="ratingInfo.r" disabled size="small" />
              {{ ratingInfo.r.toFixed(1) }}（{{ ratingInfo.n }} 条评价）
            </span>
            <span v-else class="mk-muted">评价不足 3 条，暂不显示评分</span>
            <span v-if="installs >= 5">{{ installs }} 家在用</span>
            <span v-if="d.version">当前版本 {{ d.version.version }}</span>
            <span v-if="d.product_type !== 'SERVICE'">装不上可退款，装好后可报修</span>
          </div>
          <div v-if="counts" class="mkd__counts">
            <span><b>{{ counts.forms }}</b> 张表单</span>
            <span><b>{{ counts.fields }}</b> 个字段</span>
            <span v-if="counts.nodes"><b>{{ counts.nodes }}</b> 个审批节点</span>
            <span v-if="counts.prints"><b>{{ counts.prints }}</b> 个打印模板</span>
            <span v-if="counts.pages"><b>{{ counts.pages }}</b> 个看板</span>
            <span v-if="counts.tools"><b>{{ counts.tools }}</b> 个 AI 小工具</span>
          </div>
        </div>
        <div class="mkd__tools">
          <ElButton :icon="favId ? StarFilled : Star" @click="toggleFav">{{ favId ? '已收藏' : '收藏' }}</ElButton>
          <ElButton :icon="Share" @click="share">分享</ElButton>
        </div>
      </section>

      <div class="mkd__body">
        <div class="mkd__main">
          <!-- 规格与购买 -->
          <section class="mk-card mkd__buy">
            <ElAlert v-if="!d.buyable && !owned" type="info" :closable="false" show-icon title="这个商品暂停销售，已购买的用户不受影响" class="mb-12px" />
            <ElAlert
              v-if="owned"
              :type="ownedLimited ? 'warning' : 'success'"
              :closable="false"
              show-icon
              class="mb-12px"
            >
              <template #title>
                你的企业已拥有（{{ owned.license_no }}）
                <MarketStatusTag :meta="licenseStateMeta(owned.state)" />
                <span v-if="owned.expires_at" class="ml-6px">到期 {{ formatDate(owned.expires_at) }}</span>
              </template>
            </ElAlert>

            <div v-if="d.skus.length" class="mkd__skus">
              <span class="mkd__label">规格</span>
              <div class="mkd__sku-list">
                <button
                  v-for="s in d.skus"
                  :key="s.id"
                  type="button"
                  class="mkd__sku"
                  :class="{ on: s.id === skuId }"
                  @click="pickSku(s)"
                >
                  <b>{{ s.name }}</b>
                  <small>{{ pricingModeText(s.pricing_mode) }}{{ s.trial_days ? ` · 可试用 ${s.trial_days} 天` : '' }}</small>
                </button>
              </div>
            </div>

            <div v-if="sku && show" class="mkd__price-row">
              <span class="mkd__label">价格</span>
              <div>
                <template v-if="isQuote">
                  <span class="mkd__price">按需报价</span>
                </template>
                <template v-else>
                  <ElTag v-if="show.flash" type="danger" size="small" effect="dark" class="mr-6px">限时价</ElTag>
                  <span class="mkd__price">{{ priceText(show.now) }}</span>
                  <span v-if="show.now > 0" class="mk-muted">{{ skuUnit(sku) }}</span>
                  <span v-if="show.original" class="mk-strike">{{ formatCents(show.original) }}</span>
                  <span v-if="sku.flash?.ends_at" class="mk-muted ml-8px">{{ formatDate(sku.flash.ends_at) }} 结束</span>
                  <span v-if="sku.flash?.stock_left !== undefined && sku.flash?.stock_left !== null" class="mk-muted ml-8px">剩 {{ sku.flash.stock_left }} 份</span>
                </template>
                <p v-if="sku.update_months" class="mk-muted mt-4px">含 {{ sku.update_months }} 个月免费更新，到期后已装的照常用，新版本需续更新服务</p>
              </div>
            </div>

            <div v-if="qtyEditable && !isQuote" class="mkd__price-row">
              <span class="mkd__label">{{ sku?.pricing_mode === 'PER_SEAT' ? '人数' : '人天' }}</span>
              <ElInputNumber v-model="qty" :min="sku?.min_qty ?? 1" :max="sku?.max_qty ?? 9999" size="small" />
            </div>

            <div v-if="installable && skuId" class="mkd__price-row">
              <span class="mkd__label">预检</span>
              <MarketPrecheckCard :code="code" :sku-id="skuId" badge @checked="(r) => (precheck = r)" />
            </div>
            <MarketPrecheckCard v-if="installable && precheck?.usage" :result="precheck" title="需要多少用量" class="mt-8px" />

            <ElAlert v-if="servicePending" type="info" :closable="false" show-icon class="mt-8px">
              <template #title>
                <MarketStatusTag :meta="SERVICE_PENDING" />
                {{ SERVICE_PENDING.desc }}
              </template>
            </ElAlert>

            <div class="mkd__actions">
              <template v-if="owned && ownedLimited">
                <ElButton type="warning" size="large" @click="goRenew">去续费</ElButton>
              </template>
              <template v-else-if="owned && ownedActive && installable">
                <ElButton type="primary" size="large" @click="goInstall">已拥有，去安装</ElButton>
              </template>
              <template v-else-if="isQuote">
                <ElButton type="primary" size="large" :disabled="!features.on('quote')" @click="inquire">发起询价</ElButton>
              </template>
              <template v-else-if="d.buyable && sku && !servicePending">
                <template v-if="finance === false">
                  <ElButton v-if="isFree" type="primary" size="large" @click="buy">免费安装</ElButton>
                  <ElButton v-else type="primary" size="large" @click="prOpen = true">申请采购</ElButton>
                </template>
                <template v-else>
                  <ElButton v-if="isFree" type="primary" size="large" @click="buy">免费安装</ElButton>
                  <ElButton v-else type="primary" size="large" @click="buy">立即购买</ElButton>
                </template>
                <ElButton
                  v-if="sku.trial_days && features.on('subscription') && !owned"
                  size="large"
                  :loading="busy === 'trial'"
                  @click="trial"
                >
                  免费试用 {{ sku.trial_days }} 天
                </ElButton>
                <ElButton v-if="features.on('cart') && !isFree" size="large" :loading="busy === 'cart'" @click="addCart">加入采购清单</ElButton>
                <ElButton v-if="finance !== false && !isFree" size="large" link @click="prOpen = true">替同事申请</ElButton>
              </template>
              <ElButton v-if="installable && features.on('demo_trial')" size="large" :loading="busy === 'demo'" @click="demo">试装演示</ElButton>
            </div>
            <p v-if="finance === false && !isFree && d.buyable" class="mk-muted mt-8px">下单和付款需要财务权限，提交采购申请后由企业超管或财务代你下单。</p>
          </section>

          <SiteItemPanel v-if="d && isSiteItem(d)" :code="d.code" />
          <!-- 标签页 -->
          <section class="mk-card">
            <ElTabs v-model="tab">
              <ElTabPane v-for="t in tabs" :key="t.name" :name="t.name" :label="t.label" lazy>
                <template v-if="t.name === 'intro'">
                  <div v-if="media.length" class="mkd__media">
                    <ElImage
                      v-for="(m, i) in media"
                      :key="i"
                      :src="m.url"
                      :preview-src-list="media.map((x) => x.url)"
                      :initial-index="i"
                      fit="cover"
                      class="mkd__shot"
                      preview-teleported
                    />
                  </div>
                  <!-- 服务商写的 HTML 介绍：白名单清洗后渲染（F3）；纯文本照旧按文本显示 -->
                  <!-- eslint-disable-next-line vue/no-v-html -->
                  <div v-if="d.description && descIsHtml" class="mkd__desc mkd__desc--rich" v-html="descHtml"></div>
                  <div v-else-if="d.description" class="mkd__desc">{{ d.description }}</div>
                  <ElEmpty v-else description="服务商还没写介绍，看看「系统结构」" :image-size="60" />
                  <div v-if="d.depends?.length" class="mkd__depends">
                    <b>依赖</b>：装这个之前需要先有
                    <ElTag v-for="(x, i) in d.depends" :key="i" size="small" effect="plain" class="ml-4px">{{ x.title ?? x.code ?? x.product_code }}</ElTag>
                  </div>
                  <div v-if="d.categories.length || d.tags.length" class="mkd__tags">
                    <ElTag v-for="c in d.categories" :key="`c${c.id}`" size="small" effect="plain">{{ c.name }}</ElTag>
                    <ElTag v-for="x in d.tags" :key="`t${x.id}`" size="small" type="info" effect="plain">{{ x.name }}</ElTag>
                  </div>
                </template>

                <MarketStructureViewer v-else-if="t.name === 'structure'" :inventory="inv" section="all" />
                <MarketStructureViewer v-else-if="t.name === 'flow'" :inventory="inv" section="flow" />
                <MarketStructureViewer v-else-if="t.name === 'prints'" :inventory="inv" section="prints" />
                <MarketStructureViewer v-else-if="t.name === 'tools'" :inventory="inv" section="tools" />

                <template v-else-if="t.name === 'bundle'">
                  <p class="mk-muted mb-8px">一次买齐；已经拥有的子项按分摊价从总价里抵扣（确认订单页会逐行列出）。</p>
                  <div class="mkd__bundle">
                    <div v-for="b in d.bundle_items ?? []" :key="b.child.code" class="mkd__bundle-item" @click="openChild(b.child)">
                      <ElTag size="small" :type="productTypeMeta(b.child.product_type).tone" effect="light">{{ productTypeMeta(b.child.product_type).label }}</ElTag>
                      <b>{{ b.child.title }}</b>
                      <small v-if="b.qty > 1">× {{ b.qty }}</small>
                      <span class="mkd__spacer" />
                      <ElTag v-if="b.is_core" size="small" effect="plain">核心</ElTag>
                      <ElTag v-if="!b.required" size="small" type="info" effect="plain">可选</ElTag>
                      <ElTag v-if="b.owned" size="small" type="success" effect="plain">已拥有，抵扣</ElTag>
                      <MarketStatusTag v-if="b.child.product_type === 'SERVICE' && !features.on('service_products')" :meta="SERVICE_PENDING" />
                    </div>
                  </div>
                </template>

                <template v-else-if="t.name === 'service'">
                  <ElAlert v-if="servicePending" type="info" :closable="false" :title="`待开通：${SERVICE_PENDING.desc}`" class="mb-12px" />
                  <div v-for="s in d.skus" :key="s.id" class="mkd__svc">
                    <h4>{{ s.name }} <small class="mk-muted">{{ pricingModeText(s.pricing_mode) }}</small></h4>
                    <ElTimeline v-if="milestones(s).length">
                      <ElTimelineItem v-for="(m, i) in milestones(s)" :key="i" :timestamp="m.days ? `约 ${m.days} 天` : ''">
                        <b>{{ m.name }}</b>
                        <span v-if="m.ratio_bp" class="mk-muted ml-6px">付款 {{ (m.ratio_bp / 100).toFixed(0) }}%</span>
                        <p v-if="m.deliverables" class="mk-muted">交付：{{ m.deliverables }}</p>
                      </ElTimelineItem>
                    </ElTimeline>
                    <p v-else class="mk-muted">一次交付；验收通过后结算，验收期内可提出整改。</p>
                  </div>
                </template>

                <ReviewsPanel v-else-if="t.name === 'reviews'" :code="code" :owned="Boolean(owned)" />
                <QaPanel v-else-if="t.name === 'qa'" :code="code" />

                <template v-else-if="t.name === 'versions'">
                  <ElTimeline>
                    <ElTimelineItem v-for="v in d.versions" :key="v.id" :timestamp="formatDate(v.released_at ?? '')" placement="top">
                      <b>v{{ v.version }}</b>
                      <ElTag v-if="v.is_major" size="small" type="warning" effect="plain" class="ml-6px">大版本</ElTag>
                      <p class="mkd__changelog">{{ v.changelog || '无更新说明' }}</p>
                    </ElTimelineItem>
                  </ElTimeline>
                </template>
              </ElTabPane>
            </ElTabs>
          </section>
        </div>

        <!-- 右栏 -->
        <aside class="mkd__side">
          <section class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">出品方</h3>
            </div>
            <div class="mkd__partner">
              <span class="mkd__partner-logo">{{ ownerName.slice(0, 1) }}</span>
              <div>
                <b>{{ ownerName }}</b>
                <p class="mk-muted">{{ ownerName === '平台官方' ? '平台自营，售后由平台直接处理' : '平台认证服务商，售后先由服务商处理，48 小时没回应可转平台' }}</p>
              </div>
            </div>
            <ElButton v-if="ownerSubjectId" class="w-full mt-10px" @click="openPartner">进入服务商主页</ElButton>
          </section>

          <section v-if="similar.length" class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">看了又看</h3>
            </div>
            <div class="mkd__side-list">
              <MarketProductCard v-for="p in similar" :key="p.code" :product="p" compact />
            </div>
          </section>
          <section v-if="alsoBought.length" class="mk-card">
            <div class="mk-card__head">
              <h3 class="mk-card__title">买了还买</h3>
            </div>
            <div class="mkd__side-list">
              <MarketProductCard v-for="p in alsoBought" :key="p.code" :product="p" compact />
            </div>
          </section>
        </aside>
      </div>

      <MarketPurchaseRequestDialog v-model="prOpen" :items="items()" :title="d.title + (sku ? ` · ${sku.name}` : '')" />
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkd {
  &__head {
    display: flex;
    gap: 18px;
    align-items: flex-start;
    background:
      radial-gradient(circle at 95% 0%, rgba(99, 102, 241, 0.12), transparent 40%),
      var(--el-bg-color);
  }

  &__icon {
    display: grid;
    flex: 0 0 72px;
    place-items: center;
    width: 72px;
    height: 72px;
    overflow: hidden;
    border-radius: 18px;
    font-size: 28px;
    font-weight: 700;
    color: #fff;
    background: linear-gradient(135deg, #3b5bfd, #8b5cf6);

    &.is-success {
      background: linear-gradient(135deg, #10b981, #0ea5e9);
    }

    &.is-warning {
      background: linear-gradient(135deg, #f59e0b, #f97316);
    }

    &.is-danger {
      background: linear-gradient(135deg, #ef4444, #ec4899);
    }

    &.is-info {
      background: linear-gradient(135deg, #64748b, #0ea5e9);
    }

    img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }
  }

  &__info {
    flex: 1;
    min-width: 0;
  }

  &__title-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;

    h1 {
      margin: 0;
      font-size: 22px;
      font-weight: 700;
    }
  }

  &__sub {
    margin: 6px 0 0;
    font-size: 13px;
    color: var(--el-text-color-regular);
  }

  &__meta {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 18px;
    margin-top: 10px;
    font-size: 13px;
    color: var(--el-text-color-secondary);

    a {
      color: var(--el-color-primary);
      cursor: pointer;
    }
  }

  &__rate {
    display: inline-flex;
    align-items: center;
    gap: 4px;
  }

  &__counts {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 12px;

    span {
      padding: 3px 10px;
      border-radius: 12px;
      font-size: 12px;
      color: var(--el-text-color-regular);
      background: var(--el-fill-color-light);
    }

    b {
      color: var(--el-color-primary);
    }
  }

  &__tools {
    display: flex;
    gap: 8px;
  }

  &__body {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 300px;
    gap: 16px;

    @media (max-width: 1100px) {
      grid-template-columns: 1fr;
    }
  }

  &__main,
  &__side {
    display: flex;
    flex-direction: column;
    gap: 16px;
    min-width: 0;
  }

  &__skus,
  &__price-row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 14px;
  }

  &__label {
    flex: 0 0 40px;
    padding-top: 6px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__sku-list {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
  }

  &__sku {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    min-width: 140px;
    padding: 8px 12px;
    border: 1px solid var(--el-border-color);
    border-radius: 8px;
    background: var(--el-bg-color);
    cursor: pointer;
    text-align: left;

    b {
      font-size: 13px;
    }

    small {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    &.on {
      border-color: var(--el-color-primary);
      background: var(--el-color-primary-light-9);
      box-shadow: 0 0 0 1px var(--el-color-primary) inset;
    }
  }

  &__price {
    font-size: 24px;
    font-weight: 700;
    color: var(--el-color-danger);
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 16px;

    .el-button + .el-button {
      margin-left: 0;
    }
  }

  &__media {
    display: flex;
    gap: 10px;
    overflow-x: auto;
    margin-bottom: 14px;
  }

  &__shot {
    flex: 0 0 240px;
    height: 150px;
    border-radius: 8px;
    border: 1px solid var(--el-border-color-extra-light);
  }

  &__desc {
    font-size: 14px;
    line-height: 1.8;
    white-space: pre-wrap;
    color: var(--el-text-color-regular);
  }

  &__desc--rich {
    white-space: normal;

    :deep(h2),
    :deep(h3),
    :deep(h4) {
      margin: 12px 0 6px;
      font-size: 15px;
      font-weight: 600;
    }

    :deep(p) {
      margin: 6px 0;
    }

    :deep(ul),
    :deep(ol) {
      padding-left: 20px;
    }
  }

  &__depends,
  &__tags {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    margin-top: 14px;
    font-size: 13px;
  }

  &__bundle {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  &__bundle-item {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 8px;
    border: 1px solid var(--el-border-color-extra-light);
    cursor: pointer;

    &:hover {
      border-color: var(--el-color-primary-light-5);
    }
  }

  &__spacer {
    flex: 1;
  }

  &__svc h4 {
    margin: 0 0 10px;
  }

  &__changelog {
    margin: 4px 0 0;
    font-size: 13px;
    white-space: pre-wrap;
    color: var(--el-text-color-regular);
  }

  &__partner {
    display: flex;
    gap: 12px;

    p {
      margin: 4px 0 0;
      line-height: 1.6;
    }
  }

  &__partner-logo {
    display: grid;
    flex: 0 0 40px;
    place-items: center;
    width: 40px;
    height: 40px;
    border-radius: 50%;
    font-weight: 700;
    color: #fff;
    background: linear-gradient(135deg, #22c55e, #0ea5e9);
  }

  &__side-list {
    display: flex;
    flex-direction: column;
    gap: 10px;
  }
}
</style>
