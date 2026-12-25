<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElCheckboxGroup,
  ElDialog,
  ElDivider,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElRadio,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTimeline,
  ElTimelineItem,
  ElUpload,
} from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { uploadOssFile } from '@/service/api/oss';
import { actAfterSale, createAfterSale, fetchAfterSale, fetchAfterSales, fetchMarketOrder } from '@/service/api/market';
import { fetchRefundPolicy } from '@/service/api/market-refund';
import type { RefundPolicyLine } from '@/service/api/market-refund';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { AFTERSALE_STATUS, afterSaleKindMeta, afterSaleStatusMeta, lineStatusMeta } from '@/components/market/market-dict';
import { formatCents, formatDateTime } from '@/components/market/market-utils';
import { handleMarketError, resolveMarketError } from '@/components/market/use-market-error';

/**
 * 售后（M1 §5.5 / §6.13）：
 *   列表 + 详情抽屉 + 发起（?order=订单号[&line=行号] 直接打开发起框）；
 *   能申请什么由服务端的 refund-policy 决定（契约 69）：没装成功、商品装不了了可以退款，装好以后只能报修；这里只显示，提交时服务端再核对；
 *   规则：服务商 48 小时内先处理（修复 / 同意 / 拒绝）→ 买家确认修好 / 没修好 → 被拒可申请平台介入；
 *   退款（含安装失败自动退款）都要平台在 billing 审核一次 → 状态 REFUND_REVIEW 显示「待平台审核」（总控 2026-12-07）。
 */
defineOptions({ name: 'AppMarketAfterSales' });

const route = useRoute();
const router = useRouter();

const status = ref('');
const page = ref(1);
const loading = ref(false);
const list = ref<Api.Market.AfterSale[]>([]);
const total = ref(0);

async function load() {
  loading.value = true;
  try {
    const p = await fetchAfterSales({ status: status.value || undefined, page: page.value, per_page: 20 });
    list.value = p.items;
    total.value = p.total;
  } catch (e) {
    handleMarketError(e, '售后加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);

function onPage(p: number) {
  page.value = p;
  load();
}

// —— 详情 ——
const detailId = ref<number | null>(null);
const detail = ref<Api.Market.AfterSale | null>(null);
const detailLoading = ref(false);
const acting = ref(false);

async function openDetail(id: number) {
  detailId.value = id;
  detailLoading.value = true;
  try {
    detail.value = await fetchAfterSale(id);
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    detailLoading.value = false;
  }
}

async function act(a: 'confirm-fixed' | 'not-fixed' | 'escalate' | 'cancel') {
  if (!detail.value) return;
  const TEXT = {
    'confirm-fixed': { title: '确认已修好', msg: '确认后售后关闭。', need: false },
    'not-fixed': { title: '还没修好', msg: '说明一下还有什么问题，服务商会在 48 小时内继续处理：', need: true },
    escalate: { title: '申请平台介入', msg: '说明你的诉求，平台会在 3 个工作日内裁决：', need: true },
    cancel: { title: '撤销售后', msg: '撤销后不能再对同一问题发起。', need: false },
  } as const;
  const t = TEXT[a];
  let note: string | undefined;
  if (t.need) {
    const r = await ElMessageBox.prompt(t.msg, t.title, { inputType: 'textarea', inputValidator: (v) => (v && v.trim().length >= 5) || '至少 5 个字' }).catch(() => null);
    if (!r) return;
    note = r.value.trim();
  } else {
    const ok = await ElMessageBox.confirm(t.msg, t.title, { type: 'warning' })
      .then(() => true)
      .catch(() => false);
    if (!ok) return;
  }
  acting.value = true;
  try {
    detail.value = await actAfterSale(detail.value.id, a, note);
    ElMessage.success('已提交');
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  } finally {
    acting.value = false;
  }
}

// —— 发起 ——
const createOpen = ref(false);
const order = ref<Api.Market.Order | null>(null);
const saving = ref(false);
const form = reactive({
  order_no: '',
  kind: null as Api.Market.AfterSaleKind | null,
  line_nos: [] as number[],
  reason: '',
  evidence: [] as { file_id: number; name: string; url?: string }[],
});

const policy = ref<RefundPolicyLine[] | null>(null);
const createLoading = ref(false);
const createFailed = ref('');

/** 装过或装坏了的才谈得上报修；还没动手装的不用报修 */
const NOT_TRIED = ['CREATED', 'PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALLING', 'REFUNDED', 'CLOSED', 'OWNED'];
function kindsOf(l: RefundPolicyLine): Api.Market.AfterSaleKind[] {
  const list = [...(l.kinds ?? (l.kind ? [l.kind] : []))];
  if (l.can_repair && !['REPAIRING', 'REFUNDING'].includes(l.code) && !NOT_TRIED.includes(l.status)) list.push('REPAIR');
  return list;
}

const kindOptions = computed(() => [...new Set((policy.value ?? []).flatMap(kindsOf))]);
const eligibleLines = computed(() => {
  const k = form.kind;
  return k ? (policy.value ?? []).filter((l) => kindsOf(l).includes(k)) : [];
});
const blockedLines = computed(() => (policy.value ?? []).filter((l) => !(l.kinds?.length || l.can_refund)));

/** 换类型后重选商品：退款默认全选；报修默认只选点进来的那一项，只有一项就选它 */
function pickKind(k: Api.Market.AfterSaleKind | null, line?: number) {
  form.kind = k;
  const nos = eligibleLines.value.map((l) => l.line_no);
  if (line && nos.includes(line)) form.line_nos = [line];
  else form.line_nos = k === 'REPAIR' && nos.length > 1 ? [] : nos;
}

async function loadPolicy(no: string, line?: number) {
  createLoading.value = true;
  createFailed.value = '';
  try {
    const [o, p] = await Promise.all([fetchMarketOrder(no), fetchRefundPolicy(no)]);
    if (form.order_no !== no) return; // 中途换了订单
    order.value = o;
    policy.value = p.lines;
    const own = p.lines.find((l) => l.line_no === line);
    pickKind((own && kindsOf(own)[0]) ?? kindOptions.value[0] ?? null, line);
  } catch (e) {
    if (form.order_no !== no) return;
    createFailed.value = resolveMarketError(e)?.message || '没有查到这张订单能不能退款，请稍后再试';
    handleMarketError(e, '订单加载失败');
  } finally {
    if (form.order_no === no) createLoading.value = false;
  }
}

function openCreate(no: string, line?: number) {
  form.order_no = no;
  form.kind = null;
  form.line_nos = [];
  form.reason = '';
  form.evidence = [];
  order.value = null;
  policy.value = null;
  createOpen.value = true;
  loadPolicy(no, line);
}

watch(
  () => route.query.order,
  (no) => {
    if (typeof no === 'string' && no) openCreate(no, Number(route.query.line) || undefined);
  },
  { immediate: true },
);

const isRefundKind = computed(() => form.kind !== null && form.kind !== 'REPAIR');
/** 按实付全额退的几种，直接告诉客户退多少；旧规则里的几种金额由服务端算 */
const fullRefundCents = computed(() =>
  form.kind === 'INSTALL_FAILED' || form.kind === 'UNAVAILABLE'
    ? eligibleLines.value.filter((l) => form.line_nos.includes(l.line_no)).reduce((n, l) => n + l.refundable_cents, 0)
    : 0,
);

async function upload(opt: UploadRequestOptions) {
  const f = await uploadOssFile(opt.file, 'market_aftersale');
  form.evidence.push({ file_id: f.id, name: f.origin_filename ?? opt.file.name, url: f.access_url });
  return f;
}

async function submitCreate() {
  if (form.reason.trim().length < 5) {
    ElMessage.warning('说明一下问题，至少 5 个字');
    return;
  }
  if (!form.kind || !form.line_nos.length) {
    ElMessage.warning('请选择涉及的商品');
    return;
  }
  saving.value = true;
  try {
    const a = await createAfterSale({
      order_no: form.order_no,
      kind: form.kind,
      line_nos: form.line_nos,
      reason: form.reason.trim(),
      evidence: form.evidence,
    });
    ElMessage.success(form.kind === 'REPAIR' ? '报修已提交' : '退款申请已提交');
    createOpen.value = false;
    clearQuery();
    load();
    openDetail(a.id);
  } catch (e) {
    handleMarketError(e, '提交失败');
    // 状态刚变了（装成功了、别人也在提交……）：重新查一次能申请什么
    if ([403, 409].includes(resolveMarketError(e)?.status ?? 0)) loadPolicy(form.order_no, form.line_nos.length === 1 ? form.line_nos[0] : undefined);
  } finally {
    saving.value = false;
  }
}

function clearQuery() {
  const q = { ...route.query };
  delete q.order;
  delete q.line;
  router.replace({ query: q }).catch(() => undefined);
}

function deadlineText(a: Api.Market.AfterSale) {
  if (a.status === 'PARTNER_HANDLING' && a.partner_deadline_at) return `服务商需在 ${formatDateTime(a.partner_deadline_at)} 前处理`;
  if (a.status === 'REPAIRING' && a.buyer_deadline_at) return `请在 ${formatDateTime(a.buyer_deadline_at)} 前确认是否修好，逾期视为已修好`;
  if (a.status === 'REFUND_REVIEW') return '退款已提交，平台审核后退到企业余额';
  if (a.status === 'REFUND_FAILED') return '退款没有成功，平台会人工处理';
  return '';
}

const ACTOR: Record<string, string> = { BUYER: '你', PARTNER: '服务商', PLATFORM: '平台', SYSTEM: '系统' };
const STATUS_OPTIONS = Object.entries(AFTERSALE_STATUS).map(([value, m]) => ({ value, label: m.label }));
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>售后</h2>
        <p>没装成功可以申请退款，平台审核后退到企业余额；装好以后有问题可以报修，服务商 48 小时内处理，被拒可以申请平台介入。</p>
      </div>
      <div class="mk-head__actions">
        <ElButton @click="router.push({ name: 'app-market_orders' as never })">从订单发起</ElButton>
      </div>
    </div>

    <section class="mk-card">
      <div class="mk-toolbar">
        <ElSelect v-model="status" clearable placeholder="全部状态" class="w-160px" @change="onPage(1)">
          <ElOption v-for="o in STATUS_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
        </ElSelect>
      </div>
      <ElSkeleton v-if="loading && !list.length" :rows="5" animated />
      <ElEmpty v-else-if="!list.length" description="没有售后单" />
      <ElTable v-else :data="list" row-key="id" size="small" @row-click="(r: Api.Market.AfterSale) => openDetail(r.id)">
        <ElTableColumn label="售后单" min-width="200">
          <template #default="{ row }">
            <b>{{ afterSaleKindMeta(row.kind).label }}</b>
            <div class="mk-muted">{{ row.as_no }} · 订单 {{ row.order_no }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="120">
          <template #default="{ row }"><MarketStatusTag :meta="afterSaleStatusMeta(row.status)" /></template>
        </ElTableColumn>
        <ElTableColumn label="退款" width="120" align="right">
          <template #default="{ row }">{{ row.refund_cents ? formatCents(row.refund_cents) : row.request_cents ? `申请 ${formatCents(row.request_cents)}` : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
        </ElTableColumn>
      </ElTable>
      <div v-if="total > 20" class="mk-pager">
        <ElPagination layout="total, prev, pager, next" :total="total" :page-size="20" :current-page="page" @current-change="onPage" />
      </div>
    </section>

    <!-- 详情 -->
    <ElDrawer :model-value="detailId !== null" :title="detail ? `${afterSaleKindMeta(detail.kind).label} · ${detail.as_no}` : '售后详情'" size="min(560px, 100vw)" append-to-body @close="detailId = null">
      <ElSkeleton v-if="detailLoading" :rows="6" animated />
      <template v-else-if="detail">
        <div class="mkas__status">
          <MarketStatusTag :meta="afterSaleStatusMeta(detail.status)" size="default" />
          <span v-if="detail.self_run" class="mk-muted">平台自营，由平台直接处理</span>
        </div>
        <ElAlert v-if="deadlineText(detail)" :type="detail.status === 'REFUND_FAILED' ? 'error' : 'info'" :closable="false" show-icon :title="deadlineText(detail)" class="mb-12px" />
        <dl class="mk-kv">
          <dt>订单</dt>
          <dd>
            <a class="mkas__link" @click="router.push({ name: 'app-market_orders' as never, query: { no: detail.order_no } })">{{ detail.order_no }}</a>
          </dd>
          <dt>涉及</dt>
          <dd>{{ detail.line_nos?.length ? `第 ${detail.line_nos.join('、')} 项` : '整单' }}</dd>
          <dt>原因</dt>
          <dd class="whitespace-pre-wrap">{{ detail.reason }}</dd>
          <template v-if="detail.request_cents">
            <dt>申请退款</dt>
            <dd>{{ formatCents(detail.request_cents) }}</dd>
          </template>
          <template v-if="detail.refund_cents">
            <dt>退款</dt>
            <dd>{{ formatCents(detail.refund_cents) }}</dd>
          </template>
          <template v-if="detail.partner_reply">
            <dt>服务商回复</dt>
            <dd>{{ detail.partner_reply.note ?? detail.partner_reply.msg ?? '' }}</dd>
          </template>
          <template v-if="detail.arbitration">
            <dt>平台裁决</dt>
            <dd>{{ detail.arbitration.winner === 'BUYER' ? '支持你的诉求' : '维持服务商处理' }}{{ detail.arbitration.note ? `：${detail.arbitration.note}` : '' }}</dd>
          </template>
        </dl>
        <div v-if="detail.evidence?.length" class="mkas__files">
          <a v-for="(f, i) in detail.evidence" :key="i" :href="f.url" target="_blank" rel="noopener">{{ f.name ?? `附件 ${i + 1}` }}</a>
        </div>

        <div class="mkas__actions">
          <template v-if="detail.status === 'REPAIRING'">
            <ElButton type="primary" :loading="acting" @click="act('confirm-fixed')">已修好</ElButton>
            <ElButton :loading="acting" @click="act('not-fixed')">还没修好</ElButton>
          </template>
          <ElButton v-if="detail.status === 'PARTNER_REJECTED'" type="warning" :loading="acting" @click="act('escalate')">申请平台介入</ElButton>
          <ElButton v-if="['PARTNER_HANDLING', 'REPAIRING', 'PARTNER_REJECTED'].includes(detail.status)" link :loading="acting" @click="act('cancel')">撤销</ElButton>
        </div>

        <template v-if="detail.logs?.length">
          <ElDivider content-position="left">处理记录</ElDivider>
          <ElTimeline>
            <ElTimelineItem v-for="(g, i) in detail.logs" :key="i" :timestamp="formatDateTime(g.created_at)">
              {{ ACTOR[g.actor] ?? g.actor }}：{{ afterSaleStatusMeta(g.to).label }}
              <span v-if="g.note" class="mk-muted">（{{ g.note }}）</span>
            </ElTimelineItem>
          </ElTimeline>
        </template>
      </template>
    </ElDrawer>

    <!-- 发起 -->
    <ElDialog v-model="createOpen" title="申请售后" width="min(600px, 96vw)" append-to-body @closed="clearQuery">
      <ElSkeleton v-if="createLoading" :rows="5" animated />
      <ElEmpty v-else-if="createFailed" :description="createFailed" :image-size="60">
        <ElButton @click="loadPolicy(form.order_no)">重试</ElButton>
      </ElEmpty>
      <ElForm v-else label-width="90px">
        <ElFormItem label="订单">{{ form.order_no }}<span v-if="order" class="mk-muted ml-6px">{{ order.title }}</span></ElFormItem>
        <ElFormItem v-if="blockedLines.length" label="退款说明">
          <ul class="mkas__why">
            <li v-for="l in blockedLines" :key="l.line_no"><b>{{ l.title }}</b>：{{ l.text }}</li>
          </ul>
        </ElFormItem>
        <template v-if="kindOptions.length">
          <ElFormItem label="类型">
            <ElRadioGroup :model-value="form.kind ?? undefined" class="mkas__kinds" @update:model-value="(k) => pickKind(k as Api.Market.AfterSaleKind)">
              <ElRadio v-for="k in kindOptions" :key="k" :value="k">
                <b>{{ afterSaleKindMeta(k).label }}</b>
                <small>{{ afterSaleKindMeta(k).desc }}</small>
              </ElRadio>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="涉及商品">
            <ElCheckboxGroup v-if="eligibleLines.length > 1" v-model="form.line_nos">
              <ElCheckbox v-for="l in eligibleLines" :key="l.line_no" :value="l.line_no">
                {{ l.title }} <MarketStatusTag :meta="lineStatusMeta(l.status)" />
              </ElCheckbox>
            </ElCheckboxGroup>
            <template v-else>{{ eligibleLines[0]?.title }}</template>
            <p v-if="isRefundKind && eligibleLines.length === 1" class="mk-muted w-full">{{ eligibleLines[0].text }}</p>
          </ElFormItem>
          <ElFormItem label="问题说明">
            <ElInput v-model="form.reason" type="textarea" :rows="4" maxlength="2000" show-word-limit :placeholder="isRefundKind ? '说一下遇到的情况，比如安装时提示了什么' : '哪里不能用、和描述哪里不符、怎么复现'" />
          </ElFormItem>
          <ElFormItem label="凭证">
            <ElUpload :http-request="upload" :limit="20" multiple :show-file-list="true" accept="image/*,.pdf,.xlsx,.docx,.mp4">
              <ElButton size="small">上传截图 / 文件</ElButton>
            </ElUpload>
          </ElFormItem>
        </template>
      </ElForm>
      <template v-if="!createLoading && !createFailed && isRefundKind">
        <ElAlert
          type="info"
          :closable="false"
          show-icon
          :title="fullRefundCents ? `全额退款 ${formatCents(fullRefundCents)}，平台审核后退到企业余额` : '退款金额由系统按规则计算，平台审核后退到企业余额'"
          description="办理退款时会先停用授权、再卸载应用，期间不能再安装。应用里有数据的，请先导出。"
        />
      </template>
      <template #footer>
        <ElButton @click="createOpen = false">{{ kindOptions.length ? '取消' : '知道了' }}</ElButton>
        <ElButton v-if="kindOptions.length && !createLoading" type="primary" :loading="saving" @click="submitCreate">提交</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkas {
  &__status {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 12px;
  }

  &__link {
    color: var(--el-color-primary);
    cursor: pointer;
  }

  &__files {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-top: 10px;
    font-size: 13px;

    a {
      color: var(--el-color-primary);
    }
  }

  &__actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 16px;
  }

  &__why {
    margin: 0;
    padding-left: 18px;
    font-size: 13px;
    line-height: 1.7;
    color: var(--el-text-color-regular);
  }

  &__kinds {
    display: flex;
    flex-direction: column;
    align-items: stretch;
    gap: 6px;

    :deep(.el-radio) {
      height: auto;
      margin-right: 0;
      padding: 6px 10px;
      border-radius: 6px;
      border: 1px solid var(--el-border-color-lighter);
      white-space: normal;
    }

    :deep(.el-radio__label) {
      display: flex;
      flex-direction: column;
    }

    small {
      font-size: 12px;
      font-weight: 400;
      color: var(--el-text-color-secondary);
    }
  }
}
</style>
