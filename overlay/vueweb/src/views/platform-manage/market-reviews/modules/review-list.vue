<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElButton,
  ElDrawer,
  ElInput,
  ElMessage,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
  vLoading,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatDateTime, remainingDays } from '@/components/billing/billing-format';
import {
  PRODUCT_TYPES,
  SOURCE_TYPES,
  SellerFeatureOff,
  SellerStatusTag,
  VERSION_STATUS,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
  optionsOf,
} from '@/components/market-seller';
import { fetchReviewTasks } from '@/service/api/market-admin';
import ReviewDetail from './review-detail.vue';

/**
 * 平台管理 · 上架审核工作台（契约 §8 platform-manage_market-reviews；M2 §2.4、§7.2；契约 §7.3）。
 *
 * 队列按 SLA 到期时间升序（机审 10 分钟、试装 30 分钟、人审 2 个工作日 / 小版本 4 工作小时，后端给 sla_due_at）；
 * 标出小 / 大版本、来源、相似度、伙伴、提交时间。点开右侧抽屉看详情并操作，先「认领」避免两人同审。
 * 后端为 MB（market-service Listing 模块，第 2 波并行开发）；接口未就绪时显示占位。
 */
defineOptions({ name: 'MarketReviewList' });

const route = useRoute();

const loading = ref(false);
const rows = ref<Api.MarketAdmin.ReviewTask[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
// MB 只按 status（必填，缺省 MANUAL）/ level / flag 过滤，按 SLA 排序
const query = reactive({ status: 'MANUAL', stage: '', product_type: '', q: '', page: 1, per_page: 20 });

const STAGE_OPTIONS = [
  { value: '', label: '全部级别' },
  { value: 'MAJOR', label: '大版本' },
  { value: 'MINOR', label: '小版本' },
  { value: 'MATERIAL', label: '仅资料变更' },
];

async function load() {
  loading.value = true;
  try {
    const res = await fetchReviewTasks({ status: query.status, level: query.stage || undefined, page: query.page, per_page: query.per_page });
    // 后端已按 SLA 排序；商品类型、关键词后端不支持，对当前页筛
    const kw = query.q.trim();
    rows.value = res.items.filter(
      (r) =>
        (!query.product_type || r.product_type === query.product_type) &&
        (!kw || String(r.product_title ?? '').includes(kw) || String(r.partner_id ?? '') === kw),
    );
    total.value = res.total;
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '加载审核队列失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  query.page = 1;
  load();
}

const currentId = ref<number | null>(null);
const drawer = ref(false);

function open(row: Api.MarketAdmin.ReviewTask) {
  currentId.value = row.id;
  drawer.value = true;
}


function onDone() {
  ElMessage.success('已处理');
  drawer.value = false;
  load();
}

/** 这张审核单已作废：提示由详情给，这里只关掉并重读 */
function onStale() {
  drawer.value = false;
  load();
}

function slaText(row: Api.MarketAdmin.ReviewTask) {
  if (!row.sla_due_at) return '—';
  const ts = Date.parse(String(row.sla_due_at).replace(' ', 'T'));
  if (!Number.isFinite(ts)) return formatDateTime(row.sla_due_at);
  const mins = Math.round((ts - Date.now()) / 60000);
  if (mins < 0) return `已超时 ${Math.abs(mins) >= 60 ? `${Math.round(Math.abs(mins) / 60)} 小时` : `${Math.abs(mins)} 分钟`}`;
  if (mins < 60) return `${mins} 分钟内`;
  if (mins < 60 * 48) return `${Math.round(mins / 60)} 小时内`;
  return `${remainingDays(row.sla_due_at)} 天内`;
}

function slaOver(row: Api.MarketAdmin.ReviewTask) {
  const ts = Date.parse(String(row.sla_due_at ?? '').replace(' ', 'T'));
  return Number.isFinite(ts) && ts < Date.now();
}

const overdueCount = computed(() => rows.value.filter(slaOver).length);

onMounted(() => {
  load();
  const id = Number(route.query.id);
  if (id) {
    currentId.value = id;
    drawer.value = true;
  }
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>上架审核</h2>
        <p>机审 → 试装 → 人审；版本 ≥ 2 加升级演练，结构查重 ≥ 85% 转人工。审核中旧版本照常销售。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </div>

    <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '上架审核'" :not-ready="off.notReady" @retry="load" />

    <div v-else class="pp-card">
      <div class="ms-toolbar">
        <ElSelect v-model="query.status" @change="search">
          <ElOption value="MANUAL" label="待人审" />
          <ElOption value="RUNNING" label="机审 / 试装中" />
          <ElOption value="SIGNING" label="签名中" />
          <ElOption value="SIGN_FAILED" label="签名失败" />
          <ElOption value="RELEASED" label="已发布" />
          <ElOption value="REJECTED" label="已驳回" />
          <ElOption value="WITHDRAWN" label="已撤回" />
        </ElSelect>
        <ElSelect v-model="query.stage" @change="search">
          <ElOption v-for="o in STAGE_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
        <ElSelect v-model="query.product_type" clearable placeholder="商品类型" @change="search">
          <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
        <ElInput v-model="query.q" placeholder="商品名 / 伙伴" clearable :prefix-icon="Search" @keyup.enter="search" @clear="search" />
        <span class="ms-toolbar__grow" />
        <ElTag v-if="overdueCount" type="danger" effect="plain">{{ overdueCount }} 条已超 SLA</ElTag>
      </div>

      <ElTable v-loading="loading" :data="rows" size="small" border @row-dblclick="open">
        <ElTableColumn label="SLA" width="120">
          <template #default="{ row }">
            <span :class="{ 'is-over': slaOver(row) }" class="sla">{{ slaText(row) }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="商品" min-width="220">
          <template #default="{ row }">
            <div class="title">{{ row.product_title || `#${row.product_id}` }}</div>
            <div class="ms-sub">{{ labelOf(PRODUCT_TYPES, row.product_type) }} · v{{ row.version }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="版本级别" width="110">
          <template #default="{ row }">
            <ElTooltip :content="row.diff_score !== null && row.diff_score !== undefined ? `结构差异 ${Math.round(row.diff_score * 100)}%` : '首版或未计算'">
              <ElTag v-if="row.is_major === false" type="success" size="small">小版本</ElTag>
              <ElTag v-else type="danger" size="small" effect="plain">大版本</ElTag>
            </ElTooltip>
          </template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="120">
          <template #default="{ row }">{{ labelOf(SOURCE_TYPES, row.source_type) }}</template>
        </ElTableColumn>
        <ElTableColumn label="相似度" width="100">
          <template #default="{ row }">
            <ElTag
              v-if="row.similarity !== null && row.similarity !== undefined"
              :type="row.similarity >= 0.95 ? 'danger' : row.similarity >= 0.85 ? 'warning' : 'info'"
              size="small"
            >
              {{ Math.round(row.similarity * 100) }}%
            </ElTag>
            <span v-else class="ms-sub">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="伙伴" min-width="140">
          <template #default="{ row }">{{ row.partner_name || (row.partner_id ? `#${row.partner_id}` : '平台自营') }}</template>
        </ElTableColumn>
        <ElTableColumn label="阶段" width="110">
          <template #default="{ row }"><SellerStatusTag :map="VERSION_STATUS" :value="row.stage || row.status" /></template>
        </ElTableColumn>
        <ElTableColumn label="提交时间" width="150">
          <template #default="{ row }">{{ formatDateTime(row.submitted_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="140" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="open(row)">审核</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="ms-pager">
        <ElPagination
          v-model:current-page="query.page"
          v-model:page-size="query.per_page"
          :total="total"
          layout="total, prev, pager, next, sizes"
          :page-sizes="[20, 50, 100]"
          @current-change="load"
          @size-change="search"
        />
      </div>
    </div>

    <ElDrawer v-model="drawer" size="72%" title="审核详情" destroy-on-close>
      <ReviewDetail :task-id="currentId" @done="onDone" @stale="onStale" />
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.title {
  font-weight: 600;
}

.sla {
  font-size: 12px;

  &.is-over {
    color: var(--el-color-danger);
    font-weight: 600;
  }
}
</style>
