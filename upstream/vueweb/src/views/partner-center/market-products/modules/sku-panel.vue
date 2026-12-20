<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
  vLoading,
} from 'element-plus';
import { formatCents, formatDate } from '@/components/billing/billing-format';
import {
  INSTALL_MODES,
  MoneyInput,
  PRICING_MODES,
  PRODUCT_STATUS,
  PriceCheckPanel,
  SellerStatusTag,
  handleSellerError,
  labelOf,
} from '@/components/market-seller';
import {
  endPartnerPromo,
  fetchPartnerProduct,
  fetchPartnerProducts,
  savePartnerPromo,
  savePartnerSku,
  validatePartnerPricing,
} from '@/service/api/market-partner';
import { debounce } from './seller-roles';

/**
 * 商品管理 ·「规格与价格」：SKU 列表与编辑抽屉、促销排期。
 * 价格只信服务端（MZ6）：输入时 300ms 防抖调 pricing/validate 给区间、建议价、服务费、到手；保存时后端再校验一次（定价阻断码弹窗）。
 * 划线价（原价）不能自填（K10）：系统按近 30 天最低成交价算，表单里不给这个字段。
 * 定价模式与安装模式的搭配照 C4：订阅只能托管，免费 / 买断 / 模板只能副本——这里自动带出，不让伙伴选错。
 */
defineOptions({ name: 'MarketSkuPanel' });

const props = defineProps<{ productId: number | null; canEdit: boolean; listingRoleId?: number | null }>();
const emit = defineEmits<{ 'update:productId': [id: number | null] }>();

const productOptions = ref<Api.MarketPartner.Product[]>([]);
const product = ref<Api.MarketPartner.Product | null>(null);
const loading = ref(false);

const pid = computed({
  get: () => props.productId,
  set: (v) => emit('update:productId', v ?? null),
});

async function loadOptions() {
  try {
    const r = await fetchPartnerProducts({ per_page: 100 });
    productOptions.value = r.items.filter((p) => p.product_type !== 'BUNDLE');
  } catch {
    productOptions.value = [];
  }
}

async function loadProduct() {
  if (!props.productId) {
    product.value = null;
    return;
  }
  loading.value = true;
  try {
    product.value = await fetchPartnerProduct(props.productId);
  } catch (e) {
    handleSellerError(e, '商品加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  loadOptions();
  loadProduct();
});
watch(() => props.productId, loadProduct);

const skus = computed(() => product.value?.skus ?? []);
const isTemplate = computed(() => product.value?.product_type === 'TEMPLATE');
const isService = computed(() => product.value?.product_type === 'SERVICE');

const modeOptions = computed(() => {
  const all = Object.entries(PRICING_MODES).map(([value, label]) => ({ value, label }));
  if (isService.value) return all.filter((o) => ['FIXED_SERVICE', 'PER_MANDAY', 'MILESTONE', 'QUOTE'].includes(o.value));
  if (isTemplate.value) return all.filter((o) => ['FREE', 'ONE_TIME'].includes(o.value));
  return all.filter((o) => ['FREE', 'ONE_TIME', 'SUBSCRIPTION', 'PER_SEAT', 'QUOTE'].includes(o.value));
});

// ---------------- SKU 抽屉 ----------------

interface SkuForm {
  id?: number;
  name: string;
  pricing_mode: string;
  list_price_cents: number | null;
  period_months: number | null;
  seats: number | null;
  edition: string;
  trial_days: number | null;
  update_months: number | null;
}

const drawer = ref(false);
const saving = ref(false);
const form = reactive<SkuForm>({
  name: '',
  pricing_mode: 'ONE_TIME',
  list_price_cents: null,
  period_months: null,
  seats: null,
  edition: '',
  trial_days: null,
  update_months: 12,
});

const isSub = computed(() => ['SUBSCRIPTION', 'PER_SEAT'].includes(form.pricing_mode));
/** C4：订阅只能托管，其余只能副本 */
const installMode = computed(() => (isService.value ? null : isSub.value ? 'MANAGED' : 'COPY'));

function openSku(s?: Api.MarketPartner.Sku) {
  Object.assign(form, {
    id: s?.id,
    name: s?.name ?? '',
    pricing_mode: s?.pricing_mode ?? modeOptions.value[0]?.value ?? 'ONE_TIME',
    list_price_cents: s?.list_price_cents ?? null,
    period_months: s?.period_months ?? null,
    seats: s?.seats ?? null,
    edition: s?.edition ?? '',
    trial_days: s?.trial_days ?? null,
    update_months: s?.update_months ?? 12,
  });
  check.value = null;
  drawer.value = true;
  runCheck();
}

const check = ref<Api.MarketPartner.PricingValidateResp | null>(null);
const checking = ref(false);

async function doCheck() {
  if (!product.value || form.pricing_mode === 'QUOTE') {
    check.value = null;
    return;
  }
  const price = form.pricing_mode === 'FREE' ? 0 : form.list_price_cents;
  if (price === null || price === undefined) return;
  checking.value = true;
  try {
    check.value = await validatePartnerPricing({
      product_id: product.value.id,
      listing_role_id: product.value.listing_role_id ?? props.listingRoleId ?? null,
      sku: { pricing_mode: form.pricing_mode, price_cents: price, period_months: form.period_months, seats: form.seats },
    });
  } catch (e) {
    // 校验口不可用时不打断编辑：保存时后端还会再校验一次
    handleSellerError(e, '价格校验暂不可用', { silent: true });
    check.value = null;
  } finally {
    checking.value = false;
  }
}

const runCheck = debounce(doCheck, 300);
watch(() => [form.pricing_mode, form.list_price_cents, form.period_months, form.seats], () => drawer.value && runCheck());

function applySuggested() {
  const v = check.value?.allowed?.suggested_cents;
  if (v !== null && v !== undefined) form.list_price_cents = v;
}

async function saveSku() {
  if (!product.value) return;
  if (form.pricing_mode !== 'FREE' && form.pricing_mode !== 'QUOTE' && (form.list_price_cents === null || form.list_price_cents <= 0)) {
    ElMessage.warning('请填写标价');
    return;
  }
  if (isSub.value && !form.period_months) {
    ElMessage.warning('订阅规格要填写期限（月）');
    return;
  }
  saving.value = true;
  try {
    await savePartnerSku(
      product.value.id,
      {
        name: form.name || null,
        pricing_mode: form.pricing_mode,
        install_mode: installMode.value,
        list_price_cents: form.pricing_mode === 'FREE' ? 0 : form.list_price_cents,
        period_months: isSub.value ? form.period_months : null,
        seats: form.pricing_mode === 'PER_SEAT' ? form.seats : null,
        edition: form.edition || null,
        trial_days: isSub.value ? form.trial_days : null,
        update_months: isSub.value ? null : form.update_months,
      },
      form.id,
    );
    ElMessage.success(check.value?.warnings?.length ? '已保存：调价幅度较大，将进入人工复核' : '已保存');
    drawer.value = false;
    loadProduct();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

// ---------------- 促销排期 ----------------

const promoVisible = ref(false);
const promoSku = ref<Api.MarketPartner.Sku | null>(null);
const promoForm = reactive<{ price_cents: number | null; range: [string, string] | null }>({ price_cents: null, range: null });
const promoCheck = ref<Api.MarketPartner.PricingValidateResp | null>(null);
const promoSaving = ref(false);

function openPromo(s: Api.MarketPartner.Sku) {
  promoSku.value = s;
  promoForm.price_cents = null;
  promoForm.range = null;
  promoCheck.value = null;
  promoVisible.value = true;
}

const runPromoCheck = debounce(async () => {
  const s = promoSku.value;
  if (!product.value || !s || !promoForm.price_cents || !promoForm.range) return;
  try {
    promoCheck.value = await validatePartnerPricing({
      product_id: product.value.id,
      listing_role_id: product.value.listing_role_id ?? props.listingRoleId ?? null,
      sku: { pricing_mode: s.pricing_mode, price_cents: s.list_price_cents },
      promo: { price_cents: promoForm.price_cents, from: promoForm.range[0], to: promoForm.range[1] },
    });
  } catch (e) {
    handleSellerError(e, '价格校验暂不可用', { silent: true });
    promoCheck.value = null;
  }
}, 300);
watch(() => [promoForm.price_cents, promoForm.range], () => promoVisible.value && runPromoCheck());

async function savePromo() {
  const s = promoSku.value;
  if (!product.value || !s || !promoForm.price_cents || !promoForm.range) {
    ElMessage.warning('请填写促销价和起止日期');
    return;
  }
  if (promoForm.price_cents >= s.list_price_cents) {
    ElMessage.warning('促销价要低于标价');
    return;
  }
  promoSaving.value = true;
  try {
    await savePartnerPromo(product.value.id, {
      sku_id: s.id,
      price_cents: promoForm.price_cents,
      from: promoForm.range[0],
      to: promoForm.range[1],
    });
    ElMessage.success('促销已排期');
    promoVisible.value = false;
    loadProduct();
  } catch (e) {
    handleSellerError(e, '排期失败');
  } finally {
    promoSaving.value = false;
  }
}

async function endPromo(s: Api.MarketPartner.Sku) {
  if (!product.value || !s.promo?.id) return;
  try {
    await ElMessageBox.confirm('促销期内不能改促销价，只能提前结束。结束后一段时间内不能把标价调高（防先涨后降）。确定结束？', '提前结束促销', {
      type: 'warning',
    });
  } catch {
    return;
  }
  try {
    await endPartnerPromo(product.value.id, s.promo.id);
    ElMessage.success('促销已结束');
    loadProduct();
  } catch (e) {
    handleSellerError(e, '操作失败');
  }
}
</script>

<template>
  <div>
    <div class="ms-toolbar">
      <ElSelect v-model="pid" filterable placeholder="选择商品" style="width: 320px" @visible-change="(v: boolean) => v && !productOptions.length && loadOptions()">
        <ElOption v-for="p in productOptions" :key="p.id" :label="p.title" :value="p.id" />
      </ElSelect>
      <template v-if="product">
        <SellerStatusTag :map="PRODUCT_STATUS" :value="product.status" />
        <ElTag v-if="product.price_status === 'NEEDS_ADJUST'" type="warning" size="small">价格待调整</ElTag>
      </template>
      <span class="ms-toolbar__grow" />
      <ElButton v-if="product && canEdit" type="primary" @click="openSku()">新增规格</ElButton>
    </div>

    <ElAlert
      type="info"
      :closable="false"
      show-icon
      class="sku-k10"
      title="划线价（原价）由系统按近 30 天最低成交价自动计算，不能自己填写；降价不给已购买家退差价，但会记入「价格稳定性」指标。"
    />

    <ElEmpty v-if="!product && !loading" description="先选择一个商品" />
    <ElTable v-else v-loading="loading" :data="skus" empty-text="还没有规格">
      <ElTableColumn label="规格" min-width="160">
        <template #default="{ row }">
          <div class="sku-name">{{ row.name || row.edition || '默认规格' }}</div>
          <div class="ms-sub ms-mono">{{ row.sku_code }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="定价模式" width="120">
        <template #default="{ row }">
          {{ labelOf(PRICING_MODES, row.pricing_mode) }}
          <div class="ms-sub">{{ labelOf(INSTALL_MODES, row.install_mode) }}</div>
        </template>
      </ElTableColumn>
      <ElTableColumn label="标价" width="120" align="right">
        <template #default="{ row }">{{ row.pricing_mode === 'QUOTE' ? '询价' : formatCents(row.list_price_cents) }}</template>
      </ElTableColumn>
      <ElTableColumn label="期限 / 席位" width="120">
        <template #default="{ row }">
          <span v-if="row.period_months">{{ row.period_months }} 个月</span>
          <span v-if="row.seats"> · {{ row.seats }} 席</span>
          <span v-if="!row.period_months && !row.seats" class="ms-sub">永久</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="促销" min-width="200">
        <template #default="{ row }">
          <template v-if="row.promo">
            <ElTag type="danger" size="small">{{ formatCents(row.promo.price_cents) }}</ElTag>
            <span class="ms-sub"> {{ formatDate(row.promo.from) }} ~ {{ formatDate(row.promo.to) }}</span>
          </template>
          <span v-else class="ms-sub">无</span>
        </template>
      </ElTableColumn>
      <ElTableColumn v-if="canEdit" label="操作" width="200" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click="openSku(row)">改价 / 编辑</ElButton>
          <ElButton v-if="!row.promo && row.pricing_mode !== 'FREE' && row.pricing_mode !== 'QUOTE'" link type="primary" @click="openPromo(row)">促销排期</ElButton>
          <ElButton v-if="row.promo?.id" link type="warning" @click="endPromo(row)">提前结束</ElButton>
        </template>
      </ElTableColumn>
    </ElTable>

    <ElDrawer v-model="drawer" :title="form.id ? '编辑规格' : '新增规格'" size="560px" destroy-on-close>
      <ElForm label-width="100px">
        <ElFormItem label="规格名">
          <ElInput v-model="form.name" placeholder="例如：标准版 / 年付 / 20 席" maxlength="64" />
        </ElFormItem>
        <ElFormItem label="定价模式" required>
          <ElSelect v-model="form.pricing_mode">
            <ElOption v-for="o in modeOptions" :key="o.value" :label="o.label" :value="o.value" />
          </ElSelect>
          <div v-if="installMode" class="ms-sub sku-hint">
            安装方式：{{ labelOf(INSTALL_MODES, installMode) }}（{{ installMode === 'MANAGED' ? '订阅只能托管，可持续升级' : '免费 / 买断 / 模板只能装副本' }}）
          </div>
        </ElFormItem>
        <ElFormItem v-if="form.pricing_mode !== 'FREE' && form.pricing_mode !== 'QUOTE'" label="标价" required>
          <MoneyInput v-model="form.list_price_cents" />
          <ElButton v-if="check?.allowed?.suggested_cents" link type="primary" class="sku-suggest" @click="applySuggested">
            用建议价 {{ formatCents(check.allowed.suggested_cents) }}
          </ElButton>
        </ElFormItem>
        <ElFormItem v-if="isSub" label="期限（月）" required>
          <ElInputNumber v-model="form.period_months" :min="1" :max="120" />
        </ElFormItem>
        <ElFormItem v-if="form.pricing_mode === 'PER_SEAT'" label="席位数">
          <ElInputNumber v-model="form.seats" :min="1" />
        </ElFormItem>
        <ElFormItem label="版本档">
          <ElInput v-model="form.edition" placeholder="选填：基础版 / 专业版（同商品多档）" maxlength="32" />
        </ElFormItem>
        <ElFormItem v-if="isSub" label="试用天数">
          <ElInputNumber v-model="form.trial_days" :min="0" :max="90" />
          <div class="ms-sub sku-hint">试用规则（天数上限、算力谁出）由平台定价规则决定</div>
        </ElFormItem>
        <ElFormItem v-if="!isSub && !isService" label="更新服务（月）">
          <ElInputNumber v-model="form.update_months" :min="0" :max="120" />
          <div class="ms-sub sku-hint">买断后免费升级的期限；到期后买家可另购更新服务</div>
        </ElFormItem>
      </ElForm>

      <div v-loading="checking" class="sku-check">
        <div class="ms-section-title">实时校验</div>
        <PriceCheckPanel v-if="check" :result="check" />
        <p v-else class="ms-sub">{{ form.pricing_mode === 'QUOTE' ? '询价规格不需要标价，买家询价后由你报价。' : '填写标价后自动校验。' }}</p>
      </div>

      <template #footer>
        <ElButton @click="drawer = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="Boolean(check && check.errors.length)" @click="saveSku">保存</ElButton>
      </template>
    </ElDrawer>

    <ElDialog v-model="promoVisible" title="促销排期" width="560px" destroy-on-close>
      <ElForm label-width="90px">
        <ElFormItem label="标价">{{ formatCents(promoSku?.list_price_cents) }}</ElFormItem>
        <ElFormItem label="促销价" required>
          <MoneyInput v-model="promoForm.price_cents" />
        </ElFormItem>
        <ElFormItem label="起止日期" required>
          <ElDatePicker v-model="promoForm.range" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" />
        </ElFormItem>
      </ElForm>
      <p class="ms-sub">单次促销天数、90 天内次数、最大折扣、促销价下限都由平台规则决定；促销期内不能改促销价，只能提前结束。</p>
      <PriceCheckPanel v-if="promoCheck" :result="promoCheck" :show-trace="false" compact />
      <template #footer>
        <ElButton @click="promoVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="promoSaving" :disabled="Boolean(promoCheck && promoCheck.errors.length)" @click="savePromo">排期</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market-seller/seller.scss' as *;

.sku-k10 {
  margin-bottom: 12px;
}

.sku-name {
  font-weight: 600;
}

.sku-hint {
  width: 100%;
  margin-top: 4px;
}

.sku-suggest {
  margin-left: 8px;
}

.sku-check {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px dashed var(--el-border-color);
}
</style>
