<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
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
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  BUNDLE_KINDS,
  PRICE_STATUS,
  PRODUCT_STATUS,
  PRODUCT_TYPES,
  SellerStatusTag,
  TEMPLATE_SUBTYPES,
  handleSellerError,
  labelOf,
  optionsOf,
} from '@/components/market-seller';
import {
  approveDualReview,
  createAdminProduct,
  createProductFromSystem,
  fetchAdminProducts,
  fetchDualReviews,
  rejectDualReview,
} from '@/service/api/market-admin';
import ProductDrawer from './modules/product-drawer.vue';

/**
 * 平台管理 · 应用市场 · 市场商品（契约 §8 platform-manage_market-products）。
 *
 * - 全部商品（自营 owner_partner_id = 0 + 伙伴商品）列表、筛选、搜索；详情抽屉看 SKU、版本、状态日志；
 * - 自营：新建、编辑、SKU、状态流转（平台既是主人也是审核方，MA status 接口）、「从系统一键打包」（MB from-system）；
 * - 伙伴商品平台只能「强制下架」「召回版本」「强制安全更新」，三者都是双人操作（§7.7）：本页发起，在「双人待办」由另一位平台管理员审批。
 * 伙伴商品的上架审核在「上架审核」页（MB），这里不做。
 */
defineOptions({ name: 'PlatformManageMarketProducts' });

const tab = ref<'list' | 'dual'>('list');

// ---------------- 商品列表 ----------------
const loading = ref(false);
const rows = ref<Api.MarketPartner.Product[]>([]);
const total = ref(0);
const query = reactive({ q: '', product_type: '', status: '', owner: '' as '' | 'self' | 'partner', page: 1, per_page: 20 });

async function load() {
  loading.value = true;
  try {
    const params: Record<string, any> = { page: query.page, per_page: query.per_page };
    if (query.q) params.q = query.q;
    if (query.product_type) params.product_type = query.product_type;
    if (query.status) params.status = query.status;
    // MA 只支持 owner_partner_id 精确筛选：自营 = 0；伙伴商品在前端过滤（列表不大，联调时如需服务端筛选再补）
    if (query.owner === 'self') params.owner_partner_id = 0;
    const r = await fetchAdminProducts(params);
    rows.value = query.owner === 'partner' ? r.items.filter((p) => Number(p.owner_partner_id) !== 0) : r.items;
    total.value = r.total;
  } catch (e) {
    handleSellerError(e, '加载商品失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  query.page = 1;
  load();
}

const isSelf = (p: Api.MarketPartner.Product) => Number(p.owner_partner_id ?? 0) === 0;

// ---------------- 详情抽屉 ----------------
const drawerId = ref<number | null>(null);

// ---------------- 新建自营 ----------------
const createVisible = ref(false);
const creating = ref(false);
const createForm = reactive({
  product_type: 'APP_SYSTEM',
  title: '',
  subtitle: '',
  template_subtype: '',
  bundle_kind: '',
  install_mode: 'COPY',
  after_sale_days: 7,
});

async function submitCreate() {
  if (!createForm.title.trim()) {
    ElMessage.warning('请填写商品标题');
    return;
  }
  creating.value = true;
  try {
    const body: Record<string, any> = { ...createForm };
    if (body.product_type !== 'TEMPLATE') delete body.template_subtype;
    if (body.product_type !== 'BUNDLE') delete body.bundle_kind;
    const r = await createAdminProduct(body);
    ElMessage.success('已建档，接着在详情里补 SKU 与版本');
    createVisible.value = false;
    await load();
    drawerId.value = r.id;
  } catch (e) {
    handleSellerError(e, '新建失败');
  } finally {
    creating.value = false;
  }
}

// ---------------- 从系统一键打包（MB） ----------------
const packVisible = ref(false);
const packing = ref(false);
const packForm = reactive({ system_id: undefined as number | undefined, product_type: 'APP_SYSTEM', title: '', version: '1.0.0' });

async function submitPack() {
  if (!packForm.system_id || !packForm.title.trim()) {
    ElMessage.warning('请填写平台企业里的系统 ID 和商品标题');
    return;
  }
  packing.value = true;
  try {
    const r = await createProductFromSystem({ ...packForm });
    ElMessage.success(`已提交打包${r.build_id ? `（打包任务 ${r.build_id}）` : ''}，完成后在商品详情里登记版本`);
    packVisible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '打包失败');
  } finally {
    packing.value = false;
  }
}

// ---------------- 双人待办（PRODUCT_*） ----------------
const dualLoading = ref(false);
const duals = ref<Api.MarketAdmin.DualReview[]>([]);
const DUAL_ACTIONS: Record<string, string> = {
  PRODUCT_FORCE_DELIST: '强制下架',
  PRODUCT_RECALL: '召回版本',
  LISTING_SECURITY_UPDATE: '强制安全更新',
};

async function loadDual() {
  dualLoading.value = true;
  try {
    // 只看商品相关的三类：强制下架、召回（MA PRODUCT_*）、强制安全更新（MB LISTING_SECURITY_UPDATE）
    const r = await fetchDualReviews({ status: 'PENDING', per_page: 100, actions: Object.keys(DUAL_ACTIONS) });
    duals.value = r.items;
  } catch (e) {
    handleSellerError(e, '加载双人待办失败');
  } finally {
    dualLoading.value = false;
  }
}

async function decide(d: Api.MarketAdmin.DualReview, approve: boolean) {
  try {
    const { value } = await ElMessageBox.prompt(approve ? '审批说明（可选）' : '驳回原因', approve ? '批准并执行' : '驳回', {
      inputValidator: (v) => approve || !!v?.trim() || '请填写驳回原因',
    });
    if (approve) await approveDualReview(d.id, value || undefined);
    else await rejectDualReview(d.id, value);
    ElMessage.success(approve ? '已批准并执行' : '已驳回');
    loadDual();
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '审批失败');
  }
}

function onTab(name: string | number) {
  if (name === 'dual') loadDual();
}

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>市场商品</h2>
        <p>自营商品建档与上下架；伙伴商品平台只能强制下架、召回、强制安全更新（双人审批后生效）。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Plus" type="primary" @click="createVisible = true">新建自营商品</ElButton>
        <ElButton @click="packVisible = true">从系统一键打包</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <ElTabs v-model="tab" @tab-change="onTab">
        <ElTabPane label="全部商品" name="list">
          <div class="ms-toolbar">
            <ElInput v-model="query.q" placeholder="标题或编码" clearable @keyup.enter="search" @clear="search" />
            <ElSelect v-model="query.product_type" placeholder="类型" clearable @change="search">
              <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
            <ElSelect v-model="query.status" placeholder="状态" clearable @change="search">
              <ElOption v-for="o in optionsOf(PRODUCT_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
            <ElSelect v-model="query.owner" placeholder="归属" clearable @change="search">
              <ElOption value="self" label="自营" />
              <ElOption value="partner" label="伙伴" />
            </ElSelect>
            <span class="ms-toolbar__grow" />
            <ElButton :icon="Refresh" @click="load">刷新</ElButton>
          </div>
          <ElTable v-loading="loading" :data="rows" size="small" @row-click="(r: any) => (drawerId = r.id)">
            <ElTableColumn label="商品" min-width="240">
              <template #default="{ row }">
                <div class="mp-title">
                  {{ row.title }}
                  <ElTag v-if="isSelf(row)" size="small" type="primary" effect="plain">自营</ElTag>
                  <ElTag v-if="row.ai_generated" size="small" type="info" effect="plain">AI 生成</ElTag>
                </div>
                <div class="ms-sub ms-mono">{{ row.code }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="类型" width="130">
              <template #default="{ row }">
                {{ labelOf(PRODUCT_TYPES, row.product_type) }}
                <span v-if="row.template_subtype" class="ms-sub">· {{ labelOf(TEMPLATE_SUBTYPES, row.template_subtype) }}</span>
                <span v-if="row.bundle_kind" class="ms-sub">· {{ labelOf(BUNDLE_KINDS, row.bundle_kind) }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="150">
              <template #default="{ row }">
                <SellerStatusTag :map="PRODUCT_STATUS" :value="row.status" />
                <SellerStatusTag v-if="row.price_status === 'NEEDS_ADJUST'" :map="PRICE_STATUS" :value="row.price_status" />
              </template>
            </ElTableColumn>
            <ElTableColumn label="起售价" width="110">
              <template #default="{ row }">{{ formatCents(row.min_price_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="归属伙伴" width="100">
              <template #default="{ row }">{{ isSelf(row) ? '平台' : row.owner_partner_id }}</template>
            </ElTableColumn>
            <ElTableColumn label="更新时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.updated_at) }}</template>
            </ElTableColumn>
          </ElTable>
          <div class="ms-pager">
            <ElPagination
              v-model:current-page="query.page"
              :page-size="query.per_page"
              :total="total"
              layout="total, prev, pager, next"
              @current-change="load"
            />
          </div>
        </ElTabPane>

        <ElTabPane label="双人待办" name="dual">
          <p class="ms-sub">强制下架、召回、强制安全更新由一位平台管理员发起、另一位审批后执行；发起人不能审批自己的单。</p>
          <ElTable v-loading="dualLoading" :data="duals" size="small">
            <ElTableColumn label="操作" width="130">
              <template #default="{ row }">{{ DUAL_ACTIONS[row.action ?? row.kind] ?? row.action ?? row.kind }}</template>
            </ElTableColumn>
            <ElTableColumn label="对象" width="160">
              <template #default="{ row }">{{ row.target_type }} #{{ row.target_id }}</template>
            </ElTableColumn>
            <ElTableColumn prop="reason" label="原因" min-width="220" />
            <ElTableColumn label="发起人" width="90" prop="requested_by" />
            <ElTableColumn label="发起时间" width="150">
              <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="" width="150" fixed="right">
              <template #default="{ row }">
                <ElButton link type="primary" @click="decide(row, true)">批准</ElButton>
                <ElButton link type="danger" @click="decide(row, false)">驳回</ElButton>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>
      </ElTabs>
    </div>

    <ProductDrawer v-model:product-id="drawerId" @changed="load" />

    <ElDialog v-model="createVisible" title="新建自营商品" width="520px">
      <ElForm label-width="96px">
        <ElFormItem label="商品类型" required>
          <ElSelect v-model="createForm.product_type">
            <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="createForm.product_type === 'TEMPLATE'" label="模板子类">
          <ElSelect v-model="createForm.template_subtype">
            <ElOption v-for="o in optionsOf(TEMPLATE_SUBTYPES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem v-if="createForm.product_type === 'BUNDLE'" label="组合类型">
          <ElSelect v-model="createForm.bundle_kind">
            <ElOption value="CURATED" label="平台策展组合" />
            <ElOption value="SAME_OWNER" label="自营组合" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="标题" required>
          <ElInput v-model="createForm.title" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="副标题">
          <ElInput v-model="createForm.subtitle" maxlength="255" />
        </ElFormItem>
        <ElFormItem label="安装方式">
          <ElSelect v-model="createForm.install_mode">
            <ElOption value="COPY" label="副本（免费、买断、全部模板）" />
            <ElOption value="MANAGED" label="托管（订阅、试用）" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="售后期（天）">
          <ElInputNumber v-model="createForm.after_sale_days" :min="0" :max="90" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="createVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="creating" @click="submitCreate">建档</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="packVisible" title="从平台企业的系统一键打包" width="480px">
      <p class="ms-sub">只能打包平台企业自己的系统；打包后走机审与试装，平台作为主人直接发布。</p>
      <ElForm label-width="96px">
        <ElFormItem label="系统 ID" required>
          <ElInputNumber v-model="packForm.system_id" :min="1" :controls="false" />
        </ElFormItem>
        <ElFormItem label="商品类型">
          <ElSelect v-model="packForm.product_type">
            <ElOption value="APP_SYSTEM" label="整系统" />
            <ElOption value="TEMPLATE" label="模板" />
            <ElOption value="AI_TOOL" label="AI 小工具" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="商品标题" required>
          <ElInput v-model="packForm.title" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="版本号">
          <ElInput v-model="packForm.version" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="packVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="packing" @click="submitPack">开始打包</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mp-title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-weight: 600;
}

:deep(.el-table__row) {
  cursor: pointer;
}
</style>
