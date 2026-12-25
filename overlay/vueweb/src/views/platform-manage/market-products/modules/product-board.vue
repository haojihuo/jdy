<script setup lang="ts">
import { computed, onActivated, onMounted, reactive, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElEmpty,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Filter, Plus, Refresh, Search } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { PRICING_MODES, PRODUCT_STATUS, PRODUCT_TYPES, SellerFeatureOff, SellerStatusTag, isFeatureOff, labelOf, optionsOf } from '@/components/market-seller';
import { HOLD_KINDS, ProductActionDialog, countText, governError, governErrorText } from '@/components/market-govern';
import { fetchCategories, fetchTags } from '@/service/api/market-admin';
import { fetchBoardFacets, fetchBoardOwners, fetchBoardProduct, fetchProductBoard, notifyPartner } from '@/service/api/market-govern';
import type { BoardFacets, BoardRow } from '@/service/api/market-govern';
import CreateDialogs from './create-dialogs.vue';
import ProductDrawer from './product-drawer.vue';
import RowActions from './row-actions.vue';
import { blankFilter, boardParams, filterProblem, hasFilter, moreCount, priceText, visibleQuick } from './board-rules';
import type { QuickKey, RowButton } from './board-rules';

/** 商品列表（样子照 product/58 原型图；条件、按钮照契约 product/61 §4） */
defineOptions({ name: 'ProductBoard' });

const route = useRoute();

const filter = reactive(blankFilter());
const quick = ref<QuickKey>('all');
/** 手机宽度默认收起，免得把列表挤到下面 */
const advanced = ref(window.innerWidth >= 768);
const more = ref(false);
const sort = ref('updated:desc');
const page = ref(1);
const perPage = ref(20);

const facets = ref<BoardFacets | null>(null);
const rows = ref<BoardRow[]>([]);
const total = ref(0);
const loading = ref(false);
const loaded = ref(false);
const error = ref('');
const off = ref<{ off: boolean; notReady?: boolean }>({ off: false });
const chips = computed(() => visibleQuick(facets.value, quick.value, advanced.value && more.value));
const filtered = computed(() => hasFilter(filter, quick.value));
const moreN = computed(() => moreCount(filter));

let seq = 0;
async function load() {
  const problem = filterProblem(filter);
  const params = problem ? null : boardParams(filter, quick.value);
  const n = ++seq;
  error.value = problem;
  if (!params) {
    rows.value = [];
    total.value = 0;
    loading.value = false;
    loaded.value = true;
    return;
  }
  loading.value = true;
  try {
    const r = await fetchProductBoard({ ...params, sort: sort.value, page: page.value, per_page: perPage.value });
    if (n !== seq) return;
    rows.value = r.items;
    total.value = r.total;
    off.value = { off: false };
    // 最后一页的删光了，往前翻一页
    if (!r.items.length && page.value > 1 && r.total > 0) {
      page.value = Math.max(1, Math.ceil(r.total / perPage.value));
      load();
    }
  } catch (e) {
    if (n !== seq) return;
    off.value = isFeatureOff(e);
    if (!off.value.off) error.value = governErrorText(e, '商品没读到，请再试一次');
  } finally {
    if (n === seq) {
      loading.value = false;
      loaded.value = true;
    }
  }
}
/** 数量读不到就不显示数字，不影响列表 */
async function loadFacets() {
  facets.value = await fetchBoardFacets().catch(() => null);
}
function refresh() {
  load();
  loadFacets();
}
function search() {
  page.value = 1;
  load();
}
function pickQuick(k: QuickKey) {
  quick.value = k;
  search();
}
function reset() {
  Object.assign(filter, blankFilter());
  quick.value = 'all';
  search();
}

// 选一下就查；手打的字等停下来再查
const { q: _q, ...choices } = blankFilter();
watch(() => Object.keys(choices).map((k) => JSON.stringify(filter[k as keyof typeof choices])), search);
let typing: ReturnType<typeof setTimeout> | undefined;
watch(
  () => filter.q,
  () => {
    clearTimeout(typing);
    typing = setTimeout(search, 350);
  },
);

// 「更多条件」第一次打开才去读类目、标签
const cats = ref<{ id: number; name: string }[]>([]);
const tags = ref<{ id: number; name: string }[]>([]);
watch(more, async (v) => {
  if (!v || cats.value.length) return;
  const [c, t] = await Promise.all([fetchCategories({ kind: 'BACK' }).catch(() => []), fetchTags().catch(() => [])]);
  cats.value = c;
  tags.value = t as { id: number; name: string }[];
});
const owners = ref<{ id: number; name: string }[]>([]);
const ownersLoading = ref(false);
async function searchOwners(q: string) {
  ownersLoading.value = true;
  const list = await fetchBoardOwners(q).catch(() => []);
  // 已选的人不在这次结果里也要留着，不然会变成一串编号
  const keep = owners.value.filter((o) => filter.owner_ids.includes(o.id) && !list.some((x) => x.id === o.id));
  owners.value = [...keep, ...list];
  ownersLoading.value = false;
}

// ---------------- 详情、操作 ----------------
const drawerId = ref<number | null>(null);
const drawerTab = ref('info');
const drawer = ref<InstanceType<typeof ProductDrawer> | null>(null);
function open(id: number, tab = 'info') {
  drawerTab.value = tab;
  drawerId.value = id;
}

const dialog = reactive({ open: false, action: '', mode: 'direct' as 'direct' | 'request', product: null as BoardRow | null, versions: [] as { id: number; version: string }[] });
const recalling = ref(0);
async function act(row: BoardRow, b: RowButton) {
  if (b.key === 'notify_partner') {
    tellPartner(row);
    return;
  }
  if (b.key === 'edit' || b.key === 'submit') {
    // 提交审核要先看缺什么、菜单顺序对不对，都在详情里（第 4 条做的那一块）
    open(row.id);
    return;
  }
  let versions: { id: number; version: string }[] = [];
  if (b.key === 'recall') {
    if (recalling.value) return;
    recalling.value = row.id;
    try {
      const d = await fetchBoardProduct(row.id);
      versions = (d.versions ?? []).filter((v: any) => ['RELEASED', 'SUPERSEDED'].includes(v.review_status));
    } catch (e) {
      error.value = governErrorText(e, '版本没读到，请再试一次');
      return;
    } finally {
      recalling.value = 0;
    }
  }
  Object.assign(dialog, { open: true, action: b.key, mode: b.mode, product: row, versions });
}
async function tellPartner(row: BoardRow) {
  try {
    await ElMessageBox.prompt('伙伴会收到站内通知，商品本身不变。同一个商品一小时最多发 5 条。', `通知伙伴「${row.title}」`, {
      inputType: 'textarea',
      inputPlaceholder: '例如：请补上使用说明和截图',
      confirmButtonText: '发送',
      cancelButtonText: '取消',
      closeOnClickModal: false,
      inputValidator: (v) => {
        const n = [...String(v ?? '').trim()].length;
        return n < 2 ? '至少写 2 个字' : n > 500 ? '最多 500 个字' : true;
      },
      // 没发成时弹窗留着，写的字不丢
      beforeClose: async (action, box, done) => {
        if (action !== 'confirm') {
          done();
          return;
        }
        if (box.confirmButtonLoading) return;
        box.confirmButtonLoading = true;
        try {
          const r = await notifyPartner(row.id, String(box.inputValue).trim());
          ElMessage.success(r?.already ? '刚才已经发过同样的内容，没有重复发' : '已通知伙伴');
          done();
        } catch (e) {
          governError(e, '没有发出去，请再试一次');
        } finally {
          box.confirmButtonLoading = false;
        }
      },
    });
  } catch {
    // 取消
  }
}

function changed() {
  refresh();
  drawer.value?.reload();
}

const creator = ref<InstanceType<typeof CreateDialogs> | null>(null);

onMounted(() => {
  refresh();
  const id = Number(route.query.id);
  if (id > 0) open(id);
});
onActivated(() => {
  if (loaded.value) refresh();
});

const STATUS_OPTIONS = optionsOf(PRODUCT_STATUS);
const SORTS = [
  ['updated:desc', '最近更新'],
  ['listed:desc', '最近上架'],
  ['installs:desc', '使用企业最多'],
  ['orders:desc', '订单最多'],
  ['gmv:desc', '成交额最高'],
  ['price:desc', '价格从高到低'],
  ['price:asc', '价格从低到高'],
];
</script>

<template>
  <SellerFeatureOff v-if="off.off" feature="商品管理" :not-ready="off.notReady" @retry="refresh" />
  <div v-else class="pbd">
    <div class="pbd__top">
      <ElInput v-model="filter.q" class="pbd__q" :prefix-icon="Search" clearable placeholder="名称、编码或编号" aria-label="搜索商品" @keyup.enter="search" />
      <ElButton :icon="Filter" :aria-expanded="advanced" @click="advanced = !advanced">高级筛选{{ !advanced && moreN ? `（${moreN}）` : '' }}</ElButton>
      <span class="pbd__grow" />
      <ElButton type="primary" :icon="Plus" @click="creator?.create()">新建自营商品</ElButton>
      <ElButton @click="creator?.pack()">从系统一键打包</ElButton>
    </div>

    <div class="pbd__chips" role="group" aria-label="快捷筛选">
      <button v-for="c in chips" :key="c.key" type="button" class="pbd__chip" :class="{ 'is-on': quick === c.key }" :aria-pressed="quick === c.key" @click="pickQuick(c.key)">
        {{ c.label }}<span v-if="typeof facets?.[c.key] === 'number'"> {{ facets?.[c.key] }}</span>
      </button>
    </div>

    <div v-show="advanced" class="pbd__adv">
      <div class="pbd__grid">
        <label>归属<ElSelect v-model="filter.owner"><ElOption value="" label="全部" /><ElOption value="platform" label="平台自营" /><ElOption value="partner" label="合作伙伴" /></ElSelect></label>
        <label>商品类型<ElSelect v-model="filter.type"><ElOption value="" label="全部" /><ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" /></ElSelect></label>
        <label>状态<ElSelect v-model="filter.status"><ElOption value="" label="全部" /><ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" /></ElSelect></label>
        <label>价格<ElSelect v-model="filter.price"><ElOption value="" label="全部" /><ElOption value="free" label="免费" /><ElOption value="paid" label="付费" /></ElSelect></label>
        <label>使用企业数<ElSelect v-model="filter.installs_min"><ElOption :value="0" label="不限" /><ElOption :value="1" label="1 家以上" /><ElOption :value="10" label="10 家以上" /></ElSelect></label>
        <label>待审批<ElSelect v-model="filter.pending"><ElOption :value="false" label="不限" /><ElOption :value="true" label="有待审批" /></ElSelect></label>
      </div>
      <ElButton link type="primary" :aria-expanded="more" @click="more = !more">{{ more ? '收起更多条件' : `更多条件${moreN ? `（已选 ${moreN} 项）` : ''}` }}</ElButton>
      <div v-if="more" class="pbd__grid">
        <label>指定伙伴<ElSelect v-model="filter.owner_ids" multiple collapse-tags filterable remote :remote-method="searchOwners" :loading="ownersLoading" placeholder="输入伙伴名称" @visible-change="(v: boolean) => v && !owners.length && searchOwners('')"><ElOption v-for="o in owners" :key="o.id" :value="o.id" :label="o.name" /></ElSelect></label>
        <label>类目<ElSelect v-model="filter.category_ids" multiple collapse-tags filterable placeholder="全部"><ElOption v-for="o in cats" :key="o.id" :value="o.id" :label="o.name" /></ElSelect></label>
        <label>标签<ElSelect v-model="filter.tag_ids" multiple collapse-tags filterable placeholder="全部"><ElOption v-for="o in tags" :key="o.id" :value="o.id" :label="o.name" /></ElSelect></label>
        <label>收费方式<ElSelect v-model="filter.pricing_modes" multiple collapse-tags placeholder="全部"><ElOption v-for="o in optionsOf(PRICING_MODES)" :key="o.value" :value="o.value" :label="o.label" /></ElSelect></label>
        <label>上架审核<ElSelect v-model="filter.review"><ElOption value="" label="不限" /><ElOption value="none" label="没有提交过" /><ElOption value="reviewing" label="审核中" /><ElOption value="rejected" label="被驳回" /><ElOption value="release_failed" label="发布失败" /></ElSelect></label>
        <label>版本<ElSelect v-model="filter.version"><ElOption value="" label="不限" /><ElOption value="none" label="还没有版本" /><ElOption value="pending_release" label="有版本等发布" /><ElOption value="current_recalled" label="现用版本已召回" /></ElSelect></label>
        <label>有问题的<ElSelect v-model="filter.issues" multiple collapse-tags placeholder="不限"><ElOption value="after_sale" label="有售后" /><ElOption value="case" label="有投诉举报" /><ElOption value="price" label="价格要调整" /><ElOption value="material" label="资料不全" /></ElSelect></label>
        <label>标价（元）<span class="pbd__range"><ElInputNumber v-model="filter.price_min" :min="0" :controls="false" placeholder="最低" aria-label="最低价" /><ElInputNumber v-model="filter.price_max" :min="0" :controls="false" placeholder="最高" aria-label="最高价" /></span></label>
        <label>订单数至少<ElInputNumber v-model="filter.orders_min" :min="0" :precision="0" :controls="false" placeholder="不限" /></label>
        <label>成交额至少（元）<ElInputNumber v-model="filter.gmv_min" :min="0" :controls="false" placeholder="不限" /></label>
        <label>评分至少<ElInputNumber v-model="filter.rating_min" :min="0" :max="5" :step="0.5" :controls="false" placeholder="不限" /></label>
        <label>首次上架日期<ElDatePicker v-model="filter.listed" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" /></label>
        <label>更新日期<ElDatePicker v-model="filter.updated" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" /></label>
        <label class="pbd__switch">只看已删除的<ElSwitch v-model="filter.deleted" /></label>
      </div>
    </div>

    <div class="pbd__bar">
      <span aria-live="polite">共 {{ total }} 个商品</span>
      <ElButton v-if="filtered" link type="primary" @click="reset">清空条件</ElButton>
      <span class="pbd__grow" />
      <ElSelect v-model="sort" class="pbd__sort" size="small" aria-label="排序" @change="search"><ElOption v-for="[v, l] in SORTS" :key="v" :value="v" :label="l" /></ElSelect>
      <ElButton size="small" :icon="Refresh" :loading="loading" @click="refresh">刷新</ElButton>
    </div>

    <ElAlert v-if="error" type="error" show-icon :closable="false" :title="error"><ElButton size="small" :loading="loading" @click="refresh">再读一次</ElButton></ElAlert>

    <ElTable v-loading="loading" :data="rows" row-key="id" @row-click="(r: BoardRow) => open(r.id)">
      <template #empty><ElEmpty v-if="loaded && !loading && !error" :image-size="72" :description="filtered ? '没有符合条件的商品' : '还没有商品，可以点右上角「新建自营商品」'" /><span v-else>&nbsp;</span></template>
      <ElTableColumn label="商品" min-width="200">
        <template #default="{ row }">
          <button type="button" class="pbd__name" @click.stop="open(row.id)">{{ row.title }}</button>
          <div class="pbd__sub">{{ row.code }}<template v-if="filter.type === ''"> · {{ labelOf(PRODUCT_TYPES, row.product_type) }}</template></div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="归属" min-width="120">
        <template #default="{ row }">{{ row.owner?.is_platform ? '平台自营' : row.owner?.name || `伙伴 ${row.owner?.id ?? ''}` }}<div v-if="!row.owner?.is_platform" class="pbd__sub">合作伙伴</div></template>
      </ElTableColumn>
      <ElTableColumn label="状态" min-width="120">
        <template #default="{ row }">
          <ElTag v-if="row.deleted_at" type="info" size="small">已删除</ElTag>
          <SellerStatusTag v-else :map="PRODUCT_STATUS" :value="row.status" />
          <div v-if="row.deleted_at" class="pbd__sub">{{ formatDateTime(row.deleted_at) }}</div>
          <div v-else-if="row.hold" class="pbd__sub">{{ HOLD_KINDS[row.hold.kind] ?? '平台限制' }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="价格" min-width="90"><template #default="{ row }">{{ priceText(row, formatCents) }}</template></ElTableColumn>
      <ElTableColumn label="使用企业" min-width="90"><template #default="{ row }">{{ countText(row.installs, '家') }}</template></ElTableColumn>
      <ElTableColumn label="操作" width="250"><template #default="{ row }"><RowActions :row="row" @act="(b) => act(row, b)" /></template></ElTableColumn>
    </ElTable>
    <div v-if="total > 20" class="pbd__pager">
      <ElPagination v-model:current-page="page" v-model:page-size="perPage" :total="total" :page-sizes="[20, 50, 100]" layout="prev, pager, next, sizes" @current-change="load" @size-change="search" />
    </div>

    <ProductDrawer ref="drawer" v-model:product-id="drawerId" v-model:tab="drawerTab" @changed="refresh" @act="act" />
    <CreateDialogs ref="creator" @changed="refresh" @open="open" />
    <ProductActionDialog v-model="dialog.open" :product="dialog.product" :action="dialog.action" :mode="dialog.mode" :versions="dialog.versions" :is-platform="Boolean(dialog.product?.owner?.is_platform)" @done="changed" @stale="changed" />
  </div>
</template>

<style scoped lang="scss">
.pbd {
  display: flex;
  flex-direction: column;
  gap: 12px;

  &__top,
  &__bar,
  &__chips {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
  }

  &__top .el-button + .el-button {
    margin-left: 0;
  }

  &__q {
    width: min(320px, 100%);
  }

  &__grow {
    flex: 1;
  }

  &__chip {
    padding: 4px 12px;
    border: 1px solid var(--el-border-color);
    border-radius: 16px;
    background: var(--el-bg-color);
    color: var(--el-text-color-regular);
    font-size: 13px;
    line-height: 20px;
    cursor: pointer;

    &:hover {
      border-color: var(--el-color-primary);
    }

    &.is-on {
      border-color: var(--el-color-primary);
      background: var(--el-color-primary-light-9);
      color: var(--el-color-primary);
    }
  }

  &__adv {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    padding: 12px;
    border-radius: 8px;
    background: var(--el-fill-color-lighter);
  }

  &__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(170px, 1fr));
    gap: 10px 12px;
    width: 100%;

    > label {
      display: flex;
      flex-direction: column;
      gap: 4px;
      min-width: 0;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    :deep(.el-input-number),
    :deep(.el-date-editor) {
      width: 100%;
    }
  }

  &__switch {
    align-items: flex-start;
  }

  &__range {
    display: flex;
    gap: 6px;
  }

  &__bar {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__sort {
    width: 140px;
  }

  &__name {
    padding: 0;
    border: 0;
    background: none;
    color: var(--el-text-color-primary);
    font: inherit;
    font-weight: 600;
    text-align: left;
    overflow-wrap: anywhere;
    cursor: pointer;

    &:hover {
      color: var(--el-color-primary);
    }
  }

  &__sub {
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
  }

  &__pager {
    display: flex;
    justify-content: flex-end;
  }
}

:deep(.el-table__row) {
  cursor: pointer;
}
</style>
