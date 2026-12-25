<script setup lang="ts">
import { computed, nextTick, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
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
} from '@/components/market-seller';
import {
  changeAdminProductStatus,
  saveAdminSku,
  securityUpdateRelease,
} from '@/service/api/market-admin';
import {
  APPEAL_KINDS,
  APPEAL_STATUS,
  HOLD_KINDS,
  PACKAGELESS,
  REQUEST_STATUS,
  governError,
  governErrorText,
  reasonName,
  refreshTodoSummary,
  requestActionName,
  submitPackageless,
} from '@/components/market-govern';
import { fetchBoardProduct, normalizeAppeal, normalizeRequest } from '@/service/api/market-govern';
import type { BoardRow, ProductHold } from '@/service/api/market-govern';
import { rowButtons } from './board-rules';
import type { RowButton } from './board-rules';
import InfoForm from './info-form.vue';
import ReleasePanel from './release-panel.vue';
import RowActions from './row-actions.vue';

/**
 * 商品详情抽屉：能做什么（只按后端 actions）、平台限制、上架进度、资料、规格、版本、审批与申诉、操作记录。
 * 自营商品可编辑；伙伴商品只读，处理都走「申请」，由另一位平台人员批准。上架 / 下架 / 删除等弹窗在列表页统一开。
 */
defineOptions({ name: 'MarketProductDrawer' });

const props = defineProps<{ productId: number | null }>();
const tab = defineModel<string>('tab', { default: 'info' });
const emit = defineEmits<{ 'update:productId': [v: number | null]; changed: []; act: [row: BoardRow, b: RowButton] }>();

const visible = computed({
  get: () => props.productId !== null,
  set: (v) => {
    if (!v) emit('update:productId', null);
  },
});

const loading = ref(false);
const p = ref<(Api.MarketPartner.Product & Record<string, any>) | null>(null);
const error = ref('');
/** 每次重新加载加一，进度那块跟着刷新 */
const stamp = ref(0);
const isSelf = computed(() => Number(p.value?.owner_partner_id ?? 0) === 0);

/** 详情里也要有列表那几个字段；老接口只有 owner_partner_id 时补成同样的样子 */
const row = computed<BoardRow | null>(() => {
  const d = p.value;
  if (!d) return null;
  const owner = d.owner && typeof d.owner === 'object' ? d.owner : { id: Number(d.owner_partner_id ?? 0), name: isSelf.value ? '平台自营' : `伙伴 ${d.owner_partner_id}`, is_platform: isSelf.value };
  return { ...d, owner, installs: d.installs ?? d.impact?.installs ?? null } as unknown as BoardRow;
});
const holds = computed<ProductHold[]>(() => (p.value?.holds ?? []).filter((h: ProductHold) => !h.status || h.status === 'ACTIVE'));
const reviews = computed(() => (p.value?.reviews ?? []).map(normalizeRequest));
const appeals = computed(() => (p.value?.appeals ?? []).map(normalizeAppeal));
/** 审计记录里的动作名；没列到的统一写「修改商品」，不把英文代码露出来 */
const AUDIT_NAMES: Record<string, string> = {
  'dual_review.request': '发起审批',
  'dual_review.approve': '批准',
  'dual_review.reject': '驳回',
  'dual_review.withdraw': '撤回审批',
  'govern.product.delete': '删除商品',
  'govern.product.restore': '找回商品',
  'govern.product.delete_due': '到期执行删除',
  'govern.product.emergency_pause': '紧急暂停',
  'govern.partner.message': '通知伙伴',
  'govern.appeal.accept': '申诉成立',
  'govern.appeal.reject': '申诉不成立',
};
/** 操作记录 = 状态变化 + 审计，后端已合并排好 */
const operations = computed(() =>
  (p.value?.operations ?? p.value?.status_log ?? []).map((o: any) => {
    const from = o.from_status ?? o.from;
    const to = o.to_status ?? o.to;
    return {
      at: o.at ?? o.created_at,
      what: to ? `${from ? `${o.from_text ?? metaOf(PRODUCT_STATUS, from).label} → ` : ''}${o.to_text ?? metaOf(PRODUCT_STATUS, to).label}` : (AUDIT_NAMES[o.action] ?? '修改商品'),
      reason: o.reason ?? '',
      who: o.operator_name ?? o.user_name ?? (o.operator_id || o.user_id ? `编号 ${o.operator_id ?? o.user_id}` : '系统'),
    };
  }),
);

let seq = 0;
async function load() {
  if (props.productId === null) return;
  const n = ++seq;
  loading.value = true;
  try {
    const d = (await fetchBoardProduct(props.productId)) as Api.MarketPartner.Product & Record<string, any>;
    if (n !== seq) return;
    p.value = d;
    error.value = '';
    stamp.value += 1;
  } catch (e) {
    if (n === seq) error.value = governErrorText(e, '商品没读到，请再试一次');
  } finally {
    if (n === seq) loading.value = false;
  }
}
defineExpose({ reload: load });

watch(
  () => props.productId,
  (id) => {
    p.value = null;
    error.value = '';
    if (id !== null) load();
  },
  { immediate: true },
);

// ---------------- 操作 ----------------
/** 组合、服务没有安装包，直接提审 */
async function submitNoPackage() {
  if (row.value && (await submitPackageless(row.value))) onReleased();
}

/** 上架前先看价格过不过规则，免得填完原因才被拒 */
function act(b: RowButton) {
  if (!row.value) return;
  if (b.key === 'edit' || b.key === 'submit') {
    if (b.key === 'edit') jump('title');
    else if (PACKAGELESS.includes(String(p.value?.product_type))) submitNoPackage();
    else if (submittable.value) release.value?.submit(submittable.value);
    else ElMessage.warning('还没有能提交的版本，请先点「打新版本」');
    return;
  }
  const bad = b.key === 'list' && isSelf.value ? (release.value?.priceErrors() ?? []) : [];
  if (bad.length) {
    ElMessage.warning(`价格不符合当前定价规则，先改好再上架。${bad.join('；')}`);
    jump('price');
    return;
  }
  emit('act', row.value, b);
}
const submittable = computed(() => (p.value?.versions ?? []).find((v) => release.value?.canSubmit(v.id))?.id ?? 0);

/** 审核没通过、或通过了又想改的自营商品，可以退回草稿 */
const canDraft = computed(() => isSelf.value && !p.value?.deleted_at && ['APPROVED', 'REJECTED'].includes(String(p.value?.status)));
const drafting = ref(false);
async function backToDraft() {
  if (!p.value || drafting.value) return;
  try {
    const { value } = await ElMessageBox.prompt('退回草稿后可以继续改资料，要卖需重新提交审核。请写原因：', '退回草稿', { inputValidator: (v) => !!v?.trim() || '先写原因' });
    drafting.value = true;
    await changeAdminProductStatus(p.value.id, { to: 'DRAFT', reason: value.trim() });
    ElMessage.success('已退回草稿');
    await onReleased();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') governError(e, '没有退回成功');
  } finally {
    drafting.value = false;
  }
}

// ---------------- 打新版本 / 提交审核（自营，见 release-panel.vue） ----------------
const FLOW_TYPES = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL'];
const release = ref<InstanceType<typeof ReleasePanel> | null>(null);
const infoForm = ref<InstanceType<typeof InfoForm> | null>(null);

/** 资料、规格、状态变了：抽屉和进度一起刷新 */
async function onReleased() {
  await load();
  emit('changed');
}

/** 「还缺什么」点一下跳到要改的地方 */
async function jump(field: string) {
  tab.value = ['skus', 'price'].includes(field) ? 'sku' : 'info';
  await nextTick();
  if (tab.value === 'info') infoForm.value?.focus(field);
}

// ---------------- 召回 / 强制安全更新（都要另一位平台人员批准） ----------------
function recall() {
  if (!row.value) return;
  const b = rowButtons(row.value).more.find((x) => x.key === 'recall');
  if (b) emit('act', row.value, b);
}
const canRecall = computed(() => Boolean(row.value?.actions?.find((a) => a.key === 'recall')?.enabled));
const recallable = (v: { review_status?: string }) => ['RELEASED', 'SUPERSEDED'].includes(String(v.review_status));

async function securityUpdate(v: Api.MarketPartner.Version) {
  if (!p.value) return;
  try {
    const { value } = await ElMessageBox.prompt(`把版本 ${v.version} 作为强制安全更新推给全部已装企业。提交后要由另一位平台人员批准才会执行。请写原因：`, '申请强制安全更新', {
      inputValidator: (x) => !!x?.trim() || '请填写原因',
      confirmButtonText: '提交审批',
      type: 'warning',
    });
    await securityUpdateRelease(p.value.id, v.id, value);
    ElMessage.success('已提交，等另一位平台人员审批');
    refreshTodoSummary();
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
/** C4：订阅 / 试用只能平台持续更新（MANAGED）；免费、买断、全部模板只能一次性安装（COPY） */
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
  <ElDrawer v-model="visible" size="min(760px, 100vw)" :title="p ? p.title : '商品详情'" destroy-on-close>
    <div v-loading="loading" class="pd">
      <ElAlert v-if="error" type="error" show-icon :closable="false" :title="error"><ElButton size="small" @click="load">再读一次</ElButton></ElAlert>
      <template v-if="p">
        <div class="pd__head">
          <ElTag v-if="p.deleted_at" type="info">已删除</ElTag>
          <SellerStatusTag :map="PRODUCT_STATUS" :value="p.status" size="default" />
          <ElTag :type="isSelf ? 'primary' : 'info'" effect="plain">{{ isSelf ? '平台自营' : row?.owner.name }}</ElTag>
          <span class="ms-sub ms-mono">{{ p.code }}</span>
          <span class="ms-toolbar__grow" />
          <RowActions v-if="row" :row="row" @act="act" />
          <ElButton v-if="canDraft" size="small" :loading="drafting" @click="backToDraft">退回草稿</ElButton>
        </div>
        <ElAlert v-for="h in holds" :key="h.id ?? h.kind" type="warning" show-icon :closable="false" :title="`${HOLD_KINDS[h.kind] ?? '平台限制'}：${[reasonName(h.reason_code), h.reason].filter(Boolean).join('，') || '没有写原因'}`">
          <span v-if="h.appeal_due_at">伙伴可以申诉到 {{ formatDateTime(h.appeal_due_at) }}。</span>
          <span v-if="h.delete_due_at">到 {{ formatDateTime(h.delete_due_at) }} 没有申诉就可以删除。</span>
          <span v-if="h.until_at">到 {{ formatDateTime(h.until_at) }} 没有批准就自动恢复销售。</span>
        </ElAlert>

        <ReleasePanel v-if="isSelf && !p.deleted_at && FLOW_TYPES.includes(p.product_type)" ref="release" :product-id="p.id" :stamp="stamp" @changed="onReleased" @jump="jump" />

        <ElTabs v-model="tab">
          <ElTabPane label="资料" name="info">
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
            <InfoForm v-if="isSelf" ref="infoForm" :product="p" @saved="onReleased" />
            <ElAlert v-else type="info" :closable="false" show-icon title="伙伴商品的资料由伙伴维护、经上架审核发布，平台在这里只读。" />
          </ElTabPane>

          <ElTabPane :label="`规格（${p.skus?.length ?? 0}）`" name="sku">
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

          <ElTabPane :label="`版本（${p.versions?.length ?? 0}）`" name="version">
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
                  <template v-if="recallable(row)">
                    <ElButton v-if="canRecall" link type="danger" @click="recall">召回</ElButton>
                    <ElButton link type="warning" @click="securityUpdate(row)">强制安全更新</ElButton>
                  </template>
                  <ElButton v-if="release?.canSubmit(row.id)" link type="primary" @click="release?.submit(row.id)">提交审核</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
          </ElTabPane>

          <ElTabPane :label="`审批与申诉（${reviews.length + appeals.length}）`" name="govern">
            <ElEmpty v-if="!reviews.length && !appeals.length" :image-size="60" description="没有审批和申诉记录" />
            <ul class="pd__list">
              <li v-for="a in appeals" :key="`a${a.id}`">
                <b>伙伴{{ APPEAL_KINDS[a.kind] ?? '申诉' }}</b> <ElTag size="small" :type="APPEAL_STATUS[a.status]?.type ?? 'info'">{{ APPEAL_STATUS[a.status]?.label ?? a.status }}</ElTag>
                <ElButton v-if="a.status === 'OPEN'" link type="primary" @click="$router.push('/platform-manage/market-todo?tab=appeals')">去处理</ElButton>
                <p>{{ a.content }}</p>
                <p v-if="a.reply">平台答复：{{ a.reply }}</p>
              </li>
              <li v-for="q in reviews" :key="`r${q.id}`">
                <b>{{ requestActionName(q.action) }}</b> <ElTag size="small" :type="REQUEST_STATUS[q.status]?.type ?? 'info'">{{ REQUEST_STATUS[q.status]?.label ?? q.status }}</ElTag>
                <span class="ms-sub"> {{ formatDateTime(q.created_at) }}{{ q.requested_by_name ? `，${q.requested_by_name}发起` : '' }}{{ q.reviewed_by_name ? `，${q.reviewed_by_name}处理` : '' }}</span>
                <p>原因：{{ [reasonName(q.reason_code), q.reason].filter(Boolean).join('，') || '没有写' }}</p>
                <p v-if="q.error">没有执行成功：{{ q.error }}</p>
              </li>
            </ul>
          </ElTabPane>

          <ElTabPane label="操作记录" name="log">
            <ElTable :data="operations" size="small">
              <ElTableColumn label="时间" width="150"><template #default="{ row }">{{ formatDateTime(row.at) }}</template></ElTableColumn>
              <ElTableColumn prop="what" label="做了什么" min-width="160" />
              <ElTableColumn prop="reason" label="原因" min-width="160" />
              <ElTableColumn prop="who" label="操作人" width="100" />
            </ElTable>
          </ElTabPane>
        </ElTabs>
      </template>
    </div>

    <ElDialog v-model="skuVisible" :title="skuId ? '编辑规格' : '新增规格'" width="min(520px, calc(100vw - 24px))" append-to-body>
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
            <ElOption value="COPY" label="一次性安装" />
            <ElOption value="MANAGED" label="平台持续更新" />
          </ElSelect>
          <div v-if="expectedMode" class="ms-sub">订阅、试用只能是平台持续更新；免费、买断和模板只能一次性安装，已自动选好。</div>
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

  &__list {
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: 13px;

    li {
      padding: 10px 0;
      border-bottom: 1px solid var(--el-border-color-lighter);
    }

    p {
      margin: 4px 0 0;
      overflow-wrap: anywhere;
    }
  }

  &__head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 8px;
  }
}
</style>
