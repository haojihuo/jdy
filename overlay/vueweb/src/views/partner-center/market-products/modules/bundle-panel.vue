<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElProgress,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
  vLoading,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  BUNDLE_KINDS,
  JOINT_STATUS,
  MoneyInput,
  PRICING_CODES,
  PRODUCT_STATUS,
  SellerFeatureOff,
  SellerStatusTag,
  featureName,
  handleSellerError,
  isFeatureOff,
  labelOf,
} from '@/components/market-seller';
import {
  actJointBundle,
  checkPartnerBundle,
  fetchCuratedParticipation,
  fetchJointBundles,
  fetchPartnerBundles,
  fetchPartnerProduct,
  fetchPartnerProducts,
  saveJointBundle,
  savePartnerBundle,
} from '@/service/api/market-partner';
import { leftText } from './seller-roles';

/**
 * 商品管理 ·「组合管理」三块（M2 §3、契约 §7.4）：
 *   同服务商组合（SAME_OWNER）：本伙伴在售商品 2~8 件；硬线——组合价 ≤ Σ 子项现价、折扣 ≤ 上限（默认 40%，K2）、≥ 底价；不叠促销。
 *   联合组合（JOINT，MS2，开关 joint_bundle）：发起方建草稿 → 各方管理员逐个同意 → 全部同意才能提审；Σ 分成 = 100%，
 *     每方分到的 ≥ 该方最低到手；任一方退出 → 组合暂停 14 天。
 *   参与平台组合（CURATED）：平台挑商品组合售卖，伙伴只在商品上开「允许参与」+ 底价；这里列出含我商品的平台组合。
 * 硬线最终以服务端 bundles/check 为准，前端只做即时提示。
 */
defineOptions({ name: 'MarketBundlePanel' });

const props = defineProps<{ canEdit: boolean; isAdmin: boolean; bundlesUsed?: number; bundlesLimit?: number | null }>();

const tab = ref<'own' | 'joint' | 'curated'>('own');
const DEFAULT_MAX_DISCOUNT = 40;

// ---------------- 子项选择（同服务商组合与联合组合共用） ----------------

const myProducts = ref<Api.MarketPartner.Product[]>([]);
const skuCache = reactive<Record<number, Api.MarketPartner.Sku[]>>({});

async function loadMyProducts() {
  if (myProducts.value.length) return;
  try {
    const r = await fetchPartnerProducts({ status: 'ON_SALE', per_page: 100 });
    myProducts.value = r.items.filter((p) => p.product_type !== 'BUNDLE');
  } catch {
    myProducts.value = [];
  }
}

async function ensureSkus(productId: number) {
  if (skuCache[productId]) return;
  try {
    const p = await fetchPartnerProduct(productId);
    skuCache[productId] = p.skus ?? [];
  } catch {
    skuCache[productId] = [];
  }
}

function skuPrice(productId: number | null, skuId: number | null): number | null {
  if (!productId || !skuId) return null;
  return skuCache[productId]?.find((s) => s.id === skuId)?.list_price_cents ?? null;
}

// ---------------- 同服务商组合 ----------------

const ownLoading = ref(false);
const ownRows = ref<Api.MarketPartner.Product[]>([]);
const ownOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadOwn() {
  ownLoading.value = true;
  try {
    ownRows.value = (await fetchPartnerBundles({ kind: 'SAME_OWNER', per_page: 100 })).items;
    ownOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) ownOff.value = f;
    else handleSellerError(e, '组合加载失败');
  } finally {
    ownLoading.value = false;
  }
}

interface ItemRow {
  product_id: number | null;
  sku_id: number | null;
}

const ownVisible = ref(false);
const ownSaving = ref(false);
const ownForm = reactive<{ id?: number; title: string; subtitle: string; price_cents: number | null; items: ItemRow[] }>({
  title: '',
  subtitle: '',
  price_cents: null,
  items: [],
});
const ownCheck = ref<Api.MarketPartner.BundleCheck | null>(null);

async function openOwn(b?: Api.MarketPartner.Product) {
  await loadMyProducts();
  ownForm.id = b?.id;
  ownForm.title = b?.title ?? '';
  ownForm.subtitle = b?.subtitle ?? '';
  ownForm.price_cents = b?.skus?.[0]?.list_price_cents ?? b?.min_price_cents ?? null;
  ownForm.items = (b?.bundle_items ?? []).map((i) => ({ product_id: i.child_product_id, sku_id: i.child_sku_id }));
  while (ownForm.items.length < 2) ownForm.items.push({ product_id: null, sku_id: null });
  await Promise.all(ownForm.items.filter((i) => i.product_id).map((i) => ensureSkus(i.product_id as number)));
  ownCheck.value = null;
  ownVisible.value = true;
}

async function onPickProduct(row: ItemRow) {
  row.sku_id = null;
  if (row.product_id) {
    await ensureSkus(row.product_id);
    row.sku_id = skuCache[row.product_id]?.[0]?.id ?? null;
  }
}

const filledItems = computed(() =>
  ownForm.items.filter((i) => i.product_id && i.sku_id).map((i) => ({ child_product_id: i.product_id as number, child_sku_id: i.sku_id as number })),
);
const sumList = computed(() =>
  ownForm.items.reduce((s, i) => s + (skuPrice(i.product_id, i.sku_id) ?? 0), 0),
);
const maxDiscount = computed(() => ownCheck.value?.max_discount_pct ?? DEFAULT_MAX_DISCOUNT);
const discountPct = computed(() =>
  sumList.value > 0 && ownForm.price_cents !== null ? Math.round((1 - ownForm.price_cents / sumList.value) * 1000) / 10 : null,
);
const localErrors = computed(() => {
  const errs: string[] = [];
  const n = filledItems.value.length;
  if (n < 2 || n > 8) errs.push('组合需要 2~8 个子项');
  const ids = filledItems.value.map((i) => i.child_product_id);
  if (new Set(ids).size !== ids.length) errs.push('同一商品不能重复放入');
  if (ownForm.price_cents !== null && sumList.value > 0) {
    if (ownForm.price_cents > sumList.value) errs.push('组合价不能高于各子项现价之和（组合不能比单买贵）');
    if (discountPct.value !== null && discountPct.value > maxDiscount.value) errs.push(`组合折扣 ${discountPct.value}% 超过上限 ${maxDiscount.value}%`);
  }
  return errs;
});

async function runOwnCheck() {
  if (!filledItems.value.length || ownForm.price_cents === null) return;
  try {
    ownCheck.value = await checkPartnerBundle({ id: ownForm.id, items: filledItems.value, price_cents: ownForm.price_cents });
  } catch (e) {
    handleSellerError(e, '试算失败');
  }
}

async function saveOwn() {
  if (!ownForm.title.trim()) {
    ElMessage.warning('请填写组合名称');
    return;
  }
  if (localErrors.value.length) {
    ElMessage.warning(localErrors.value[0]);
    return;
  }
  ownSaving.value = true;
  try {
    await savePartnerBundle(
      { title: ownForm.title.trim(), subtitle: ownForm.subtitle || null, bundle_kind: 'SAME_OWNER', items: filledItems.value, price_cents: ownForm.price_cents },
      ownForm.id,
    );
    ElMessage.success('组合已保存为草稿，到「作品与上架」提审（组合只审资料与定价，子项不重审）');
    ownVisible.value = false;
    loadOwn();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    ownSaving.value = false;
  }
}

// ---------------- 联合组合 ----------------

const jointScope = ref<'mine' | 'invited'>('mine');
const jointLoading = ref(false);
const jointRows = ref<Api.MarketPartner.JointBundle[]>([]);
const jointOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadJoint() {
  jointLoading.value = true;
  try {
    jointRows.value = (await fetchJointBundles({ scope: jointScope.value, per_page: 100 })).items;
    jointOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) jointOff.value = { ...f, feature: f.feature || 'joint_bundle' };
    else handleSellerError(e, '联合组合加载失败');
  } finally {
    jointLoading.value = false;
  }
}

function consentProgress(j: Api.MarketPartner.JointBundle) {
  const n = j.parties?.length ?? 0;
  const ok = (j.parties ?? []).filter((p) => p.consent_at).length;
  return { n, ok, pct: n ? Math.round((ok / n) * 100) : 0 };
}

const jointDetail = ref<Api.MarketPartner.JointBundle | null>(null);
const jointDrawer = ref(false);

function openJoint(j: Api.MarketPartner.JointBundle) {
  jointDetail.value = j;
  jointDrawer.value = true;
}

async function jointAct(j: Api.MarketPartner.JointBundle, act: 'consent' | 'reject' | 'exit' | 'submit') {
  // MKI：协议草稿 / 被拒时 submit = 发起各方同意；协议生效后 submit = 组合商品提审
  const texts: Record<string, [string, string]> = {
    consent: ['同意后你的子项、分成比例与组合价按当前协议版本生效；以后改价、改比例、换子项都要所有方重新同意。', '同意联合组合'],
    reject: ['拒绝后发起方需要调整协议重新邀请。', '拒绝联合组合'],
    exit: ['退出等同下架你的子项：组合会暂停 14 天，发起方需替换子项并快审，否则组合下架。退出不影响已售订单。', '退出联合组合'],
    submit:
      j.status === 'ACTIVE'
        ? ['所有参与方都已同意，提交后进入平台审核（资料、定价与参与方关系）。', '提交审核']
        : ['发起后你方自动同意，其他各方的伙伴管理员逐个同意；全部同意后协议生效。', '发起同意'],
  };
  let reason: string | undefined;
  try {
    if (act === 'reject' || act === 'exit') {
      const r = await ElMessageBox.prompt(texts[act][0], texts[act][1], { inputPlaceholder: '原因', inputValidator: (v) => Boolean(v?.trim()) || '请填写原因', type: 'warning' });
      reason = (r as { value?: string }).value;
    } else {
      await ElMessageBox.confirm(texts[act][0], texts[act][1], { type: 'info' });
    }
  } catch {
    return;
  }
  try {
    const nj = await actJointBundle(j, act, reason ? { reason } : undefined);
    ElMessage.success('已处理');
    if (jointDetail.value?.id === j.id && nj) jointDetail.value = nj;
    loadJoint();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}

/** 发起联合组合（草稿）：我方子项与比例 + 邀请的伙伴编号与比例；伙伴自己的主体由后端从登录企业推导，不传 */
const jointVisible = ref(false);
const jointSaving = ref(false);
const jointForm = reactive<{
  title: string;
  price_cents: number | null;
  my_product_ids: number[];
  my_share_pct: number;
  invitees: { product_id: number | null; share_pct: number }[];
}>({ title: '', price_cents: null, my_product_ids: [], my_share_pct: 50, invitees: [{ product_id: null, share_pct: 50 }] });

const shareSum = computed(() => jointForm.my_share_pct + jointForm.invitees.reduce((s, i) => s + (i.share_pct || 0), 0));

async function openJointCreate() {
  await loadMyProducts();
  Object.assign(jointForm, { title: '', price_cents: null, my_product_ids: [], my_share_pct: 50, invitees: [{ product_id: null, share_pct: 50 }] });
  jointVisible.value = true;
}

async function saveJoint() {
  if (!jointForm.title.trim() || !jointForm.my_product_ids.length || !jointForm.price_cents) {
    ElMessage.warning('请填写组合名称、组合价，并至少选一件我方子项');
    return;
  }
  if (jointForm.invitees.some((i) => !i.product_id)) {
    ElMessage.warning('请填写对方商品编号');
    return;
  }
  if (Math.abs(shareSum.value - 100) > 0.001) {
    ElMessage.warning(`各方分成合计要等于 100%，现在是 ${shareSum.value}%`);
    return;
  }
  if (jointForm.invitees.length > 3) {
    ElMessage.warning('联合组合最多 4 方');
    return;
  }
  jointSaving.value = true;
  try {
    await saveJointBundle({
      title: jointForm.title.trim(),
      bundle_price_cents: jointForm.price_cents,
      my_child_product_ids: jointForm.my_product_ids,
      my_share_bp: Math.round(jointForm.my_share_pct * 100),
      invitees: jointForm.invitees.map((i) => ({ product_id: i.product_id, share_bp: Math.round(i.share_pct * 100) })),
    });
    ElMessage.success('草稿已保存。点「发起同意」后各方逐个同意，协议生效后再提交审核');
    jointVisible.value = false;
    jointScope.value = 'mine';
    loadJoint();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    jointSaving.value = false;
  }
}

// ---------------- 参与平台组合 ----------------

const curLoading = ref(false);
const curRows = ref<Record<string, any>[]>([]);
const curOff = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });

async function loadCurated() {
  curLoading.value = true;
  try {
    curRows.value = (await fetchCuratedParticipation({ per_page: 100 })).items;
    curOff.value = { off: false };
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) curOff.value = f;
    else handleSellerError(e, '平台组合加载失败');
  } finally {
    curLoading.value = false;
  }
}

function onTab(name: string | number) {
  if (name === 'joint' && !jointRows.value.length) loadJoint();
  if (name === 'curated' && !curRows.value.length) loadCurated();
}

onMounted(loadOwn);
</script>

<template>
  <ElTabs v-model="tab" @tab-change="onTab">
    <ElTabPane label="同服务商组合" name="own">
      <SellerFeatureOff v-if="ownOff.off" :feature="featureName(ownOff.feature) || '组合'" :not-ready="ownOff.notReady" @retry="loadOwn" />
      <template v-else>
        <div class="ms-toolbar">
          <span class="ms-sub">
            用自己在售的 2~8 件商品组成套装；组合价不高于单买合计、折扣不超过平台上限（默认 40%），不再叠加促销。
            <template v-if="bundlesLimit !== undefined && bundlesLimit !== null">组合名额 {{ bundlesUsed ?? 0 }} / {{ bundlesLimit }}。</template>
          </span>
          <span class="ms-toolbar__grow" />
          <ElButton v-if="canEdit" type="primary" @click="openOwn()">新建组合</ElButton>
        </div>
        <ElTable v-loading="ownLoading" :data="ownRows" empty-text="还没有组合">
          <ElTableColumn label="组合" min-width="220">
            <template #default="{ row }">
              <div class="bd-title">{{ row.title }}</div>
              <div class="ms-sub">{{ (row.bundle_items ?? []).map((i: any) => i.title).filter(Boolean).join(' + ') || `${row.bundle_items?.length ?? 0} 个子项` }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="120">
            <template #default="{ row }"><SellerStatusTag :map="PRODUCT_STATUS" :value="row.status" /></template>
          </ElTableColumn>
          <ElTableColumn label="组合价" width="120" align="right">
            <template #default="{ row }">{{ formatCents(row.skus?.[0]?.list_price_cents ?? row.min_price_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="价格状态" width="120">
            <template #default="{ row }">
              <ElTag v-if="row.price_status === 'NEEDS_ADJUST'" type="warning" size="small">子项改价，待调整</ElTag>
              <span v-else class="ms-sub">正常</span>
            </template>
          </ElTableColumn>
          <ElTableColumn v-if="canEdit" label="操作" width="100">
            <template #default="{ row }"><ElButton link type="primary" @click="openOwn(row)">编辑</ElButton></template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElTabPane>

    <ElTabPane label="联合组合" name="joint">
      <SellerFeatureOff v-if="jointOff.off" :feature="featureName(jointOff.feature)" :not-ready="jointOff.notReady" @retry="loadJoint" />
      <template v-else>
        <div class="ms-toolbar">
          <ElRadioGroup v-model="jointScope" size="small" @change="loadJoint">
            <ElRadioButton value="mine">我发起的</ElRadioButton>
            <ElRadioButton value="invited">邀请我的</ElRadioButton>
          </ElRadioGroup>
          <span class="ms-sub">和其他服务商一起卖：买家只看到平台一个卖方，各方对自己的子项负责。</span>
          <span class="ms-toolbar__grow" />
          <ElButton v-if="canEdit" type="primary" @click="openJointCreate">发起联合组合</ElButton>
        </div>
        <ElTable v-loading="jointLoading" :data="jointRows" empty-text="暂无联合组合">
          <ElTableColumn label="组合" min-width="200">
            <template #default="{ row }">
              <div class="bd-title">{{ row.title }}</div>
              <div class="ms-sub">发起方：{{ row.initiator_name ?? (row.is_initiator ? '我方' : '—') }} · 协议 v{{ row.version ?? 1 }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="130">
            <template #default="{ row }">
              <SellerStatusTag :map="JOINT_STATUS" :value="row.status" />
              <div v-if="row.paused_until" class="ms-sub">{{ leftText(row.paused_until) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="组合价" width="110" align="right">
            <template #default="{ row }">{{ formatCents(row.bundle_price_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="同意进度" width="160">
            <template #default="{ row }">
              <ElProgress :percentage="consentProgress(row).pct" :stroke-width="8" :format="() => `${consentProgress(row).ok}/${consentProgress(row).n}`" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="230">
            <template #default="{ row }">
              <ElButton link type="primary" @click="openJoint(row)">协议</ElButton>
              <template v-if="jointScope === 'invited' && row.status === 'PENDING_CONSENT'">
                <ElButton link type="success" :disabled="!isAdmin" :title="isAdmin ? '' : '同意须伙伴管理员'" @click="jointAct(row, 'consent')">同意</ElButton>
                <ElButton link type="danger" :disabled="!isAdmin" @click="jointAct(row, 'reject')">拒绝</ElButton>
              </template>
              <ElButton v-if="row.is_initiator && ['DRAFT', 'REJECTED'].includes(row.status)" link type="primary" :disabled="!canEdit" @click="jointAct(row, 'submit')">
                发起同意
              </ElButton>
              <ElButton
                v-if="row.is_initiator && row.status === 'ACTIVE' && ['DRAFT', 'REJECTED'].includes(String(row.product_status ?? ''))"
                link
                type="primary"
                :disabled="!canEdit"
                @click="jointAct(row, 'submit')"
              >
                提交审核
              </ElButton>
              <ElButton v-if="row.status === 'ACTIVE'" link type="warning" :disabled="!isAdmin" @click="jointAct(row, 'exit')">退出</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElTabPane>

    <ElTabPane label="参与平台组合" name="curated">
      <SellerFeatureOff v-if="curOff.off" :feature="featureName(curOff.feature) || '平台组合'" :not-ready="curOff.notReady" @retry="loadCurated" />
      <template v-else>
        <ElAlert
          type="info"
          :closable="false"
          show-icon
          class="bd-tip"
          title="在「在售与全部商品 → 更多 → 参与平台组合」里打开开关并设底价，平台即可把你的商品放进平台组合；分摊按子项标价比例，结算照常进你的结算单。"
        />
        <ElTable v-loading="curLoading" :data="curRows" empty-text="还没有平台组合包含你的商品">
          <ElTableColumn label="平台组合" min-width="200">
            <template #default="{ row }">
              <div class="bd-title">{{ row.title }}</div>
              <div class="ms-sub">{{ labelOf(BUNDLE_KINDS, row.bundle_kind ?? 'CURATED') }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="包含我的商品" min-width="200">
            <template #default="{ row }">
              {{ (row.my_items ?? row.bundle_items ?? []).map((i: any) => i.title).filter(Boolean).join('、') || '—' }}
            </template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }"><SellerStatusTag :map="PRODUCT_STATUS" :value="row.status" /></template>
          </ElTableColumn>
          <ElTableColumn label="组合价" width="110" align="right">
            <template #default="{ row }">{{ formatCents(row.price_cents ?? row.min_price_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="我方分摊" width="120" align="right">
            <template #default="{ row }">{{ formatCents(row.my_alloc_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="平台补贴" width="110" align="right">
            <template #default="{ row }">{{ row.subsidy_cents ? formatCents(row.subsidy_cents) : '—' }}</template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElTabPane>
  </ElTabs>

  <!-- 同服务商组合编辑 -->
  <ElDialog v-model="ownVisible" :title="ownForm.id ? '编辑组合' : '新建同服务商组合'" width="760px" destroy-on-close>
    <ElForm label-width="90px">
      <ElFormItem label="组合名称" required>
        <ElInput v-model="ownForm.title" maxlength="64" show-word-limit />
      </ElFormItem>
      <ElFormItem label="副标题">
        <ElInput v-model="ownForm.subtitle" maxlength="120" />
      </ElFormItem>
      <ElFormItem label="子项" required>
        <div class="bd-items">
          <div v-for="(it, idx) in ownForm.items" :key="idx" class="bd-item">
            <ElSelect v-model="it.product_id" filterable placeholder="选择在售商品" style="width: 260px" @change="onPickProduct(it)">
              <ElOption v-for="p in myProducts" :key="p.id" :label="p.title" :value="p.id" />
            </ElSelect>
            <ElSelect v-model="it.sku_id" placeholder="规格" style="width: 200px" :disabled="!it.product_id">
              <ElOption
                v-for="s in skuCache[it.product_id ?? 0] ?? []"
                :key="s.id"
                :label="`${s.name || s.edition || '默认规格'} · ${formatCents(s.list_price_cents)}`"
                :value="s.id"
              />
            </ElSelect>
            <ElButton link type="danger" :disabled="ownForm.items.length <= 2" @click="ownForm.items.splice(idx, 1)">移除</ElButton>
          </div>
          <ElButton link type="primary" :disabled="ownForm.items.length >= 8" @click="ownForm.items.push({ product_id: null, sku_id: null })">+ 添加子项</ElButton>
        </div>
      </ElFormItem>
      <ElFormItem label="组合价" required>
        <MoneyInput v-model="ownForm.price_cents" />
        <span class="ms-sub bd-sum">
          单买合计 {{ formatCents(sumList) }}
          <template v-if="discountPct !== null"> · 相当于 {{ discountPct }}% 折扣（上限 {{ maxDiscount }}%）</template>
        </span>
        <ElButton link type="primary" @click="runOwnCheck">服务端试算</ElButton>
      </ElFormItem>
    </ElForm>
    <ElAlert v-for="e in localErrors" :key="e" type="warning" :closable="false" show-icon :title="e" class="bd-tip" />
    <template v-if="ownCheck">
      <ElAlert v-if="ownCheck.ok" type="success" :closable="false" show-icon title="组合价通过三条硬线" class="bd-tip" />
      <ElAlert
        v-for="(e, i) in ownCheck.errors ?? []"
        :key="i"
        type="error"
        :closable="false"
        show-icon
        :title="e.msg || PRICING_CODES[e.code] || e.code"
        class="bd-tip"
      />
      <p class="ms-sub">
        单买合计 {{ formatCents(ownCheck.sum_list_cents) }} · 底价 {{ formatCents(ownCheck.floor_cents) }} · 最大折扣 {{ ownCheck.max_discount_pct ?? '—' }}%
      </p>
      <ElTable v-if="ownCheck.allocations?.length" :data="ownCheck.allocations" size="small" border>
        <ElTableColumn label="子项" prop="title" min-width="160" />
        <ElTableColumn label="分摊" width="120" align="right">
          <template #default="{ row }">{{ formatCents(row.alloc_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="预计到手" width="120" align="right">
          <template #default="{ row }">{{ formatCents(row.net_cents) }}</template>
        </ElTableColumn>
      </ElTable>
    </template>
    <template #footer>
      <ElButton @click="ownVisible = false">取消</ElButton>
      <ElButton type="primary" :loading="ownSaving" @click="saveOwn">保存草稿</ElButton>
    </template>
  </ElDialog>

  <!-- 联合组合发起 -->
  <ElDialog v-model="jointVisible" title="发起联合组合" width="680px" destroy-on-close>
    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="bd-tip"
      title="分成比例只切分伙伴货款，平台服务费按每个子项各自的费率先扣；每一方分到的金额不能低于该方子项的最低到手。改价、改比例、换子项都要所有方重新同意。"
    />
    <ElForm label-width="110px">
      <ElFormItem label="组合名称" required>
        <ElInput v-model="jointForm.title" maxlength="64" />
      </ElFormItem>
      <ElFormItem label="组合价" required>
        <MoneyInput v-model="jointForm.price_cents" />
      </ElFormItem>
      <ElFormItem label="我方子项" required>
        <ElSelect v-model="jointForm.my_product_ids" multiple filterable placeholder="选择我方在售商品" style="width: 100%">
          <ElOption v-for="p in myProducts" :key="p.id" :label="p.title" :value="p.id" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="我方分成">
        <ElInputNumber v-model="jointForm.my_share_pct" :min="1" :max="99" :precision="2" /> <span class="ms-sub">%</span>
      </ElFormItem>
      <ElFormItem label="对方子项">
        <div class="bd-items">
          <div v-for="(iv, idx) in jointForm.invitees" :key="idx" class="bd-item">
            <ElInputNumber v-model="iv.product_id" :min="1" :controls="false" placeholder="对方商品编号" style="width: 160px" />
            <ElInputNumber v-model="iv.share_pct" :min="1" :max="99" :precision="2" />
            <span class="ms-sub">%</span>
            <ElButton link type="danger" :disabled="jointForm.invitees.length <= 1" @click="jointForm.invitees.splice(idx, 1)">移除</ElButton>
          </div>
          <ElButton link type="primary" :disabled="jointForm.invitees.length >= 3" @click="jointForm.invitees.push({ product_id: null, share_pct: 0 })">
            + 邀请伙伴（最多 4 方）
          </ElButton>
          <div class="ms-sub" :class="{ 'bd-bad': Math.abs(shareSum - 100) > 0.001 }">分成合计 {{ shareSum }}%（必须等于 100%）</div>
          <div class="ms-sub">填对方在售且开了「允许联合组合」的商品编号；对方管理员在「邀请我的」里同意。</div>
        </div>
      </ElFormItem>
    </ElForm>
    <template #footer>
      <ElButton @click="jointVisible = false">取消</ElButton>
      <ElButton type="primary" :loading="jointSaving" @click="saveJoint">保存草稿并邀请</ElButton>
    </template>
  </ElDialog>

  <ElDrawer v-model="jointDrawer" title="联合组合协议" size="620px">
    <template v-if="jointDetail">
      <dl class="pp-kv">
        <div><dt>组合</dt><dd>{{ jointDetail.title }}</dd></div>
        <div><dt>状态</dt><dd><SellerStatusTag :map="JOINT_STATUS" :value="jointDetail.status" /></dd></div>
        <div><dt>协议版本</dt><dd>v{{ jointDetail.version ?? 1 }}</dd></div>
        <div><dt>组合价</dt><dd>{{ formatCents(jointDetail.bundle_price_cents) }}</dd></div>
      </dl>
      <div class="ms-section-title">参与方</div>
      <ElTable :data="jointDetail.parties ?? []" size="small" border>
        <ElTableColumn label="伙伴" min-width="140">
          <template #default="{ row }">{{ row.partner_name ?? `伙伴 ${row.partner_id}` }}</template>
        </ElTableColumn>
        <ElTableColumn label="子项" min-width="160">
          <template #default="{ row }">{{ (row.children ?? []).map((c: any) => c.title).filter(Boolean).join('、') || `${row.child_product_ids?.length ?? 0} 件` }}</template>
        </ElTableColumn>
        <ElTableColumn label="分成" width="80" align="right">
          <template #default="{ row }">{{ (row.share_bp / 100).toFixed(2) }}%</template>
        </ElTableColumn>
        <ElTableColumn label="最低到手" width="100" align="right">
          <template #default="{ row }">{{ formatCents(row.min_net_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="同意" width="140">
          <template #default="{ row }">
            <ElTag v-if="row.consent_at" type="success" size="small">{{ formatDateTime(row.consent_at) }}</ElTag>
            <ElTag v-else type="warning" size="small">待同意</ElTag>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.bd-title {
  font-weight: 600;
}

.bd-tip {
  margin-bottom: 10px;
}

.bd-items {
  display: flex;
  flex-direction: column;
  gap: 8px;
  width: 100%;
}

.bd-item {
  display: flex;
  align-items: center;
  gap: 8px;
}

.bd-sum {
  margin: 0 8px;
}

.bd-bad {
  color: var(--el-color-danger);
}
</style>
