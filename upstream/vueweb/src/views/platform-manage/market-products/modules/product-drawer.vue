<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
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
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import {
  INSTALL_MODES,
  MoneyInput,
  PRICING_MODES,
  PRODUCT_STATUS,
  PRODUCT_TYPES,
  SellerStatusTag,
  VERSION_STATUS,
  handleSellerError,
  labelOf,
  metaOf,
  optionsOf,
  toastDualPending,
} from '@/components/market-seller';
import {
  changeAdminProductStatus,
  fetchAdminProduct,
  forceDelistProduct,
  recallProductVersion,
  saveAdminSku,
  securityUpdateRelease,
  updateAdminProduct,
} from '@/service/api/market-admin';

/**
 * 商品详情抽屉：资料、SKU、版本、状态日志。
 * 自营商品（owner_partner_id = 0）可编辑与流转状态；伙伴商品只读，只给强制下架 / 召回 / 强制安全更新（双人）。
 */
defineOptions({ name: 'MarketProductDrawer' });

const props = defineProps<{ productId: number | null }>();
const emit = defineEmits<{ 'update:productId': [v: number | null]; changed: [] }>();

const visible = computed({
  get: () => props.productId !== null,
  set: (v) => {
    if (!v) emit('update:productId', null);
  },
});

const loading = ref(false);
const p = ref<(Api.MarketPartner.Product & { status_log?: any[] }) | null>(null);
const isSelf = computed(() => Number(p.value?.owner_partner_id ?? 0) === 0);

async function load() {
  if (props.productId === null) return;
  loading.value = true;
  try {
    p.value = await fetchAdminProduct(props.productId);
    Object.assign(edit, {
      title: p.value.title,
      subtitle: p.value.subtitle ?? '',
      description: p.value.description ?? '',
      after_sale_days: p.value.after_sale_days ?? 7,
      allow_curated: Boolean(p.value.allow_curated),
    });
  } catch (e) {
    handleSellerError(e, '加载商品失败');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.productId,
  (id) => {
    p.value = null;
    if (id !== null) load();
  },
);

// ---------------- 资料编辑（自营） ----------------
const edit = reactive({ title: '', subtitle: '', description: '', after_sale_days: 7, allow_curated: false });
const saving = ref(false);

async function saveInfo() {
  if (!p.value) return;
  saving.value = true;
  try {
    await updateAdminProduct(p.value.id, { ...edit });
    ElMessage.success('已保存');
    await load();
    emit('changed');
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

// ---------------- 状态流转（自营） ----------------
const SELF_TARGETS: Record<string, string[]> = {
  DRAFT: ['APPROVED', 'ON_SALE'],
  IN_REVIEW: ['APPROVED', 'REJECTED'],
  APPROVED: ['ON_SALE', 'DRAFT'],
  REJECTED: ['DRAFT'],
  ON_SALE: ['OFF_SHELF', 'PAUSED'],
  PAUSED: ['ON_SALE', 'OFF_SHELF'],
  OFF_SHELF: ['ON_SALE', 'ARCHIVED'],
};
const targets = computed(() => SELF_TARGETS[String(p.value?.status ?? '')] ?? []);

async function transition(to: string) {
  if (!p.value) return;
  try {
    const { value } = await ElMessageBox.prompt(`把商品改为「${metaOf(PRODUCT_STATUS, to).label}」，请写原因（留痕）`, '状态流转', {
      inputValidator: (v) => !!v?.trim() || '请填写原因',
    });
    await changeAdminProductStatus(p.value.id, { to, reason: value });
    ElMessage.success('已更新');
    await load();
    emit('changed');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '状态流转失败');
  }
}

// ---------------- 双人：强制下架 / 召回 / 强制安全更新 ----------------
async function forceDelist() {
  if (!p.value) return;
  try {
    const { value } = await ElMessageBox.prompt(
      '强制下架不影响已售授权、服务与结算。含恶意代码 / 数据泄漏时请同时召回版本。请写明违规原因：',
      '发起强制下架（双人）',
      { inputValidator: (v) => !!v?.trim() || '请填写原因', confirmButtonText: '发起', type: 'warning' },
    );
    await forceDelistProduct(p.value.id, value);
    toastDualPending('强制下架');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起失败');
  }
}

async function recall(v: Api.MarketPartner.Version) {
  if (!p.value) return;
  try {
    const { value } = await ElMessageBox.prompt(`召回版本 ${v.version}：新装不再使用它，已装企业收到通知。请写原因：`, '发起召回（双人）', {
      inputValidator: (x) => !!x?.trim() || '请填写原因',
      confirmButtonText: '发起',
      type: 'warning',
    });
    await recallProductVersion(p.value.id, v.id, value);
    toastDualPending('召回');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起失败');
  }
}

async function securityUpdate(v: Api.MarketPartner.Version) {
  if (!p.value) return;
  try {
    const { value } = await ElMessageBox.prompt(`把版本 ${v.version} 作为强制安全更新推给全部已装企业。请写原因：`, '发起强制安全更新（双人）', {
      inputValidator: (x) => !!x?.trim() || '请填写原因',
      confirmButtonText: '发起',
      type: 'warning',
    });
    await securityUpdateRelease(p.value.id, v.id, value);
    toastDualPending('强制安全更新');
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '发起失败');
  }
}

// ---------------- SKU（自营） ----------------
const skuVisible = ref(false);
const skuSaving = ref(false);
const skuId = ref<number | undefined>();
const sku = reactive({
  name: '',
  pricing_mode: 'ONE_TIME',
  install_mode: 'COPY',
  list_price_cents: 0 as number | null,
  period_months: null as number | null,
  seats: null as number | null,
  update_months: 12 as number | null,
  trial_days: 0 as number | null,
  edition: '',
  status: 'ACTIVE',
});

const isSubscription = computed(() => ['SUBSCRIPTION', 'PER_SEAT'].includes(sku.pricing_mode));
/** C4：订阅 / 试用只能托管；免费、买断、全部模板只能副本 */
const expectedMode = computed(() => {
  if (['SERVICE', 'ADDON'].includes(String(p.value?.product_type))) return null;
  if (p.value?.product_type === 'TEMPLATE') return 'COPY';
  return isSubscription.value ? 'MANAGED' : 'COPY';
});
watch(expectedMode, (m) => {
  if (m) sku.install_mode = m;
});

function openSku(s?: Api.MarketPartner.Sku) {
  skuId.value = s?.id;
  Object.assign(sku, {
    name: s?.name ?? '',
    pricing_mode: s?.pricing_mode ?? 'ONE_TIME',
    install_mode: s?.install_mode ?? 'COPY',
    list_price_cents: s?.list_price_cents ?? 0,
    period_months: s?.period_months ?? null,
    seats: s?.seats ?? null,
    update_months: s?.update_months ?? 12,
    trial_days: s?.trial_days ?? 0,
    edition: s?.edition ?? '',
    status: s?.status ?? 'ACTIVE',
  });
  skuVisible.value = true;
}

async function saveSku() {
  if (!p.value) return;
  skuSaving.value = true;
  try {
    const body: Record<string, any> = { ...sku };
    for (const k of Object.keys(body)) if (body[k] === '' || body[k] === null) delete body[k];
    await saveAdminSku(p.value.id, body, skuId.value);
    ElMessage.success('规格已保存');
    skuVisible.value = false;
    await load();
  } catch (e) {
    handleSellerError(e, '保存规格失败');
  } finally {
    skuSaving.value = false;
  }
}
</script>

<template>
  <ElDrawer v-model="visible" size="760px" :title="p ? p.title : '商品详情'" destroy-on-close>
    <div v-loading="loading" class="pd">
      <template v-if="p">
        <div class="pd__head">
          <SellerStatusTag :map="PRODUCT_STATUS" :value="p.status" size="default" />
          <ElTag v-if="isSelf" type="primary" effect="plain">自营</ElTag>
          <ElTag v-else effect="plain">伙伴 {{ p.owner_partner_id }}</ElTag>
          <span class="ms-sub ms-mono">{{ p.code }}</span>
          <span class="ms-toolbar__grow" />
          <template v-if="isSelf">
            <ElButton v-for="t in targets" :key="t" size="small" @click="transition(t)">改为{{ metaOf(PRODUCT_STATUS, t).label }}</ElButton>
          </template>
          <ElButton v-if="['ON_SALE', 'PAUSED', 'APPROVED'].includes(p.status)" size="small" type="danger" plain @click="forceDelist">
            强制下架
          </ElButton>
        </div>

        <ElTabs>
          <ElTabPane label="资料">
            <dl class="pp-kv">
              <div>
                <dt>类型</dt>
                <dd>{{ labelOf(PRODUCT_TYPES, p.product_type) }}</dd>
              </div>
              <div>
                <dt>安装方式</dt>
                <dd>{{ labelOf(INSTALL_MODES, p.install_mode) }}</dd>
              </div>
              <div>
                <dt>售后期</dt>
                <dd>{{ p.after_sale_days ?? '—' }} 天</dd>
              </div>
              <div>
                <dt>来源</dt>
                <dd>{{ p.source_type || (isSelf ? '平台自营' : '—') }}</dd>
              </div>
            </dl>
            <ElForm v-if="isSelf" label-width="96px" class="pd__form">
              <ElFormItem label="标题">
                <ElInput v-model="edit.title" maxlength="128" />
              </ElFormItem>
              <ElFormItem label="副标题">
                <ElInput v-model="edit.subtitle" maxlength="255" />
              </ElFormItem>
              <ElFormItem label="详细说明">
                <ElInput v-model="edit.description" type="textarea" :rows="5" placeholder="禁外链与脚本" />
              </ElFormItem>
              <ElFormItem label="售后期（天）">
                <ElInputNumber v-model="edit.after_sale_days" :min="0" :max="90" />
              </ElFormItem>
              <ElFormItem label="允许策展">
                <ElSwitch v-model="edit.allow_curated" />
              </ElFormItem>
              <ElFormItem>
                <ElButton type="primary" :loading="saving" @click="saveInfo">保存资料</ElButton>
              </ElFormItem>
            </ElForm>
            <ElAlert v-else type="info" :closable="false" show-icon title="伙伴商品的资料由伙伴维护、经上架审核发布，平台在这里只读。" />
          </ElTabPane>

          <ElTabPane :label="`规格（${p.skus?.length ?? 0}）`">
            <div v-if="isSelf" class="ms-toolbar">
              <ElButton size="small" type="primary" @click="openSku()">新增规格</ElButton>
            </div>
            <ElTable :data="p.skus ?? []" size="small">
              <ElTableColumn label="规格" min-width="140">
                <template #default="{ row }">{{ row.name || row.sku_code || `#${row.id}` }}</template>
              </ElTableColumn>
              <ElTableColumn label="定价模式" width="110">
                <template #default="{ row }">{{ labelOf(PRICING_MODES, row.pricing_mode) }}</template>
              </ElTableColumn>
              <ElTableColumn label="标价" width="110">
                <template #default="{ row }">{{ formatCents(row.list_price_cents) }}</template>
              </ElTableColumn>
              <ElTableColumn label="安装" width="80">
                <template #default="{ row }">{{ labelOf(INSTALL_MODES, row.install_mode) }}</template>
              </ElTableColumn>
              <ElTableColumn label="期限 / 席位" width="110">
                <template #default="{ row }">
                  {{ row.period_months ? `${row.period_months} 月` : '—' }} / {{ row.seats ?? '—' }}
                </template>
              </ElTableColumn>
              <ElTableColumn prop="status" label="状态" width="90" />
              <ElTableColumn v-if="isSelf" label="" width="70">
                <template #default="{ row }">
                  <ElButton link type="primary" @click="openSku(row)">编辑</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane :label="`版本（${p.versions?.length ?? 0}）`">
            <ElTable :data="p.versions ?? []" size="small">
              <ElTableColumn prop="version" label="版本" width="100" />
              <ElTableColumn label="状态" width="110">
                <template #default="{ row }">
                  <SellerStatusTag :map="VERSION_STATUS" :value="row.review_status" />
                </template>
              </ElTableColumn>
              <ElTableColumn prop="channel" label="通道" width="90" />
              <ElTableColumn label="包哈希" min-width="140">
                <template #default="{ row }">
                  <span class="ms-mono">{{ row.package_sha256 ? `${String(row.package_sha256).slice(0, 12)}…` : '—' }}</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="发布时间" width="140">
                <template #default="{ row }">{{ formatDateTime(row.released_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="" width="170" fixed="right">
                <template #default="{ row }">
                  <template v-if="['RELEASED', 'SUPERSEDED'].includes(row.review_status)">
                    <ElButton link type="danger" @click="recall(row)">召回</ElButton>
                    <ElButton link type="warning" @click="securityUpdate(row)">强制安全更新</ElButton>
                  </template>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane label="状态日志">
            <ElTable :data="p.status_log ?? []" size="small">
              <ElTableColumn label="时间" width="150">
                <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="变化" width="200">
                <template #default="{ row }">
                  {{ metaOf(PRODUCT_STATUS, row.from_status ?? row.from).label }} → {{ metaOf(PRODUCT_STATUS, row.to_status ?? row.to).label }}
                </template>
              </ElTableColumn>
              <ElTableColumn prop="reason" label="原因" min-width="200" />
              <ElTableColumn label="操作人" width="90">
                <template #default="{ row }">{{ row.operator_id ?? row.user_id ?? '—' }}</template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>
        </ElTabs>
      </template>
    </div>

    <ElDialog v-model="skuVisible" :title="skuId ? '编辑规格' : '新增规格'" width="520px" append-to-body>
      <ElForm label-width="100px">
        <ElFormItem label="规格名">
          <ElInput v-model="sku.name" maxlength="64" placeholder="如：标准版 / 年付" />
        </ElFormItem>
        <ElFormItem label="定价模式" required>
          <ElSelect v-model="sku.pricing_mode">
            <ElOption v-for="o in optionsOf(PRICING_MODES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="安装方式">
          <ElSelect v-model="sku.install_mode" :disabled="!!expectedMode">
            <ElOption value="COPY" label="副本" />
            <ElOption value="MANAGED" label="托管" />
          </ElSelect>
          <div v-if="expectedMode" class="ms-sub">订阅 / 试用只能托管；免费、买断、全部模板只能副本（契约 C4），已自动选好。</div>
        </ElFormItem>
        <ElFormItem label="标价">
          <MoneyInput v-model="sku.list_price_cents" />
        </ElFormItem>
        <ElFormItem v-if="isSubscription" label="订阅期（月）">
          <ElInputNumber v-model="sku.period_months" :min="1" :max="120" />
        </ElFormItem>
        <ElFormItem v-if="sku.pricing_mode === 'PER_SEAT'" label="席位数">
          <ElInputNumber v-model="sku.seats" :min="1" />
        </ElFormItem>
        <ElFormItem label="更新服务（月）">
          <ElInputNumber v-model="sku.update_months" :min="0" :max="120" />
        </ElFormItem>
        <ElFormItem v-if="isSubscription" label="试用天数">
          <ElInputNumber v-model="sku.trial_days" :min="0" :max="90" />
        </ElFormItem>
        <ElFormItem label="版本档">
          <ElInput v-model="sku.edition" maxlength="32" placeholder="可选，如 basic / pro" />
        </ElFormItem>
        <ElFormItem label="状态">
          <ElSelect v-model="sku.status">
            <ElOption value="ACTIVE" label="启用" />
            <ElOption value="DISABLED" label="停用" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="skuVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="skuSaving" @click="saveSku">保存</ElButton>
      </template>
    </ElDialog>
  </ElDrawer>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.pd {
  min-height: 200px;

  &__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
  }

  &__form {
    margin-top: 16px;
  }
}
</style>
