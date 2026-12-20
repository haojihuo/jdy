<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElCheckbox,
  ElEmpty,
  ElIcon,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElTag,
} from 'element-plus';
import { Search } from '@element-plus/icons-vue';
import { fetchMarketCategories, searchMarket } from '@/service/api/market';
import MarketProductCard from '@/components/market/market-product-card.vue';
import { PRODUCT_TYPE } from '@/components/market/market-dict';
import { handleMarketError } from '@/components/market/use-market-error';
import ZeroPaths from '../modules/zero-paths.vue';
import CompareDialog from './modules/compare-dialog.vue';

/**
 * 分类与搜索（M1 §6.2 / §6.3）：类目、类型、价格、免费、行业、服务商筛选；排序；字段名命中；「我能直接装」（预检过滤）；
 * 对比最多 4 个；零结果给三条路并记进需求热词（MB 侧 miss）。筛选条件全部同步到地址栏，能分享、能后退。
 */
defineOptions({ name: 'AppMarketSearch' });

const route = useRoute();
const router = useRouter();

const SORTS: { value: NonNullable<Api.Market.SearchQuery['sort']>; label: string }[] = [
  { value: 'composite', label: '综合' },
  { value: 'sales', label: '销量' },
  { value: 'newest', label: '最新' },
  { value: 'rating', label: '评分' },
  { value: 'price_asc', label: '价格从低到高' },
  { value: 'price_desc', label: '价格从高到低' },
];

const INDUSTRIES = ['制造', '建筑工程', '物业', '医疗', '教育', '零售', '物流', '能源化工', '政府与公共', '通用'];

const categories = ref<Api.Market.Category[]>([]);
const loading = ref(false);
const result = ref<Api.Market.SearchResult | null>(null);

const q = reactive({
  q: '',
  cat: '' as string,
  type: '' as string,
  industry: '',
  free: false,
  installable: false,
  price_min: undefined as number | undefined,
  price_max: undefined as number | undefined,
  partner: '' as string,
  sort: 'composite' as NonNullable<Api.Market.SearchQuery['sort']>,
  page: 1,
  per_page: 24,
});
const input = ref('');

function fromQuery() {
  const s = route.query;
  const str = (v: unknown) => (typeof v === 'string' ? v : '');
  q.q = str(s.q);
  input.value = q.q;
  q.cat = str(s.cat);
  q.type = str(s.type);
  q.industry = str(s.industry);
  q.free = s.free === '1';
  q.installable = s.installable === '1';
  q.price_min = s.price_min ? Number(s.price_min) : undefined;
  q.price_max = s.price_max ? Number(s.price_max) : undefined;
  q.partner = str(s.partner);
  q.sort = (str(s.sort) as typeof q.sort) || 'composite';
  q.page = Number(s.page) || 1;
}

function toQuery(): Record<string, string> {
  const out: Record<string, string> = {};
  if (q.q) out.q = q.q;
  if (q.cat) out.cat = q.cat;
  if (q.type) out.type = q.type;
  if (q.industry) out.industry = q.industry;
  if (q.free) out.free = '1';
  if (q.installable) out.installable = '1';
  if (q.price_min !== undefined && q.price_min !== null) out.price_min = String(q.price_min);
  if (q.price_max !== undefined && q.price_max !== null) out.price_max = String(q.price_max);
  if (q.partner) out.partner = q.partner;
  if (q.sort !== 'composite') out.sort = q.sort;
  if (q.page > 1) out.page = String(q.page);
  return out;
}

function apply(resetPage = true) {
  if (resetPage) q.page = 1;
  router.replace({ query: toQuery() }).catch(() => undefined);
}

async function load() {
  loading.value = true;
  try {
    result.value = await searchMarket({
      q: q.q || undefined,
      cat: q.cat || undefined,
      type: q.type || undefined,
      industry: q.industry || undefined,
      free: q.free ? 1 : undefined,
      installable: q.installable ? 1 : undefined,
      // 价格筛选按元输入，接口按分
      price_min: q.price_min !== undefined && q.price_min !== null ? Math.round(q.price_min * 100) : undefined,
      price_max: q.price_max !== undefined && q.price_max !== null ? Math.round(q.price_max * 100) : undefined,
      partner: q.partner || undefined,
      sort: q.sort,
      page: q.page,
      per_page: q.per_page,
    });
  } catch (e) {
    result.value = null;
    handleMarketError(e, '搜索失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => route.query,
  () => {
    if (route.name !== 'app-market_search') return;
    fromQuery();
    load();
  },
);

onMounted(() => {
  fromQuery();
  load();
  fetchMarketCategories()
    .then((list) => {
      categories.value = list;
    })
    .catch(() => undefined);
});

function doSearch() {
  q.q = input.value.trim();
  apply();
}

function pickCat(id: string) {
  q.cat = q.cat === id ? '' : id;
  apply();
}

const flatCats = computed(() => {
  const out: { id: string; name: string; parent?: string }[] = [];
  categories.value.forEach((c) => {
    out.push({ id: String(c.id), name: c.name });
    (c.children ?? []).forEach((x) => out.push({ id: String(x.id), name: x.name, parent: String(c.id) }));
  });
  return out;
});
const topCats = computed(() => flatCats.value.filter((c) => !c.parent));
const subCats = computed(() => {
  if (!q.cat) return [];
  const cur = flatCats.value.find((c) => c.id === q.cat);
  const root = cur?.parent ?? q.cat;
  return flatCats.value.filter((c) => c.parent === root);
});
const activeRoot = computed(() => flatCats.value.find((c) => c.id === q.cat)?.parent ?? q.cat);
const catName = computed(() => flatCats.value.find((c) => c.id === q.cat)?.name ?? '');

const hasFilter = computed(
  () => Boolean(q.cat || q.type || q.industry || q.free || q.installable || q.partner) || q.price_min !== undefined || q.price_max !== undefined,
);

function resetFilters() {
  Object.assign(q, { cat: '', type: '', industry: '', free: false, installable: false, price_min: undefined, price_max: undefined, partner: '' });
  apply();
}

// —— 对比（≤ 4）——
const compareList = ref<Api.Market.ProductCard[]>([]);
const compareOpen = ref(false);
const comparedCodes = computed(() => new Set(compareList.value.map((p) => p.code)));

function toggleCompare(p: Api.Market.ProductCard, checked: boolean) {
  if (checked) {
    if (compareList.value.length >= 4) {
      ElMessage.warning('最多对比 4 个，先去掉一个');
      return;
    }
    if (!comparedCodes.value.has(p.code)) compareList.value.push(p);
  } else {
    compareList.value = compareList.value.filter((x) => x.code !== p.code);
  }
}

function onPage(p: number) {
  q.page = p;
  apply(false);
}

const items = computed(() => result.value?.items ?? []);
const empty = computed(() => !loading.value && result.value !== null && items.value.length === 0);
</script>

<template>
  <div class="mk-page mks">
    <section class="mk-card mks__bar">
      <ElInput v-model="input" size="large" clearable placeholder="搜应用、模板、字段名，比如「隐患等级」" class="mks__input" @keyup.enter="doSearch" @clear="doSearch">
        <template #prefix>
          <ElIcon><Search /></ElIcon>
        </template>
        <template #append>
          <ElButton type="primary" @click="doSearch">搜索</ElButton>
        </template>
      </ElInput>

      <div class="mks__row">
        <span class="mks__label">分类</span>
        <div class="mks__chips">
          <button type="button" :class="{ on: !q.cat }" @click="pickCat('')">全部</button>
          <button v-for="c in topCats" :key="c.id" type="button" :class="{ on: activeRoot === c.id }" @click="pickCat(c.id)">{{ c.name }}</button>
        </div>
      </div>
      <div v-if="subCats.length" class="mks__row">
        <span class="mks__label" />
        <div class="mks__chips mks__chips--sub">
          <button v-for="c in subCats" :key="c.id" type="button" :class="{ on: q.cat === c.id }" @click="pickCat(c.id)">{{ c.name }}</button>
        </div>
      </div>
      <div class="mks__row">
        <span class="mks__label">类型</span>
        <ElRadioGroup v-model="q.type" size="small" @change="apply()">
          <ElRadioButton value="">全部</ElRadioButton>
          <ElRadioButton v-for="(m, k) in PRODUCT_TYPE" :key="k" :value="k">{{ m.label }}</ElRadioButton>
        </ElRadioGroup>
      </div>
      <div class="mks__row">
        <span class="mks__label">更多</span>
        <div class="mks__more">
          <ElSelect v-model="q.industry" clearable placeholder="行业" size="small" class="w-130px" @change="apply()">
            <ElOption v-for="i in INDUSTRIES" :key="i" :label="i" :value="i" />
          </ElSelect>
          <span class="mks__price">
            <ElInputNumber v-model="q.price_min" :min="0" :controls="false" size="small" placeholder="最低 ¥" class="w-90px" />
            <span>—</span>
            <ElInputNumber v-model="q.price_max" :min="0" :controls="false" size="small" placeholder="最高 ¥" class="w-90px" />
            <ElButton size="small" @click="apply()">确定</ElButton>
          </span>
          <ElCheckbox v-model="q.free" @change="apply()">只看免费</ElCheckbox>
          <ElCheckbox v-model="q.installable" @change="apply()">
            我能直接装
          </ElCheckbox>
          <ElButton v-if="hasFilter" link type="primary" size="small" @click="resetFilters">清空筛选</ElButton>
        </div>
      </div>
    </section>

    <section class="mk-card">
      <div class="mks__head">
        <div class="mks__summary">
          <template v-if="result">
            <span v-if="q.q">「{{ q.q }}」</span>
            <span v-if="catName">{{ catName }}</span>
            共 <b>{{ result.total }}</b> 个结果
            <ElTag v-if="q.installable" size="small" type="success" effect="plain">已按你的企业预检过滤</ElTag>
          </template>
        </div>
        <ElRadioGroup v-model="q.sort" size="small" @change="apply()">
          <ElRadioButton v-for="s in SORTS" :key="s.value" :value="s.value">{{ s.label }}</ElRadioButton>
        </ElRadioGroup>
      </div>

      <ElSkeleton v-if="loading" :rows="6" animated />
      <template v-else-if="items.length">
        <div class="mk-grid">
          <MarketProductCard
            v-for="p in items"
            :key="p.code"
            :product="p"
            comparable
            :compared="comparedCodes.has(p.code)"
            @compare="(c) => toggleCompare(p, c)"
          />
        </div>
        <div class="mk-pager">
          <ElPagination
            background
            layout="total, prev, pager, next"
            :total="result?.total ?? 0"
            :page-size="q.per_page"
            :current-page="q.page"
            @current-change="onPage"
          />
        </div>
      </template>
      <div v-else-if="empty" class="mks__zero">
        <ElEmpty :image-size="80" :description="q.q ? `没找到和「${q.q}」相关的应用` : '这个条件下还没有应用'">
          <ElButton v-if="hasFilter" @click="resetFilters">去掉筛选再看看</ElButton>
        </ElEmpty>
        <ZeroPaths :keyword="q.q" />
      </div>
      <ElEmpty v-else description="搜索暂时不可用，稍后再试" />
    </section>

    <!-- 对比浮条 -->
    <transition name="el-fade-in">
      <div v-if="compareList.length" class="mks__compare">
        <span>已选 {{ compareList.length }} / 4：</span>
        <ElTag v-for="p in compareList" :key="p.code" closable size="small" @close="toggleCompare(p, false)">{{ p.title }}</ElTag>
        <ElButton type="primary" size="small" :disabled="compareList.length < 2" @click="compareOpen = true">开始对比</ElButton>
        <ElButton link size="small" @click="compareList = []">清空</ElButton>
      </div>
    </transition>

    <CompareDialog v-model="compareOpen" :products="compareList" />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mks {
  &__bar {
    display: flex;
    flex-direction: column;
    gap: 12px;
  }

  &__input {
    max-width: 680px;
  }

  &__row {
    display: flex;
    align-items: flex-start;
    gap: 12px;
  }

  &__label {
    flex: 0 0 40px;
    padding-top: 4px;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  &__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;

    button {
      padding: 3px 12px;
      border: 1px solid transparent;
      border-radius: 14px;
      font-size: 13px;
      background: var(--el-fill-color-light);
      color: var(--el-text-color-regular);
      cursor: pointer;

      &.on,
      &:hover {
        border-color: var(--el-color-primary-light-5);
        color: var(--el-color-primary);
        background: var(--el-color-primary-light-9);
      }
    }

    &--sub button {
      font-size: 12px;
      background: transparent;
    }
  }

  &__more {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
  }

  &__price {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: var(--el-text-color-placeholder);
  }

  &__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 14px;
  }

  &__summary {
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    color: var(--el-text-color-secondary);

    b {
      color: var(--el-color-primary);
    }
  }

  &__zero {
    display: flex;
    flex-direction: column;
    gap: 8px;
  }

  &__compare {
    position: sticky;
    bottom: 12px;
    z-index: 5;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    padding: 10px 16px;
    border-radius: 12px;
    border: 1px solid var(--el-color-primary-light-7);
    background: var(--el-bg-color-overlay);
    box-shadow: 0 6px 20px rgba(59, 91, 253, 0.12);
    font-size: 13px;
  }
}
</style>
