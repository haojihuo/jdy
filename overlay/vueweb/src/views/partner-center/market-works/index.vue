<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElMessage,
  ElOption,
  ElPagination,
  ElProgress,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Plus, Refresh, Upload } from '@element-plus/icons-vue';
import { formatDateTime, usagePercent } from '@/components/billing/billing-format';
import {
  BUILD_STATUS,
  LISTING_REASONS,
  PRODUCT_STATUS,
  PRODUCT_TYPES,
  SOURCE_TYPES,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
} from '@/components/market-seller';
import {
  fetchPartnerMarketOverview,
  fetchPartnerSources,
  fetchPartnerWorks,
  requestWorkConsent,
} from '@/service/api/market-partner';
import BuildWizard from './modules/build-wizard.vue';
import NewWorkDialog from './modules/new-work-dialog.vue';
import ProductVersions from './modules/product-versions.vue';

/**
 * 合作伙伴中心 · 作品与上架（契约 §8 partner-center_market-works；M2 §2、§7.1；M3 §9.3「伙伴端」）。
 *
 * 标签页：作品库（来源、商品状态、最近打包、客户同意）/ 可打包来源 / 版本与审核（进度、驳回定位、差异）。
 * 流程：新建作品（或从委托作品导入，C10）→ 打包向导（勾对象、角色归并、本地化、外链声明 → 扫描报告）→ 建版本 → 提审。
 * 商品资料（标题、截图、说明、承诺……）在隐藏页 partner-center_market-work-editor 编辑。
 *
 * 权限（M2 §1.3）：负责人 / 伙伴管理员 / 作品运营可以改；工程师只读；按 stats 回的 team_roles 判断，后端再校验（STAFF_FORBIDDEN）。
 * 后端 MB 第 2 波并行开发：接口不通（NOT_READY）或上架开关关闭（FEATURE_DISABLED）时整页给占位，不报红。
 */
defineOptions({ name: 'PartnerCenterMarketWorks' });

const route = useRoute();
const router = useRouter();

const tab = ref<'works' | 'sources' | 'versions'>('works');

// ---------------- 概况与闸门 ----------------
const overview = ref<Api.MarketPartner.Overview | null>(null);

const EDIT_ROLES = ['SUPER_ADMIN', 'OWNER', 'PARTNER_ADMIN', 'PRODUCT_OPS'];
/** 没拿到团队角色时不在前端拦（后端会拦），避免概况接口未就绪时整页变只读 */
const canEdit = computed(() => {
  const roles = overview.value?.team_roles;
  if (!Array.isArray(roles) || !roles.length) return true;
  return roles.some((r) => EDIT_ROLES.includes(String(r).toUpperCase()));
});
const readonly = computed(() => !canEdit.value);
const gateText = computed(() => {
  const r = overview.value?.gate_reason;
  if (!r) return '';
  return LISTING_REASONS[r] ?? r;
});

async function loadOverview() {
  try {
    overview.value = await fetchPartnerMarketOverview();
  } catch {
    overview.value = null; // 概况只是展示，失败不打扰
  }
}

// ---------------- 作品库 ----------------
const loading = ref(true);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const works = ref<Api.MarketPartner.Work[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = 20;
const filterStatus = ref('');

async function loadWorks() {
  loading.value = true;
  try {
    const r = await fetchPartnerWorks({ page: page.value, per_page: pageSize, product_status: filterStatus.value || undefined });
    works.value = r.items;
    total.value = r.total;
    off.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '读取作品库失败');
  } finally {
    loading.value = false;
  }
}

// ---------------- 来源 ----------------
const sources = ref<Api.MarketPartner.Source[]>([]);
const sourcesLoading = ref(false);
async function loadSources() {
  sourcesLoading.value = true;
  try {
    sources.value = await fetchPartnerSources();
  } catch (e) {
    sources.value = [];
    if (!isFeatureOff(e).off) handleSellerError(e, '读取可打包来源失败');
  } finally {
    sourcesLoading.value = false;
  }
}

watch(tab, (t) => {
  if (t === 'sources' && !sources.value.length) loadSources();
});

// ---------------- 弹窗 ----------------
const newOpen = ref(false);
const newMode = ref<'new' | 'import'>('new');
const presetSource = ref<Api.MarketPartner.Source | null>(null);

function openNew(mode: 'new' | 'import', source: Api.MarketPartner.Source | null = null) {
  newMode.value = mode;
  presetSource.value = source;
  newOpen.value = true;
}

const buildOpen = ref(false);
const buildProduct = ref<{ id: number; title: string } | null>(null);

function openBuild(w: { product_id?: number | null; name?: string; title?: string }) {
  if (!w.product_id) {
    ElMessage.warning('这个作品还没有商品草稿，请先在编辑器里补全资料');
    return;
  }
  buildProduct.value = { id: w.product_id, title: String(w.name ?? w.title ?? '') };
  buildOpen.value = true;
}

function onCreated(w: Api.MarketPartner.Work) {
  ElMessage.success('作品已创建，开始打包');
  loadWorks();
  openBuild(w);
}

// ---------------- 版本与审核 ----------------
const versionProductId = ref<number | null>(null);
const productOptions = computed(() =>
  works.value.filter((w) => w.product_id).map((w) => ({ id: Number(w.product_id), name: `${w.name}${w.last_version ? ` · v${w.last_version}` : ''}` })),
);
const versionsRef = ref<InstanceType<typeof ProductVersions>>();

function openVersions(w: Api.MarketPartner.Work) {
  if (!w.product_id) return;
  versionProductId.value = Number(w.product_id);
  tab.value = 'versions';
}

function onBuildDone() {
  loadWorks();
  versionsRef.value?.reload();
}

function resubmitCurrent() {
  const w = works.value.find((x) => Number(x.product_id) === versionProductId.value);
  openBuild(w ?? { product_id: versionProductId.value, name: '' });
}

// ---------------- 其他操作 ----------------
function edit(w: Api.MarketPartner.Work) {
  if (!w.product_id) return;
  router.push(`/partner-center/market-work-editor?id=${w.product_id}`);
}

const consentBusy = ref<number | null>(null);
async function askConsent(w: Api.MarketPartner.Work) {
  consentBusy.value = w.id;
  try {
    await requestWorkConsent(Number(w.work_id ?? w.id));
    ElMessage.success('已向客户发出同意请求（客户在企业端「作品复用同意」页处理）');
    loadWorks();
  } catch (e) {
    handleSellerError(e, '发起同意请求失败');
  } finally {
    consentBusy.value = null;
  }
}

const CONSENT_TAG: Record<string, { label: string; type: 'success' | 'warning' | 'danger' | 'info' }> = {
  AGREED: { label: '客户已同意', type: 'success' },
  PENDING: { label: '待客户同意', type: 'warning' },
  REJECTED: { label: '客户拒绝', type: 'danger' },
  EXPIRED: { label: '同意已失效', type: 'warning' },
  NONE: { label: '未请求同意', type: 'info' },
};

function needsConsent(w: Api.MarketPartner.Work) {
  return ['sandbox_work', 'delegation_work'].includes(w.source_type) && w.consent_status !== 'AGREED';
}

function reloadAll() {
  loadOverview();
  loadWorks();
  if (tab.value === 'sources') loadSources();
  versionsRef.value?.reload();
}

onMounted(() => {
  // 从其他页带 ?product= 进来时直接看该商品的版本与审核
  const pid = Number(route.query.product);
  if (pid) {
    versionProductId.value = pid;
    tab.value = 'versions';
  }
  loadOverview();
  loadWorks();
});
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>作品与上架</h2>
        <p>把本企业系统、AI 小工具或客户授权可复用的委托作品打包上架；审核期间旧版本照常销售。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="reloadAll">刷新</ElButton>
        <ElButton :icon="Upload" :disabled="readonly || off.off" @click="openNew('import')">从委托作品导入</ElButton>
        <ElButton type="primary" :icon="Plus" :disabled="readonly || off.off" @click="openNew('new')">新建作品</ElButton>
      </div>
    </header>

    <SellerFeatureOff
      v-if="off.off"
      :feature="off.notReady ? '作品与上架' : featureName(off.feature)"
      :not-ready="off.notReady"
      class="pp-card"
      @retry="reloadAll"
    />

    <template v-else>
      <section v-if="overview" class="pp-card">
        <ElAlert v-if="gateText" type="warning" :closable="false" show-icon :title="`暂时不能新上架：${gateText}`" class="mw-gate">
          <template v-if="overview.gate_reason === 'NOT_WHITELISTED'">
            <ElButton link type="primary" @click="router.push('/partner-center/market-apply')">去申请上架资格</ElButton>
          </template>
        </ElAlert>
        <ElAlert v-if="readonly" type="info" :closable="false" show-icon title="你在伙伴团队里是只读角色：可以查看作品与审核进度，不能打包、提审。" class="mw-gate" />
        <div class="ms-stats">
          <div class="ms-stat">
            <div class="ms-stat__label">上架名额（在售 + 审核中 + 下架未满 30 天）</div>
            <div class="ms-stat__value">{{ overview.listings_used ?? 0 }} / {{ overview.listings_limit ?? '—' }}</div>
            <ElProgress
              v-if="overview.listings_limit"
              :percentage="usagePercent(overview.listings_used, overview.listings_limit)"
              :show-text="false"
              :stroke-width="6"
            />
          </div>
          <div class="ms-stat">
            <div class="ms-stat__label">组合包名额</div>
            <div class="ms-stat__value">{{ overview.bundles_used ?? 0 }} / {{ overview.bundles_limit ?? '—' }}</div>
          </div>
          <div class="ms-stat">
            <div class="ms-stat__label">可参与联合组合</div>
            <div class="ms-stat__value">{{ overview.joint_used ?? 0 }} / {{ overview.joint_limit ?? '—' }}</div>
          </div>
          <div class="ms-stat" :class="overview.whitelisted ? 'is-good' : 'is-warn'">
            <div class="ms-stat__label">上架白名单</div>
            <div class="ms-stat__value">{{ overview.whitelisted ? '已进入' : '未进入' }}</div>
            <div class="ms-stat__hint">市场目前为邀请制，草稿不受限</div>
          </div>
        </div>
      </section>

      <section class="pp-card">
        <ElTabs v-model="tab">
          <ElTabPane label="作品库" name="works">
            <div class="ms-toolbar">
              <ElSelect v-model="filterStatus" clearable placeholder="商品状态" @change="(page = 1), loadWorks()">
                <ElOption v-for="(v, k) in PRODUCT_STATUS" :key="k" :value="k" :label="v.label" />
              </ElSelect>
            </div>
            <ElSkeleton v-if="loading" :rows="6" animated />
            <ElEmpty v-else-if="!works.length" description="还没有作品：点右上角「新建作品」开始">
              <ElButton type="primary" :disabled="readonly" @click="openNew('new')">新建作品</ElButton>
            </ElEmpty>
            <template v-else>
              <ElTable :data="works" size="default">
                <ElTableColumn label="作品" min-width="220">
                  <template #default="{ row }">
                    <div class="mw-name">{{ row.name }}</div>
                    <div class="ms-sub">
                      {{ labelOf(SOURCE_TYPES, row.source_type) }}<template v-if="row.source_name"> · {{ row.source_name }}</template>
                      <template v-if="row.product_type"> · {{ labelOf(PRODUCT_TYPES, row.product_type) }}</template>
                    </div>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="商品状态" width="120">
                  <template #default="{ row }">
                    <SellerStatusTag v-if="row.product_status" :map="PRODUCT_STATUS" :value="row.product_status" />
                    <span v-else class="ms-sub">未建商品</span>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="最近打包" width="130">
                  <template #default="{ row }">
                    <SellerStatusTag v-if="row.last_build_status" :map="BUILD_STATUS" :value="row.last_build_status" />
                    <span v-else class="ms-sub">—</span>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="版本" width="90">
                  <template #default="{ row }">{{ row.last_version ? `v${row.last_version}` : '—' }}</template>
                </ElTableColumn>
                <ElTableColumn label="客户同意" width="130">
                  <template #default="{ row }">
                    <template v-if="['sandbox_work', 'delegation_work'].includes(row.source_type)">
                      <ElTag size="small" :type="(CONSENT_TAG[row.consent_status ?? 'NONE'] ?? CONSENT_TAG.NONE).type">
                        {{ (CONSENT_TAG[row.consent_status ?? 'NONE'] ?? CONSENT_TAG.NONE).label }}
                      </ElTag>
                    </template>
                    <span v-else class="ms-sub">不需要</span>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="更新时间" width="150">
                  <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
                </ElTableColumn>
                <ElTableColumn label="操作" width="270" fixed="right">
                  <template #default="{ row }">
                    <ElButton link type="primary" :disabled="!row.product_id" @click="edit(row)">{{ readonly ? '查看资料' : '编辑资料' }}</ElButton>
                    <ElButton link type="primary" :disabled="readonly || !row.product_id" @click="openBuild(row)">打包提审</ElButton>
                    <ElButton link type="primary" :disabled="!row.product_id" @click="openVersions(row)">版本与审核</ElButton>
                    <ElButton
                      v-if="needsConsent(row)"
                      link
                      type="warning"
                      :disabled="readonly"
                      :loading="consentBusy === row.id"
                      @click="askConsent(row)"
                    >
                      请求同意
                    </ElButton>
                  </template>
                </ElTableColumn>
              </ElTable>
              <div class="ms-pager">
                <ElPagination v-model:current-page="page" :page-size="pageSize" :total="total" layout="total, prev, pager, next" @current-change="loadWorks" />
              </div>
            </template>
          </ElTabPane>

          <ElTabPane label="可打包来源" name="sources">
            <p class="ms-sub mw-tip">
              本企业的系统、AI 小工具，以及客户授权可复用的委托沙箱作品。含从市场装来的副本时，结构指纹命中他人商品会被驳回（防倒卖）。
            </p>
            <ElSkeleton v-if="sourcesLoading" :rows="5" animated />
            <ElEmpty v-else-if="!sources.length" :image-size="72" description="没有可打包的来源" />
            <ElTable v-else :data="sources" size="default">
              <ElTableColumn label="名称" min-width="220" prop="name" />
              <ElTableColumn label="来源" width="140">
                <template #default="{ row }">{{ labelOf(SOURCE_TYPES, row.source_type) }}</template>
              </ElTableColumn>
              <ElTableColumn label="标记" min-width="160">
                <template #default="{ row }">
                  <ElTag v-if="row.ai_generated" size="small" type="info">AI 生成</ElTag>
                  <ElTag v-if="row.reuse_grant === 'none'" size="small" type="danger">不可复用</ElTag>
                  <ElTag v-else-if="row.reuse_grant === 'generic_only'" size="small" type="warning">需客户同意</ElTag>
                  <ElTag v-else-if="row.reuse_grant === 'full'" size="small" type="success">可复用</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="更新时间" width="150">
                <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="操作" width="140" fixed="right">
                <template #default="{ row }">
                  <ElButton
                    link
                    type="primary"
                    :disabled="readonly || row.reuse_grant === 'none'"
                    @click="openNew(['sandbox_work', 'delegation_work'].includes(row.source_type) ? 'import' : 'new', row)"
                  >
                    用它新建作品
                  </ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane label="版本与审核" name="versions">
            <div class="ms-toolbar">
              <ElSelect v-model="versionProductId" filterable placeholder="选择商品" style="width: 320px">
                <ElOption v-for="p in productOptions" :key="p.id" :value="p.id" :label="p.name" />
              </ElSelect>
            </div>
            <ElEmpty v-if="!versionProductId" :image-size="64" description="选择一个商品查看版本、审核进度与差异" />
            <ProductVersions v-else ref="versionsRef" :product-id="versionProductId" :readonly="readonly" @resubmit="resubmitCurrent" />
          </ElTabPane>
        </ElTabs>
      </section>
    </template>

    <NewWorkDialog
      v-model="newOpen"
      :mode="newMode"
      :listing-roles="overview?.listing_roles ?? []"
      :preset-source="presetSource"
      @created="onCreated"
    />
    <BuildWizard
      v-model="buildOpen"
      :product-id="buildProduct?.id ?? null"
      :product-title="buildProduct?.title"
      :readonly="readonly"
      @done="onBuildDone"
    />
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mw-gate {
  margin-bottom: 12px;
}

.mw-name {
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.mw-tip {
  margin: 0 0 10px;
}
</style>
