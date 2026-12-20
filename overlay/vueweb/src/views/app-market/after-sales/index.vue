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
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { AFTERSALE_KIND, AFTERSALE_STATUS, afterSaleKindMeta, afterSaleStatusMeta, aftersaleText, lineStatusMeta } from '@/components/market/market-dict';
import { formatCents, formatDateTime } from '@/components/market/market-utils';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 售后（M1 §5.5 / §6.13）：
 *   列表 + 详情抽屉 + 发起（?order=订单号[&line=行号] 直接打开发起框）；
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

/** 通知里的链接带 ?no=售后单号：直接打开那一张。页面会被缓存，只认打开的是本页时的参数 */
watch(
  () => (route.path === '/app-market/after-sales' ? String(route.query.no ?? '') : ''),
  async (no) => {
    if (!no) return;
    try {
      const hit = (await fetchAfterSales({ as_no: no, per_page: 1 })).items.find((i) => i.as_no === no);
      if (hit) openDetail(hit.id);
      else ElMessage.warning(`没有找到售后单 ${no}`);
    } catch (e) {
      handleMarketError(e, '加载失败');
    }
  },
  { immediate: true },
);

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
  kind: 'QUALITY' as Api.Market.AfterSaleKind,
  line_nos: [] as number[],
  reason: '',
  evidence: [] as { file_id: number; name: string; url?: string }[],
});

async function openCreate(no: string, line?: number) {
  form.order_no = no;
  form.kind = 'QUALITY';
  form.line_nos = line ? [line] : [];
  form.reason = '';
  form.evidence = [];
  order.value = null;
  createOpen.value = true;
  try {
    order.value = await fetchMarketOrder(no);
    const failed = order.value.lines?.find((l) => l.status === 'INSTALL_FAILED' && (!line || l.line_no === line));
    // 官网素材（SITE_ITEM）付款即授权生效（DELIVERED），7 天内也按「未安装退款」处理（F3）
    const unused = order.value.lines?.every((l) => ['TO_INSTALL', 'ENTITLED', 'PENDING'].includes(l.status) || (l.fulfill_type === 'SITE_ITEM' && l.status === 'DELIVERED'));
    if (failed) form.kind = 'INSTALL_FAILED';
    else if (unused) form.kind = 'UNUSED_REFUND';
  } catch (e) {
    handleMarketError(e, '订单加载失败');
  }
}

watch(
  () => route.query.order,
  (no) => {
    if (typeof no === 'string' && no) openCreate(no, Number(route.query.line) || undefined);
  },
  { immediate: true },
);

const selectableLines = computed(() => (order.value?.lines ?? []).filter((l) => !l.aftersale_open && !['REFUNDED', 'CLOSED'].includes(l.status)));
/** 「不选 = 整单」：后端只认 line_nos（INSTALL_FAILED 才认 whole_order），这里把整单展开成可售后的行；免费 / 已退完的行不带（F3，E07 P1-5） */
const wholeOrderLines = computed(() =>
  selectableLines.value
    .filter((l) => l.pay_cents === undefined || l.pay_cents === null || Number(l.pay_cents) - Number(l.refunded_cents ?? 0) > 0)
    .map((l) => l.line_no),
);
/**
 * 只列这张单能申请的类型（RT3：买断的副本商品不该出现订阅退订、托管无理由退、组合部分退）。
 * 只看商品本身的属性；时限、是否已安装等仍由服务端判，判不过会说原因。字段没返回时不过滤。
 */
const applicableKinds = computed(() => {
  const picked = selectableLines.value.filter((l) => form.line_nos.includes(l.line_no));
  const lines = picked.length ? picked : selectableLines.value;
  const kinds = Object.keys(AFTERSALE_KIND) as Api.Market.AfterSaleKind[];
  if (!order.value || !lines.length) return kinds;
  return kinds.filter((k) => {
    if (k === 'BUNDLE_PARTIAL') return lines.some((l) => Boolean(l.bundle_group));
    if (k === 'SUB_CANCEL') return lines.some((l) => l.period_months === undefined || (l.period_months >= 12 && Boolean(l.license_id)));
    if (k === 'MANAGED_NO_REASON') return lines.some((l) => l.install_mode === undefined || l.install_mode === 'MANAGED');
    return true;
  });
});
watch(applicableKinds, (kinds) => {
  if (!kinds.includes(form.kind)) form.kind = kinds.includes('QUALITY') ? 'QUALITY' : kinds[0];
});
const isRefundKind = computed(() => ['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'MANAGED_NO_REASON', 'SUB_CANCEL', 'INSTALL_FAILED'].includes(form.kind));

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
  if (!form.line_nos.length && !wholeOrderLines.value.length && form.kind !== 'INSTALL_FAILED') {
    ElMessage.warning('这个订单没有可以申请售后的商品（免费 / 已退款的商品不能退款）');
    return;
  }
  saving.value = true;
  try {
    const a = await createAfterSale({
      order_no: form.order_no,
      kind: form.kind,
      line_nos: form.line_nos.length ? form.line_nos : wholeOrderLines.value,
      whole_order: form.line_nos.length === 0,
      reason: form.reason.trim(),
      evidence: form.evidence,
    });
    ElMessage.success('售后已提交');
    createOpen.value = false;
    clearQuery();
    load();
    openDetail(a.id);
  } catch (e) {
    handleMarketError(e, '提交失败');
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
  if (a.status === 'REFUND_REVIEW') return '退款已同意，等平台在费用中心审核后原路退回';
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
        <p>服务商 48 小时内先处理；被拒或超时可以申请平台介入。退款都要平台审核一次。</p>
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
    <ElDrawer :model-value="detailId !== null" :title="detail ? `${afterSaleKindMeta(detail.kind).label} · ${detail.as_no}` : '售后详情'" size="560px" append-to-body @close="detailId = null">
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
          <template v-if="detail.partner_reply?.note || detail.partner_reply?.msg">
            <dt>服务商回复</dt>
            <dd>{{ detail.partner_reply.note ?? detail.partner_reply.msg ?? '' }}</dd>
          </template>
          <template v-if="detail.arbitration?.winner">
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
              <span v-if="g.note" class="mk-muted">（{{ aftersaleText(g.note) }}）</span>
            </ElTimelineItem>
          </ElTimeline>
        </template>
      </template>
    </ElDrawer>

    <!-- 发起 -->
    <ElDialog v-model="createOpen" title="申请售后" width="600px" append-to-body @closed="clearQuery">
      <ElForm label-width="90px">
        <ElFormItem label="订单">{{ form.order_no }}<span v-if="order" class="mk-muted ml-6px">{{ order.title }}</span></ElFormItem>
        <ElFormItem label="类型">
          <ElRadioGroup v-model="form.kind" class="mkas__kinds">
            <ElRadio v-for="k in applicableKinds" :key="k" :value="k">
              <b>{{ AFTERSALE_KIND[k].label }}</b>
              <small>{{ AFTERSALE_KIND[k].desc }}</small>
            </ElRadio>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="selectableLines.length > 1" label="涉及商品">
          <ElCheckboxGroup v-model="form.line_nos">
            <ElCheckbox v-for="l in selectableLines" :key="l.line_no" :value="l.line_no">
              {{ l.title }} <MarketStatusTag :meta="lineStatusMeta(l.status)" />
            </ElCheckbox>
          </ElCheckboxGroup>
          <p class="mk-muted w-full">不选 = 整单</p>
        </ElFormItem>
        <ElFormItem label="问题说明">
          <ElInput v-model="form.reason" type="textarea" :rows="4" maxlength="2000" show-word-limit placeholder="哪里不能用、和描述哪里不符、怎么复现" />
        </ElFormItem>
        <ElFormItem label="凭证">
          <ElUpload :http-request="upload" :limit="20" multiple :show-file-list="true" accept="image/*,.pdf,.xlsx,.docx,.mp4">
            <ElButton size="small">上传截图 / 文件</ElButton>
          </ElUpload>
        </ElFormItem>
      </ElForm>
      <ElAlert
        v-if="isRefundKind"
        type="info"
        :closable="false"
        show-icon
        title="退款金额由服务端按规则计算（组合按分摊价、订阅按已用月份扣除）；同意后需平台审核一次，状态显示「待平台审核」，审核通过原路退回。"
      />
      <template #footer>
        <ElButton @click="createOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submitCreate">提交</ElButton>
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
