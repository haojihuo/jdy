<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import type { CatalogQuery, MarketItem, MarketKind, MineItem, StatusResult } from '@/service/api/site-market';
import { isSiteMarketMock, siteMarketApi, siteMarketErrorInfo, siteMarketErrorText } from '@/service/api/site-market';
import { websiteApi } from '@/service/api/website';
import ItemCard from './components/item-card.vue';
import ItemDetail from './components/item-detail.vue';
import { licenseTag, primaryAction } from './components/theme-market-view';

/**
 * Q5 · 企业端「官网 → 主题与区块市场」（契约 product/29 §1 Q5、J1、J4）。
 *
 * - 主题 / 区块：平台官方 + 服务商上架的（market `TEMPLATE` 子类型 site_theme / site_section），筛选、在自己站点上试穿；
 * - 购买 / 领取：跳应用市场商品详情下单（不在这里算钱），回来「刷新授权」；
 * - 应用：主题 → 换掉草稿主题（发布后对外生效）；区块 → 放进编辑器「添加区块」列表；
 * - 授权过期（J4）：顶部列出草稿里用到的过期主题 / 区块，发布会被拦下，直到续费或更换。
 */
defineOptions({ name: 'WebsiteThemeMarket' });

const router = useRouter();

const tab = ref<MarketKind | 'mine'>('theme');
const filters = reactive<Omit<CatalogQuery, 'kind'>>({ q: '', price: '', owner: '' });
const loading = ref(false);
const loadError = ref('');
const items = ref<MarketItem[]>([]);
const marketLive = ref(true);
const partnerEnabled = ref(true);
const hasSite = ref(false);
const mine = ref<MineItem[]>([]);
const mineLoading = ref(false);
const status = ref<StatusResult | null>(null);
const busyKey = ref('');
const detailOpen = ref(false);
const current = ref<MarketItem | null>(null);
const mock = isSiteMarketMock();

async function loadCatalog(): Promise<void> {
  if (tab.value === 'mine') return;
  loading.value = true;
  loadError.value = '';
  try {
    const api = await siteMarketApi();
    const r = await api.catalog({ kind: tab.value, ...filters });
    items.value = r.items;
    marketLive.value = r.market_live;
    partnerEnabled.value = r.partner_items_enabled;
    hasSite.value = r.site !== null;
    if (current.value) current.value = r.items.find((i) => i.kind === current.value?.kind && i.key === current.value?.key) ?? current.value;
  } catch (e) {
    loadError.value = siteMarketErrorText(e, '加载失败');
    items.value = [];
  } finally {
    loading.value = false;
  }
}

async function loadMine(): Promise<void> {
  mineLoading.value = true;
  try {
    mine.value = await (await siteMarketApi()).mine();
  } catch (e) {
    ElMessage.error(siteMarketErrorText(e, '加载已拥有列表失败'));
  } finally {
    mineLoading.value = false;
  }
}

async function loadStatus(): Promise<void> {
  try {
    status.value = await (await siteMarketApi()).status();
  } catch {
    status.value = null;
  }
}

async function refreshLicenses(): Promise<void> {
  try {
    mine.value = await (await siteMarketApi()).refresh();
    ElMessage.success('授权已刷新');
  } catch (e) {
    ElMessage.error(siteMarketErrorText(e, '刷新失败'));
  }
  await Promise.all([loadCatalog(), loadStatus()]);
}

let timer: ReturnType<typeof setTimeout> | null = null;
watch(
  () => [filters.q, filters.price, filters.owner],
  () => {
    if (timer) clearTimeout(timer);
    timer = setTimeout(loadCatalog, 300);
  },
);
watch(tab, (t) => {
  if (t === 'mine') loadMine();
  else loadCatalog();
});

onMounted(() => {
  loadCatalog();
  loadStatus();
});

function open(item: MarketItem): void {
  current.value = item;
  detailOpen.value = true;
}

function goMarket(code: string | null): void {
  if (!code) {
    ElMessage.warning('这个素材还没有在应用市场上架');
    return;
  }
  router.push({ name: 'app-market_detail' as never, query: { code } }).catch(() => undefined);
}

/** 主题落库：服务端能直接换就换；否则用企业端 PATCH /website/site/settings（S1 校验 + 乐观锁） */
async function patchThemeClientSide(theme: string): Promise<void> {
  const w = await websiteApi();
  const bundle = await w.getSite();
  if (!bundle) throw new Error('还没有开通官网');
  await w.patchSettings({ theme }, bundle.site.revision);
}

async function act(item: MarketItem): Promise<void> {
  const a = primaryAction(item);
  if (a === 'buy' || a === 'claim' || a === 'renew') {
    goMarket(item.product_code);
    return;
  }
  if (a !== 'apply' && a !== 'add-to-editor') return;
  if (a === 'apply') {
    if (!hasSite.value) {
      ElMessage.warning('还没有开通官网，开通后再应用主题');
      return;
    }
    try {
      await ElMessageBox.confirm(`把草稿的主题换成「${item.title}」？配色、字体按新主题重新套用，页面内容不变；发布后才对访客生效。`, '应用主题', {
        confirmButtonText: '应用',
        cancelButtonText: '取消',
      });
    } catch {
      return;
    }
  }
  busyKey.value = `${item.kind}:${item.key}`;
  try {
    const api = await siteMarketApi();
    const r = await api.apply({ kind: item.kind, key: item.key });
    if (r.client_patch) await patchThemeClientSide(r.client_patch.theme);
    ElMessage.success(item.kind === 'theme' ? '已应用到草稿，去「发布与版本」发布后生效' : '已放进编辑器，在「页面编辑 → 添加区块」里可以找到');
    await Promise.all([loadCatalog(), loadStatus()]);
  } catch (e) {
    const info = siteMarketErrorInfo(e);
    if (info.code === 'SITE_MARKET_LICENSE_REQUIRED' && typeof info.data?.product_code === 'string') {
      ElMessage.warning(siteMarketErrorText(e));
      goMarket(info.data.product_code);
      return;
    }
    ElMessage.error(siteMarketErrorText(e, '应用失败'));
  } finally {
    busyKey.value = '';
  }
}

async function removeFromEditor(item: { key: string; title: string }): Promise<void> {
  try {
    await ElMessageBox.confirm(`从「添加区块」列表移除「${item.title}」？已经放在页面里的区块不受影响。`, '移出编辑器', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await (await siteMarketApi()).removeEditorSection(item.key);
    ElMessage.success('已移除');
    await Promise.all([loadCatalog(), tab.value === 'mine' ? loadMine() : Promise.resolve()]);
  } catch (e) {
    ElMessage.error(siteMarketErrorText(e, '移除失败'));
  }
}

function mineAct(row: MineItem): void {
  const it = items.value.find((i) => i.kind === row.kind && i.key === row.key);
  if (it) {
    open(it);
    return;
  }
  tab.value = row.kind;
}

const problems = computed(() => status.value?.problems ?? []);
const kindText = (k: MarketKind) => (k === 'theme' ? '主题' : '区块');
</script>

<template>
  <div class="tm-page">
    <div class="tm-head">
      <div>
        <h2>主题与区块市场</h2>
        <p class="sub">平台官方和服务商做的整站主题、页面区块：先在自己的站点上试穿，满意再到应用市场购买或领取，然后一键应用。</p>
      </div>
      <div class="actions">
        <ElButton :icon="Refresh" @click="refreshLicenses">刷新授权</ElButton>
        <ElButton @click="router.push({ name: 'app-market_home' as never }).catch(() => undefined)">去应用市场</ElButton>
      </div>
    </div>

    <ElAlert v-if="mock" class="mb" type="info" :closable="false" title="演示数据（本机切到了 mock 模式）" />
    <ElAlert v-if="problems.length" class="mb" type="error" :closable="false" show-icon title="以下主题 / 区块的授权已失效：已发布的页面暂不受影响，但续费或更换之前不能再次发布">
      <ul class="tm-problems">
        <li v-for="p in problems" :key="`${p.kind}:${p.key}`">
          {{ p.message }}
          <ElButton v-if="p.product_code" link type="primary" @click="goMarket(p.product_code)">去续费</ElButton>
        </li>
      </ul>
    </ElAlert>
    <ElAlert v-if="!partnerEnabled" class="mb" type="info" :closable="false" title="服务商主题与区块暂未开放，目前只显示平台官方的。" />
    <ElAlert v-else-if="!marketLive && tab !== 'mine'" class="mb" type="warning" :closable="false" title="应用市场暂时连不上，只显示已同步到本地的主题与区块。" />

    <ElTabs v-model="tab">
      <ElTabPane label="整站主题" name="theme" />
      <ElTabPane label="页面区块" name="section" />
      <ElTabPane label="已拥有" name="mine" />
    </ElTabs>

    <template v-if="tab !== 'mine'">
      <div class="tm-filters">
        <ElInput v-model="filters.q" :prefix-icon="Search" clearable placeholder="搜索名称、描述、服务商" style="width: 260px" />
        <ElSelect v-model="filters.price" style="width: 140px">
          <ElOption label="全部价格" value="" />
          <ElOption label="免费" value="free" />
          <ElOption label="收费" value="paid" />
          <ElOption label="已拥有" value="owned" />
        </ElSelect>
        <ElSelect v-model="filters.owner" style="width: 140px">
          <ElOption label="全部出品方" value="" />
          <ElOption label="平台官方" value="official" />
          <ElOption label="服务商" value="partner" />
        </ElSelect>
      </div>
      <ElAlert v-if="loadError" type="error" :closable="false" :title="loadError" class="mb">
        <ElButton size="small" @click="loadCatalog">重试</ElButton>
      </ElAlert>
      <ElSkeleton v-if="loading && !items.length" :rows="6" animated />
      <ElEmpty v-else-if="!items.length && !loadError" description="没有符合条件的主题 / 区块" />
      <div v-else class="tm-grid">
        <ItemCard v-for="it in items" :key="`${it.kind}:${it.key}`" :item="it" :busy="busyKey === `${it.kind}:${it.key}`" @open="open" @act="act" />
      </div>
    </template>

    <template v-else>
      <ElTable v-loading="mineLoading" :data="mine" empty-text="还没有购买或领取过主题 / 区块">
        <ElTableColumn label="名称" min-width="180">
          <template #default="{ row }">
            <ElTag size="small" effect="plain" class="mr">{{ kindText(row.kind) }}</ElTag>{{ row.title }}
          </template>
        </ElTableColumn>
        <ElTableColumn label="出品方" width="120">
          <template #default="{ row }">{{ row.official ? '平台官方' : '服务商' }}</template>
        </ElTableColumn>
        <ElTableColumn label="版本" prop="version" width="90" />
        <ElTableColumn label="授权" width="200">
          <template #default="{ row }">
            <ElTag v-if="licenseTag(row.license)" :type="licenseTag(row.license)!.type" size="small">{{ licenseTag(row.license)!.text }}</ElTag>
            <span v-else>—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="编辑器" width="100">
          <template #default="{ row }">{{ row.kind === 'section' ? (row.in_editor ? '已放入' : '未放入') : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="230" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="mineAct(row)">查看 / 应用</ElButton>
            <ElButton v-if="row.kind === 'section' && row.in_editor" link @click="removeFromEditor(row)">移出编辑器</ElButton>
            <ElButton v-if="row.product_code && row.license.state !== 'ACTIVE'" link type="warning" @click="goMarket(row.product_code)">续费</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>

    <ItemDetail v-model="detailOpen" :item="current" :has-site="hasSite" :busy="busyKey !== ''" @act="act" @remove="removeFromEditor" />
  </div>
</template>

<style scoped>
.tm-page {
  padding: 16px;
}
.tm-head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.tm-head h2 {
  margin: 0;
  font-size: 18px;
}
.sub {
  margin: 4px 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.actions {
  display: flex;
  gap: 8px;
}
.mb {
  margin-bottom: 12px;
}
.mr {
  margin-right: 6px;
}
.tm-problems {
  margin: 4px 0 0;
  padding-left: 18px;
}
.tm-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 12px;
}
.tm-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(230px, 1fr));
  gap: 14px;
}
</style>
