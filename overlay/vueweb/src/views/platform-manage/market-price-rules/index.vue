<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  ElBadge,
  ElButton,
  ElEmpty,
  ElInput,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  vLoading,
} from 'element-plus';
import { Plus, Refresh, Search } from '@element-plus/icons-vue';
import { formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  RULE_FIELD_FALLBACK,
  RULE_LAYERS,
  RULE_STATUS,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  layerName,
} from '@/components/market-seller';
import { fetchCategories, fetchPriceExceptions, fetchPriceRules, fetchRuleFields } from '@/service/api/market-admin';
import RuleEditor from './modules/rule-editor.vue';
import RuleSimulator from './modules/rule-simulator.vue';
import DualQueue from './modules/dual-queue.vue';
import { scopeSummary } from './modules/rule-utils';

/**
 * 平台管理 · 定价规则（契约 §8 platform-manage_market-price-rules；M2 §4、§4.6）。
 *
 * 规则：左栏层级树（L0 全局 → L6 单品特批 + LC 营销活动，节点显示规则数与冲突红点）、中栏规则列表、右栏按字段注册表动态渲染的编辑表单。
 * 另有试算器、伙伴视角预览、单品特批队列、双人审核待办四个标签。
 * 规则引擎、字段注册表、版本与双人审批在 MB（market-service Pricing 模块，第 2 波并行开发）；注册表接口不可用时用 seller-dict 的兜底表渲染。
 */
defineOptions({ name: 'PlatformManageMarketPriceRules' });

const tab = ref('rules');
const loading = ref(false);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const rules = ref<Api.MarketAdmin.PriceRule[]>([]);
const fields = ref<Api.MarketAdmin.RuleField[]>([]);
const categories = ref<Api.MarketAdmin.Category[]>([]);
const layer = ref('L0');
const keyword = ref('');
const current = ref<Api.MarketAdmin.PriceRule | null>(null);
const creating = ref(false);

async function loadFields() {
  try {
    const list = await fetchRuleFields();
    if (list.length) {
      fields.value = list;
      return;
    }
  } catch {
    // 注册表接口未就绪：用兜底（M2 §4.2 全集），保存时以后端校验为准
  }
  fields.value = RULE_FIELD_FALLBACK.map((f) => ({ ...f }));
}

async function load() {
  loading.value = true;
  try {
    const res = await fetchPriceRules({ per_page: 500 });
    rules.value = res.items;
    off.value = { off: false };
    if (current.value) current.value = rules.value.find((r) => r.id === current.value!.id) ?? null;
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '加载定价规则失败');
  } finally {
    loading.value = false;
  }
}

const layerStats = computed(() =>
  RULE_LAYERS.map((l) => {
    const list = rules.value.filter((r) => r.layer === l.value);
    return { ...l, count: list.length, conflict: list.some((r) => r.conflict), pending: list.some((r) => r.status === 'PENDING_APPROVAL') };
  }),
);

const list = computed(() => {
  const k = keyword.value.trim().toLowerCase();
  return rules.value
    .filter((r) => r.layer === layer.value)
    .filter((r) => !k || `${r.code} ${r.name}`.toLowerCase().includes(k))
    .sort((a, b) => (b.priority ?? 0) - (a.priority ?? 0));
});

function pickLayer(l: string) {
  layer.value = l;
  current.value = null;
  creating.value = false;
}

function pick(r: Api.MarketAdmin.PriceRule) {
  current.value = r;
  creating.value = false;
}

function create() {
  current.value = null;
  creating.value = true;
}

function onSaved(r: Api.MarketAdmin.PriceRule) {
  creating.value = false;
  current.value = r;
  load();
}

// ---------------- 特批队列 ----------------
const exLoading = ref(false);
const exceptions = ref<Record<string, any>[]>([]);
const exOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadExceptions() {
  exLoading.value = true;
  try {
    exceptions.value = (await fetchPriceExceptions({ per_page: 100 })).items;
    exOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) exOff.value = f;
    else handleSellerError(e, '加载特批队列失败');
  } finally {
    exLoading.value = false;
  }
}

function newException() {
  tab.value = 'rules';
  pickLayer('L6');
  creating.value = true;
}

function onTab(name: string | number) {
  if (name === 'exceptions' && !exceptions.value.length) loadExceptions();
}

onMounted(() => {
  loadFields();
  load();
  fetchCategories()
    .then((c) => {
      categories.value = c;
    })
    .catch(() => {});
});
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>定价规则</h2>
        <p>8 层作用域逐字段合并：上层锁定后下层只能收紧，只有单品特批可破锁（双人）。规则发布、回滚、停用都需另一位平台管理员审批。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </div>

    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane label="规则" name="rules">
        <SellerFeatureOff v-if="off.off" :feature="featureName(off.feature) || '定价规则'" :not-ready="off.notReady" @retry="load" />
        <div v-else class="rules-layout">
          <!-- 左：层级树 -->
          <div class="pp-card layers">
            <div
              v-for="l in layerStats"
              :key="l.value"
              class="layer"
              :class="{ 'is-active': layer === l.value }"
              @click="pickLayer(l.value)"
            >
              <div class="layer__name">
                <code>{{ l.value }}</code> {{ l.label }}
                <ElBadge v-if="l.conflict" is-dot type="danger" class="layer__dot" />
              </div>
              <div class="layer__meta">
                <span class="ms-sub">{{ l.desc }}</span>
                <ElTag size="small" round :type="l.pending ? 'warning' : 'info'">{{ l.count }}</ElTag>
              </div>
            </div>
          </div>

          <!-- 中：列表 -->
          <div class="pp-card rules-list">
            <div class="ms-toolbar">
              <ElInput v-model="keyword" placeholder="编码 / 名称" clearable :prefix-icon="Search" />
              <span class="ms-toolbar__grow" />
              <ElButton type="primary" :icon="Plus" @click="create">新建{{ layerName(layer) }}规则</ElButton>
            </div>
            <ElTable v-loading="loading" :data="list" size="small" highlight-current-row border @row-click="pick">
              <ElTableColumn label="规则" min-width="170">
                <template #default="{ row }">
                  <div class="rule-name">
                    {{ row.name }}
                    <ElTag v-if="row.conflict" type="danger" size="small">冲突</ElTag>
                  </div>
                  <code class="ms-sub">{{ row.code }}</code>
                </template>
              </ElTableColumn>
              <ElTableColumn label="作用域" min-width="160">
                <template #default="{ row }"><span class="ms-sub">{{ scopeSummary(row.scope, categories) }}</span></template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="96">
                <template #default="{ row }">
                  <SellerStatusTag :map="RULE_STATUS" :value="row.status" />
                  <div class="ms-sub">v{{ row.version ?? 1 }}</div>
                </template>
              </ElTableColumn>
              <ElTableColumn label="生效期" width="130">
                <template #default="{ row }">
                  <span class="ms-sub">{{ formatDate(row.effective_from) }}<br />~ {{ row.effective_to ? formatDate(row.effective_to) : '长期' }}</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="最后修改" width="130">
                <template #default="{ row }">
                  <span class="ms-sub">{{ row.updated_by_name ?? row.created_by ?? '—' }}<br />{{ formatDateTime(row.updated_at) }}</span>
                </template>
              </ElTableColumn>
            </ElTable>
          </div>

          <!-- 右：编辑 -->
          <div class="pp-card rules-editor">
            <RuleEditor
              v-if="current || creating"
              :key="current?.id ?? `new-${layer}`"
              :rule="current"
              :layer="layer"
              :fields="fields"
              :categories="categories"
              @saved="onSaved"
              @changed="load"
            />
            <ElEmpty v-else description="选择一条规则编辑，或新建" :image-size="80" />
          </div>
        </div>
      </ElTabPane>

      <ElTabPane label="试算器" name="simulate" lazy>
        <RuleSimulator mode="simulate" :categories="categories" />
      </ElTabPane>

      <ElTabPane label="伙伴视角预览" name="preview" lazy>
        <RuleSimulator mode="preview" :categories="categories" />
      </ElTabPane>

      <ElTabPane label="单品特批" name="exceptions" lazy>
        <div class="pp-card">
          <div class="pp-card__head">
            <h3 class="pp-card__title">单品特批（L6 破锁） <small>必须写原因、有效期 ≤ 180 天、另一位平台管理员审批</small></h3>
            <div>
              <ElButton size="small" :loading="exLoading" @click="loadExceptions">刷新</ElButton>
              <ElButton size="small" type="primary" @click="newException">发起特批</ElButton>
            </div>
          </div>
          <SellerFeatureOff v-if="exOff.off" :feature="featureName(exOff.feature) || '单品特批'" :not-ready="exOff.notReady" @retry="loadExceptions" />
          <ElTable v-else v-loading="exLoading" :data="exceptions" size="small" border>
            <ElTableColumn label="商品" min-width="180">
              <template #default="{ row }">{{ row.product_title ?? `#${row.product_id ?? row.scope?.product_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="破锁字段" min-width="200">
              <template #default="{ row }">
                <span class="ms-mono">{{ Object.keys(row.constraints ?? {}).join('、') || row.fields || '—' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="原因" min-width="180" prop="reason" />
            <ElTableColumn label="有效期" width="180">
              <template #default="{ row }">{{ formatDate(row.effective_from) }} ~ {{ formatDate(row.effective_to) }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }"><SellerStatusTag :map="RULE_STATUS" :value="row.status" /></template>
            </ElTableColumn>
            <ElTableColumn label="发起 / 审批" width="120">
              <template #default="{ row }">{{ row.created_by ?? '—' }} / {{ row.approved_by ?? '—' }}</template>
            </ElTableColumn>
          </ElTable>
        </div>
      </ElTabPane>

      <ElTabPane label="双人待办" name="dual" lazy>
        <DualQueue :kind-prefixes="['PRICE']" title="定价相关的双人审核" @changed="load" />
      </ElTabPane>
    </ElTabs>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.rules-layout {
  display: grid;
  grid-template-columns: 220px minmax(300px, 4fr) minmax(420px, 6fr);
  gap: 12px;
  align-items: start;

  @media (max-width: 1400px) {
    grid-template-columns: 200px minmax(0, 1fr);

    .rules-editor {
      grid-column: 1 / -1;
    }
  }
}

.layers {
  padding: 8px;
}

.layer {
  padding: 8px 10px;
  border-radius: 8px;
  cursor: pointer;

  &:hover {
    background: var(--el-fill-color-light);
  }

  &.is-active {
    background: var(--el-color-primary-light-9);
    box-shadow: inset 3px 0 0 var(--el-color-primary);
  }

  &__name {
    display: flex;
    align-items: center;
    gap: 4px;
    font-weight: 600;

    code {
      color: var(--el-color-primary);
    }
  }

  &__dot {
    margin-left: 2px;
  }

  &__meta {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 4px;
    margin-top: 2px;
  }
}

.rule-name {
  display: flex;
  align-items: center;
  gap: 4px;
  font-weight: 600;
}

.rules-editor {
  max-height: calc(100vh - 220px);
  overflow: auto;
}
</style>
