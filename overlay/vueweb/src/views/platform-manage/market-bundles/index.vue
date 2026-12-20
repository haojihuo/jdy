<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  vLoading,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  JOINT_STATUS,
  MoneyInput,
  PRODUCT_STATUS,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  optionsOf,
  toastDualPending,
} from '@/components/market-seller';
import {
  actAdminJointBundle,
  changeAdminProductStatus,
  fetchAdminJointBundles,
  fetchAdminProducts,
  setCuratedSubsidy,
} from '@/service/api/market-admin';
import DualQueue from '../market-price-rules/modules/dual-queue.vue';
import CuratedEditor from './modules/curated-editor.vue';

/**
 * 平台管理 · 组合与补贴（契约 §8 platform-manage_market-bundles；§7.4；M2 §3）。
 *
 * - 策展组合：平台编排（MA 商品接口，bundle_kind = CURATED），上架 / 下架走自营状态流转；
 * - 联合组合协议审核：多家伙伴的联合组合各方同意后提审，平台看分成比例、各方同意时间、参与方关系风险（关联企业互相组合刷量要拦）
 *   后通过 / 驳回 / 暂停（MS2 Joint，开关 joint_bundle）；
 * - 策展补贴：平台出钱补组合折扣（开关 curated_subsidy），双人审批。
 */
defineOptions({ name: 'PlatformManageMarketBundles' });

const tab = ref('curated');

// ---------------- 策展组合 ----------------
const cLoading = ref(false);
const curated = ref<Api.MarketPartner.Product[]>([]);
const cTotal = ref(0);
const cQuery = reactive({ status: '', page: 1, per_page: 20 });
const cOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadCurated() {
  cLoading.value = true;
  try {
    const res = await fetchAdminProducts({ product_type: 'BUNDLE', bundle_kind: 'CURATED', status: cQuery.status || undefined, page: cQuery.page, per_page: cQuery.per_page });
    curated.value = res.items;
    cTotal.value = res.total;
    cOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) cOff.value = f;
    else handleSellerError(e, '加载策展组合失败');
  } finally {
    cLoading.value = false;
  }
}

const editorOpen = ref(false);
const editingId = ref<number | null>(null);

function openEditor(id: number | null) {
  editingId.value = id;
  editorOpen.value = true;
}

function onSaved(id: number) {
  editingId.value = id;
  loadCurated();
}

async function setStatus(row: Api.MarketPartner.Product, to: 'ON_SALE' | 'OFF_SHELF') {
  try {
    const { value } = await ElMessageBox.prompt(to === 'ON_SALE' ? '上架说明' : '下架原因（下架不影响已售）', to === 'ON_SALE' ? '上架' : '下架', {
      inputValidator: (v) => Boolean(v && v.trim()) || '请填写',
    });
    // 自营组合：先过审核态再上架（状态机只允许合法迁移，后端会拒绝跳步）
    if (to === 'ON_SALE' && ['DRAFT', 'REJECTED'].includes(row.status)) {
      await changeAdminProductStatus(row.id, { to: 'IN_REVIEW', reason: value.trim() });
      await changeAdminProductStatus(row.id, { to: 'APPROVED', reason: value.trim() });
    }
    await changeAdminProductStatus(row.id, { to, reason: value.trim() });
    ElMessage.success(to === 'ON_SALE' ? '已上架' : '已下架');
    loadCurated();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

// ---------------- 策展补贴（双人） ----------------
const subsidyOpen = ref(false);
const subsidy = reactive({ product: null as Api.MarketPartner.Product | null, subsidy_cents: null as number | null, reason: '' });

function openSubsidy(row: Api.MarketPartner.Product) {
  subsidy.product = row;
  subsidy.subsidy_cents = (row.subsidy_cents as number | undefined) ?? null;
  subsidy.reason = '';
  subsidyOpen.value = true;
}

async function submitSubsidy() {
  if (!subsidy.product || subsidy.subsidy_cents === null || !subsidy.reason.trim()) return;
  try {
    await setCuratedSubsidy(subsidy.product.id, { subsidy_cents: subsidy.subsidy_cents, reason: subsidy.reason.trim() });
    subsidyOpen.value = false;
    toastDualPending('策展补贴');
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) ElMessage.warning(`「${featureName(f.feature) || '策展补贴'}」暂未开放`);
    else handleSellerError(e, '发起补贴失败');
  }
}

// ---------------- 联合组合协议 ----------------
const jLoading = ref(false);
const joints = ref<Api.MarketPartner.JointBundle[]>([]);
const jTotal = ref(0);
const jQuery = reactive({ status: 'IN_REVIEW', page: 1, per_page: 20 });
const jOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadJoints() {
  jLoading.value = true;
  try {
    const res = await fetchAdminJointBundles({ status: jQuery.status || undefined, page: jQuery.page, per_page: jQuery.per_page });
    joints.value = res.items;
    jTotal.value = res.total;
    jOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) jOff.value = f;
    else handleSellerError(e, '加载联合组合失败');
  } finally {
    jLoading.value = false;
  }
}

async function actJoint(row: Api.MarketPartner.JointBundle, act: 'approve' | 'reject' | 'suspend') {
  const names = { approve: '通过', reject: '驳回', suspend: '暂停' };
  try {
    let reason = '';
    if (act === 'approve') {
      await ElMessageBox.confirm(`确认通过联合组合「${row.title}」？通过后可上架销售。`, '通过', { type: 'warning' });
    } else {
      const r = await ElMessageBox.prompt(`${names[act]}原因（会通知全部参与方）`, names[act], {
        inputValidator: (v) => Boolean(v && v.trim()) || '请填写原因',
      });
      reason = r.value.trim();
    }
    await actAdminJointBundle(row, act, reason ? { reason } : undefined);
    ElMessage.success(`已${names[act]}`);
    loadJoints();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, `${names[act]}失败`);
  }
}

function shareSum(row: Api.MarketPartner.JointBundle) {
  return (row.parties ?? []).reduce((s, p) => s + Number(p.share_bp ?? 0), 0);
}

function onTab(name: string | number) {
  if (name === 'joint' && !joints.value.length) loadJoints();
}

onMounted(loadCurated);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>组合与补贴</h2>
        <p>策展组合由平台编排；联合组合由伙伴发起、各方同意后提审；组合价一律过三条硬线，子项分摊尾差归最后一项。</p>
      </div>
    </div>

    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane label="策展组合" name="curated">
        <SellerFeatureOff v-if="cOff.off" :feature="featureName(cOff.feature) || '策展组合'" :not-ready="cOff.notReady" @retry="loadCurated" />
        <div v-else class="pp-card">
          <div class="ms-toolbar">
            <ElSelect v-model="cQuery.status" clearable placeholder="状态" @change="loadCurated">
              <ElOption v-for="o in optionsOf(PRODUCT_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
            <ElButton :icon="Refresh" :loading="cLoading" @click="loadCurated">刷新</ElButton>
            <span class="ms-toolbar__grow" />
            <ElButton type="primary" :icon="Plus" @click="openEditor(null)">新建策展组合</ElButton>
          </div>
          <ElTable v-loading="cLoading" :data="curated" size="small" border>
            <ElTableColumn label="组合" min-width="220">
              <template #default="{ row }">
                <div class="b-title">{{ row.title }}</div>
                <code class="ms-sub">{{ row.code }}</code>
              </template>
            </ElTableColumn>
            <ElTableColumn label="子项" width="80">
              <template #default="{ row }">{{ row.bundle_items?.length ?? row.child_count ?? '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="组合价" width="120">
              <template #default="{ row }">{{ formatCents(row.min_price_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="补贴" width="110">
              <template #default="{ row }">{{ row.subsidy_cents ? formatCents(row.subsidy_cents) : '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }"><SellerStatusTag :map="PRODUCT_STATUS" :value="row.status" /></template>
            </ElTableColumn>
            <ElTableColumn label="更新" width="150">
              <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="230" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="openEditor(row.id)">编辑</ElButton>
                <ElButton v-if="row.status !== 'ON_SALE'" link type="success" @click="setStatus(row, 'ON_SALE')">上架</ElButton>
                <ElButton v-else link type="warning" @click="setStatus(row, 'OFF_SHELF')">下架</ElButton>
                <ElButton link @click="openSubsidy(row)">补贴</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination v-model:current-page="cQuery.page" :page-size="cQuery.per_page" :total="cTotal" layout="total, prev, pager, next" @current-change="loadCurated" />
          </div>
        </div>
      </ElTabPane>

      <ElTabPane label="联合组合协议" name="joint" lazy>
        <SellerFeatureOff v-if="jOff.off" :feature="featureName(jOff.feature) || '联合组合'" :not-ready="jOff.notReady" @retry="loadJoints" />
        <div v-else class="pp-card">
          <div class="ms-toolbar">
            <ElSelect v-model="jQuery.status" clearable placeholder="状态" @change="loadJoints">
              <ElOption value="IN_REVIEW" label="待审核" />
              <ElOption v-for="o in optionsOf(JOINT_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
            <ElButton :icon="Refresh" :loading="jLoading" @click="loadJoints">刷新</ElButton>
          </div>
          <ElTable v-loading="jLoading" :data="joints" size="small" border row-key="id">
            <ElTableColumn type="expand">
              <template #default="{ row }">
                <ElTable :data="row.parties" size="small" class="parties">
                  <ElTableColumn label="参与方" min-width="160">
                    <template #default="{ row: p }">
                      {{ p.partner_name || `#${p.partner_id}` }}
                      <ElTag v-if="p.partner_id === row.initiator_partner_id" size="small" type="primary">发起方</ElTag>
                    </template>
                  </ElTableColumn>
                  <ElTableColumn label="子项" min-width="200">
                    <template #default="{ row: p }">
                      {{ (p.children ?? []).map((c: any) => c.title).join('、') || (p.child_product_ids ?? []).map((i: number) => `#${i}`).join('、') }}
                    </template>
                  </ElTableColumn>
                  <ElTableColumn label="分成" width="90">
                    <template #default="{ row: p }">{{ (Number(p.share_bp) / 100).toFixed(2) }}%</template>
                  </ElTableColumn>
                  <ElTableColumn label="最低到手" width="110">
                    <template #default="{ row: p }">{{ formatCents(p.min_net_cents) }}</template>
                  </ElTableColumn>
                  <ElTableColumn label="同意时间" width="160">
                    <template #default="{ row: p }">
                      <span v-if="p.consent_at">{{ formatDateTime(p.consent_at) }}</span>
                      <ElTag v-else size="small" type="warning">未同意</ElTag>
                    </template>
                  </ElTableColumn>
                </ElTable>
              </template>
            </ElTableColumn>
            <ElTableColumn label="联合组合" min-width="200">
              <template #default="{ row }">
                <div class="b-title">{{ row.title }}</div>
                <span class="ms-sub">发起方 {{ row.initiator_name || `#${row.initiator_partner_id}` }} · 协议 v{{ row.version ?? 1 }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="参与方" width="80">
              <template #default="{ row }">{{ row.parties?.length ?? 0 }}</template>
            </ElTableColumn>
            <ElTableColumn label="组合价" width="110">
              <template #default="{ row }">{{ formatCents(row.bundle_price_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="分成合计" width="100">
              <template #default="{ row }">
                <ElTag :type="shareSum(row) === 10000 ? 'success' : 'danger'" size="small">{{ (shareSum(row) / 100).toFixed(2) }}%</ElTag>
              </template>
            </ElTableColumn>
            <ElTableColumn label="关系风险" min-width="150">
              <template #default="{ row }">
                <ElTag v-if="row.relation_risk || row.risk" type="danger" size="small">{{ row.relation_risk_text || row.relation_risk || row.risk }}</ElTag>
                <span v-else class="ms-sub">未发现关联</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="110">
              <template #default="{ row }"><SellerStatusTag :map="JOINT_STATUS" :value="row.status" /></template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="170" fixed="right">
              <template #default="{ row }">
                <template v-if="row.status === 'IN_REVIEW' || row.status === 'PENDING_REVIEW'">
                  <ElButton link type="primary" @click="actJoint(row, 'approve')">通过</ElButton>
                  <ElButton link type="danger" @click="actJoint(row, 'reject')">驳回</ElButton>
                </template>
                <ElButton v-if="row.status === 'ACTIVE'" link type="warning" @click="actJoint(row, 'suspend')">暂停</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination v-model:current-page="jQuery.page" :page-size="jQuery.per_page" :total="jTotal" layout="total, prev, pager, next" @current-change="loadJoints" />
          </div>
        </div>
      </ElTabPane>

      <ElTabPane label="补贴双人待办" name="dual" lazy>
        <DualQueue :kind-prefixes="['CURATED', 'BUNDLE']" title="组合补贴的双人审核" />
      </ElTabPane>
    </ElTabs>

    <ElDrawer v-model="editorOpen" :title="editingId ? '编辑策展组合' : '新建策展组合'" size="760px" destroy-on-close>
      <CuratedEditor :product-id="editingId" @saved="onSaved" />
    </ElDrawer>

    <ElDialog v-model="subsidyOpen" title="策展补贴" width="460px">
      <p class="ms-sub">平台在组合价之外补贴给买家的金额（每单），由平台承担、不冲减伙伴到手。发起后需另一位平台管理员审批。</p>
      <ElForm label-width="80px">
        <ElFormItem label="组合">{{ subsidy.product?.title }}</ElFormItem>
        <ElFormItem label="每单补贴" required>
          <MoneyInput v-model="subsidy.subsidy_cents" />
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="subsidy.reason" type="textarea" :rows="3" maxlength="255" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="subsidyOpen = false">取消</ElButton>
        <ElButton type="primary" :disabled="subsidy.subsidy_cents === null || !subsidy.reason.trim()" @click="submitSubsidy">发起审批</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.b-title {
  font-weight: 600;
}

.parties {
  margin: 4px 12px;
}
</style>
