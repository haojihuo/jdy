<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import {
  fetchPlatformDeliveryBatchesByTask,
  fetchPlatformGroupedSendRecordPageByTask,
} from '../../api/send-record';
import type { PlatformDeliveryBatch } from '../../shared/platform-delivery-batches';
import {
  batchCompanyLabel,
  batchDeliveryLabel,
  batchFailureLabel,
  batchResult,
} from '../../shared/platform-batch-display';
import {
  type PlatformGroupedUser,
  type PlatformSendRecordSummary,
  formatPlatformCompanyRole,
  formatPlatformDeliveryCount,
  resolveAutoDeliveryCompany,
} from '../../shared/platform-grouped-send-record';
import {
  lookupDisplayName,
  resolvePlatformCompanyNameMap,
} from '../../shared/resolve-send-record-display-names';
import type { AutoTriggerRuleModel } from '../../api/auto-message';
import TipCircle from '../../shared/tip-circle.vue';

defineOptions({ name: 'PlatformAutoSendRecordDialog' });

const visible = defineModel<boolean>({ required: true });
const props = defineProps<{ rule: AutoTriggerRuleModel | null }>();

const page = ref(1);
const pageSize = ref(20);
const total = ref(0);
const users = ref<PlatformGroupedUser[]>([]);
const summary = ref<PlatformSendRecordSummary | null>(null);
const batchPage = ref(1);
const batchPageSize = ref(10);
const batchTotal = ref(0);
const batches = ref<PlatformDeliveryBatch[]>([]);
const selectedBatch = ref<PlatformDeliveryBatch | null>(null);
const loading = ref(false);
const error = ref('');
const companyNameById = ref(new Map<string, string>());
let requestToken = 0;

async function loadCompanyNames(ids: string[], token: number) {
  const uniqueIds = [...new Set(ids.filter((id) => /^\d+$/.test(id) && Number(id) > 0))];
  if (!uniqueIds.length) return;
  try {
    const names = await resolvePlatformCompanyNameMap(uniqueIds);
    if (token !== requestToken) return;
    companyNameById.value = new Map([...companyNameById.value, ...names]);
  } catch {
    // 名称是可选补充；查询失败时保留已加载的投递记录和企业 ID。
  }
}

async function loadBatches() {
  if (!props.rule?.remoteId || !visible.value) return;
  requestToken += 1;
  const token = requestToken;
  loading.value = true;
  error.value = '';
  try {
    const result = await fetchPlatformDeliveryBatchesByTask({
      id: props.rule.remoteId,
      page: batchPage.value,
      pageSize: batchPageSize.value,
    });
    if (token !== requestToken) return;
    if (result.error || !result.data) {
      error.value = result.error?.message || '发送批次加载失败';
      batches.value = [];
      batchTotal.value = 0;
      return;
    }
    batches.value = result.data.list;
    batchTotal.value = result.data.total;
    await loadCompanyNames(
      result.data.list.flatMap((batch) => [
        ...batch.company_ids,
        ...batch.failed_companies.map((item) => String(item.company_id ?? '')),
      ]),
      token,
    );
  } catch {
    if (token === requestToken) {
      error.value = '发送批次加载失败，请重试';
      batches.value = [];
      batchTotal.value = 0;
    }
  } finally {
    if (token === requestToken) loading.value = false;
  }
}

async function loadRecords() {
  if (!props.rule?.remoteId || !visible.value || !selectedBatch.value) return;
  requestToken += 1;
  const token = requestToken;
  loading.value = true;
  error.value = '';
  try {
    const result = await fetchPlatformGroupedSendRecordPageByTask({
      id: props.rule.remoteId,
      batchId: selectedBatch.value.batch_id,
      page: page.value,
      pageSize: pageSize.value,
    });
    if (token !== requestToken) return;
    if (result.error || !result.data) {
      error.value = result.error?.message || '发送记录加载失败';
      users.value = [];
      total.value = 0;
      summary.value = null;
      return;
    }
    users.value = result.data.list;
    total.value = result.data.total;
    summary.value = result.data.summary;
    await loadCompanyNames(
      [
        ...(selectedBatch.value?.company_ids || []).map((id) => String(id)),
        ...result.data.list.flatMap((user) => [
          ...(user.companies || []).map((company) => String(company.company_id)),
          ...(user.deliveries || []).map((delivery) => String(delivery.target_company_id ?? '')),
        ]),
      ],
      token,
    );
  } catch {
    if (token === requestToken) {
      error.value = '发送记录加载失败，请重试';
      users.value = [];
      total.value = 0;
      summary.value = null;
    }
  } finally {
    if (token === requestToken) loading.value = false;
  }
}

watch(
  () => [visible.value, props.rule?.remoteId] as const,
  ([open, id], previous) => {
    if (!open) {
      requestToken += 1;
      selectedBatch.value = null;
      users.value = [];
      total.value = 0;
      summary.value = null;
      batches.value = [];
      batchTotal.value = 0;
      loading.value = false;
      error.value = '';
      companyNameById.value = new Map();
      page.value = 1;
      batchPage.value = 1;
      return;
    }
    if (!id || (previous?.[0] && previous[1] === id)) return;
    selectedBatch.value = null;
    users.value = [];
    total.value = 0;
    summary.value = null;
    page.value = 1;
    batchPage.value = 1;
    loadBatches();
  },
  { immediate: true },
);

watch(
  () => [batchPage.value, batchPageSize.value] as const,
  () => {
    if (visible.value && !selectedBatch.value) loadBatches();
  },
);

watch(
  () => [selectedBatch.value?.batch_id, page.value, pageSize.value] as const,
  ([batchId]) => {
    if (visible.value && batchId) loadRecords();
  },
);

watch(
  batchPageSize,
  () => {
    batchPage.value = 1;
  },
  { flush: 'sync' },
);

watch(
  pageSize,
  () => {
    page.value = 1;
  },
  { flush: 'sync' },
);

/** Element Plus 的表格插槽只声明 DefaultRow；实际数据来自已校验的 batches。 */
function tableBatch(row: unknown): PlatformDeliveryBatch {
  return row as PlatformDeliveryBatch;
}

function openBatch(row: unknown) {
  const batch = tableBatch(row);
  page.value = 1;
  selectedBatch.value = batch;
  users.value = [];
  summary.value = null;
  error.value = '';
}

function backToBatches() {
  requestToken += 1;
  selectedBatch.value = null;
  users.value = [];
  total.value = 0;
  summary.value = null;
  error.value = '';
  loading.value = false;
}

function retryCurrentView() {
  if (selectedBatch.value) loadRecords();
  else loadBatches();
}

function companyLabel(company?: {
  company_id?: string | number;
  company_name?: string | null;
}): string {
  if (!company) return '本批目标企业待核实';
  return (
    String(company.company_name || '').trim() ||
    lookupDisplayName(companyNameById.value, company.company_id) ||
    `企业 ID ${company.company_id}`
  );
}

function deliveryStatusLabel(status?: string | null): string {
  if (status === 'sent') return '已发送';
  if (status === 'failed') return '发送失败';
  if (status === 'skipped') return '已跳过';
  return '状态未知';
}

function deliveryReadLabel(
  recordId?: number | string | null,
  used?: number | string | null,
): string {
  if (recordId === null || recordId === undefined) return '—';
  return String(used) === '1' ? '已读' : '未读';
}

function buildAutoDeliveryRow(
  user: PlatformGroupedUser,
  delivery: NonNullable<PlatformGroupedUser['deliveries']>[number],
  deliveryIndex: number,
) {
  const company = resolveAutoDeliveryCompany(
    user,
    delivery,
    selectedBatch.value?.company_ids || [],
  );
  const readTime = String(delivery.usedtime || '').trim();
  return {
    key: `${user.user_id}-${delivery.recordid ?? delivery.batch_id ?? deliveryIndex}-${deliveryIndex}`,
    company: company ? companyLabel(company) : '目标企业待核实',
    role: formatPlatformCompanyRole(company?.role),
    accountId: String(user.user_id),
    person: String(company?.user_name || user.user_name || '').trim() || '账号显示名未提供',
    sentAt: String(delivery.sent_at || '').trim() || '—',
    channel: String(delivery.channel || '').trim() || '—',
    status: deliveryStatusLabel(delivery.status),
    read: deliveryReadLabel(delivery.recordid, delivery.used),
    readTime: readTime || '—',
    error: String(delivery.error || '').trim(),
    recordId:
      delivery.recordid === null || delivery.recordid === undefined
        ? '—'
        : String(delivery.recordid),
  };
}

const rows = computed(() =>
  users.value.flatMap((user) =>
    (user.deliveries || []).map((delivery, deliveryIndex) =>
      buildAutoDeliveryRow(user, delivery, deliveryIndex),
    ),
  ),
);

const countLabel = computed(() =>
  summary.value ? formatPlatformDeliveryCount(summary.value) : '',
);

const selectedBatchTitle = computed(() => {
  const batch = selectedBatch.value;
  if (!batch) return '';
  const time = batch.sent_at || '时间未记录';
  return `${batch.trigger_label || '触发批次'} · ${time}`;
});

const detailEmpty = computed(() => !loading.value && !error.value && rows.value.length === 0);
</script>

<template>
  <StandardDialog
    v-model="visible"
    :title="`${rule?.title || '自动消息'} · 发送记录`"
    width="1280px"
    top="5vh"
  >
    <div class="auto-send-record">
      <div v-if="error" class="auto-send-record__error" role="alert">
        {{ error }}
        <ElButton link type="primary" @click="retryCurrentView">重试</ElButton>
      </div>

      <template v-if="!selectedBatch">
        <p class="auto-send-record__summary">
          <span class="auto-send-record__summary-with-tip">
            共 {{ batchTotal }} 个触发批次
            <TipCircle
              :width="280"
              content="规则保存后任务编号可能变化，批次仍按规则类型合并。投递条数按实际发送记录统计。"
            />
          </span>
        </p>
        <ElTable
          v-loading="loading"
          :data="batches"
          row-key="batch_id"
          border
          max-height="560"
          empty-text="暂无发送批次"
          class="auto-send-record__batch-table"
          @row-click="openBatch"
        >
          <ElTableColumn prop="sent_at" label="发送时间" min-width="170">
            <template #default="{ row }">
              {{ row.sent_at || '—' }}
            </template>
          </ElTableColumn>
          <ElTableColumn label="本次涉及企业" min-width="160" show-overflow-tooltip>
            <template #default="{ row }">
              {{ batchCompanyLabel(tableBatch(row), companyNameById) }}
            </template>
          </ElTableColumn>
          <ElTableColumn label="结果" min-width="110">
            <template #default="{ row }">
              <ElTag :type="batchResult(tableBatch(row)).type" size="small">
                {{ batchResult(tableBatch(row)).label }}
              </ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="投递概况" min-width="235">
            <template #default="{ row }">
              <span>{{ batchDeliveryLabel(tableBatch(row)) }}</span>
              <small v-if="row.success_deliveries" class="auto-send-record__cell-note">
                已读 {{ row.read }} · 未读 {{ row.unread }}
              </small>
              <small v-if="row.skipped" class="auto-send-record__cell-note">
                跳过 {{ row.skipped }}
              </small>
            </template>
          </ElTableColumn>
          <ElTableColumn label="失败原因" min-width="250">
            <template #default="{ row }">
              <span class="auto-send-record__failure">
                {{ batchFailureLabel(tableBatch(row), companyNameById) }}
              </span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="100" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click.stop="openBatch(row)">查看明细</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <div class="auto-send-record__pager">
          <span>共 {{ batchTotal }} 个批次</span>
          <ElPagination
            v-model:current-page="batchPage"
            v-model:page-size="batchPageSize"
            :page-sizes="[10, 20, 50]"
            :total="batchTotal"
            layout="sizes, prev, pager, next"
          />
        </div>
      </template>

      <template v-else>
        <div class="auto-send-record__toolbar">
          <ElButton @click="backToBatches">返回批次列表</ElButton>
          <div class="auto-send-record__toolbar-meta">
            <p class="auto-send-record__summary">
              {{ selectedBatchTitle }}
              <ElTag :type="batchResult(selectedBatch).type" size="small">
                {{ batchResult(selectedBatch).label }}
              </ElTag>
            </p>
            <p class="auto-send-record__note-inline">
              {{ batchCompanyLabel(selectedBatch, companyNameById) }} ·
              {{ summary ? countLabel : batchDeliveryLabel(selectedBatch) }}
              <template v-if="summary">
                · 已读 {{ summary.read }} · 未读 {{ summary.unread }}
              </template>
              <template v-else-if="selectedBatch.skipped">
                · 跳过 {{ selectedBatch.skipped }}
              </template>
              <TipCircle :width="280" :content="`批次编号 ${selectedBatch.batch_id}`" />
            </p>
          </div>
        </div>
        <div v-if="selectedBatch.failed" class="auto-send-record__failure-panel" role="status">
          <strong>本批次有 {{ selectedBatch.failed }} 项失败</strong>
          <span>{{ batchFailureLabel(selectedBatch, companyNameById) }}</span>
          <span v-if="detailEmpty">本批次没有逐人投递记录，请以上方失败原因核对。</span>
        </div>
        <p v-if="summary?.legacy_records" class="auto-send-record__note">
          {{ summary.legacy_records }}
          条历史记录缺少发送时身份快照，姓名或企业只能显示接口已有信息。
        </p>
        <p v-if="detailEmpty && !selectedBatch.failed" class="auto-send-record__empty">
          本批次没有接收人投递记录。
        </p>
        <ElTable
          v-if="loading || rows.length"
          v-loading="loading"
          :data="rows"
          row-key="key"
          border
          max-height="520"
          empty-text="正在加载投递明细"
        >
          <ElTableColumn prop="sentAt" label="发送时间" min-width="170" />
          <ElTableColumn prop="company" label="匹配企业" min-width="200" show-overflow-tooltip />
          <ElTableColumn prop="role" label="企业内角色" min-width="120" show-overflow-tooltip />
          <ElTableColumn prop="person" label="账号显示名" min-width="140" show-overflow-tooltip />
          <ElTableColumn prop="accountId" label="用户 ID" min-width="90" show-overflow-tooltip />
          <ElTableColumn prop="channel" label="渠道" min-width="90" />
          <ElTableColumn prop="status" label="投递状态" min-width="100" />
          <ElTableColumn prop="read" label="阅读状态" min-width="90" />
          <ElTableColumn prop="readTime" label="已读时间" min-width="160" show-overflow-tooltip />
          <ElTableColumn prop="error" label="失败原因" min-width="160" show-overflow-tooltip />
        </ElTable>
        <div v-if="total > 0" class="auto-send-record__pager">
          <span>共 {{ total }} 个接收账号 · 本页 {{ rows.length }} 条实际投递</span>
          <ElPagination
            v-model:current-page="page"
            v-model:page-size="pageSize"
            :page-sizes="[10, 20, 50]"
            :total="total"
            layout="sizes, prev, pager, next"
          />
        </div>
      </template>
    </div>
  </StandardDialog>
</template>

<style scoped lang="scss">
.auto-send-record {
  min-height: 220px;
}

.auto-send-record__summary,
.auto-send-record__note,
.auto-send-record__note-inline,
.auto-send-record__error {
  margin: 0 0 12px;
  color: #475569;
  line-height: 1.6;
}

.auto-send-record__summary-with-tip {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 2px;
}

.auto-send-record__note {
  color: #b45309;
}

.auto-send-record__note-inline {
  margin: 0;
  color: #64748b;
  font-size: 13px;
}

.auto-send-record__cell-note {
  display: block;
  color: #64748b;
  line-height: 1.5;
}

.auto-send-record__failure {
  display: block;
  overflow-wrap: anywhere;
  line-height: 1.5;
}

.auto-send-record__failure-panel {
  display: grid;
  gap: 4px;
  margin: 0 0 12px;
  padding: 12px 14px;
  border: 1px solid #f3d2cf;
  border-radius: 6px;
  background: #fff7f6;
  color: #9f3028;
  line-height: 1.5;
  overflow-wrap: anywhere;
}

.auto-send-record__empty {
  margin: 0;
  padding: 32px 16px;
  border: 1px solid #e5e7eb;
  color: #64748b;
  text-align: center;
}

.auto-send-record__error {
  color: #dc2626;
}

.auto-send-record__toolbar {
  display: flex;
  align-items: flex-start;
  gap: 16px;
  margin-bottom: 12px;
}

.auto-send-record__toolbar-meta {
  min-width: 0;
  flex: 1;
}

.auto-send-record__toolbar-meta .auto-send-record__summary {
  margin-bottom: 4px;
}

.auto-send-record__batch-table {
  cursor: pointer;
}

.auto-send-record__pager {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-top: 14px;
}
</style>
