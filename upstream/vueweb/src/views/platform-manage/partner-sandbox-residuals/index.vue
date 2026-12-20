<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDescriptions,
  ElDescriptionsItem,
  ElDrawer,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import {
  fetchResidual,
  fetchResiduals,
  harvestResiduals,
  partnerErrorText,
  requestResidualAction,
} from '@/service/api/partner-sandbox';

/**
 * 平台端 · 沙箱残留清理（委托第二批 W1，G §5 ①⑥）。
 *
 * 沙箱发布失败后自动回滚没撤干净的、企业回滚不完整的、平台放弃后又写进生产的发布，逐条列在这里。
 *  - 「重试」：带补偿记录的条目，由安装器只经各服务写接口逐条重做（整次回滚的条目 = 对那次发布发起回滚）；
 *  - 「标记已处理」：人工核对 / 处理过生产后关闭。
 * 两个动作都是双人：这里发起，另一位平台管理员在「审核待办」里通过后才执行。一次只能选同一张委托单的条目。
 */
defineOptions({ name: 'PlatformManagePartnerSandboxResiduals' });

type Row = Api.PartnerSandbox.Residual;

const STATUS: Record<Api.PartnerSandbox.ResidualStatus, { label: string; type: 'danger' | 'warning' | 'success' | 'info' }> = {
  OPEN: { label: '待处理', type: 'danger' },
  EXECUTING: { label: '重试中', type: 'warning' },
  RESOLVED: { label: '已解决', type: 'success' },
  DISMISSED: { label: '已人工关闭', type: 'info' },
};

const SOURCE: Record<string, string> = {
  publish_compensate: '发布失败自动回滚',
  rollback: '企业回滚',
  abandoned: '平台放弃的发布',
  legacy: '第一批老记录',
};

const route = useRoute();
const query = reactive<Api.PartnerSandbox.ResidualQuery>({
  status: 'OPEN',
  delegation_id: Number(route.query.delegation_id) || undefined,
  page: 1,
  page_size: 20,
});
const rows = ref<Row[]>([]);
const total = ref(0);
const loading = ref(false);
const selected = ref<Row[]>([]);

async function load() {
  loading.value = true;
  try {
    const r = await fetchResiduals(query);
    rows.value = r?.items ?? [];
    total.value = r?.total ?? 0;
  } catch (e) {
    ElMessage.error(partnerErrorText(e, '残留列表加载失败'));
  } finally {
    loading.value = false;
  }
}

function search() {
  query.page = 1;
  load();
}

const selectable = (row: Row) => row.status === 'OPEN' && !row.review_pending;

const selection = computed(() => {
  const list = selected.value;
  const dlgs = new Set(list.map((r) => r.delegation_id));
  return {
    count: list.length,
    sameDelegation: dlgs.size === 1,
    delegationId: list[0]?.delegation_id ?? 0,
    allRetryable: list.length > 0 && list.every((r) => r.retryable),
  };
});

async function requestAction(action: 'RETRY' | 'DISMISS') {
  const s = selection.value;
  if (!s.count) return;
  if (!s.sameDelegation) {
    ElMessage.warning('一次只能处理同一张委托单的条目');
    return;
  }
  if (action === 'RETRY' && !s.allRetryable) {
    ElMessage.warning('所选里有只能人工处理的条目（没有补偿记录），不能自动重试');
    return;
  }
  let reason = '';
  try {
    const r = await ElMessageBox.prompt(
      action === 'RETRY'
        ? `对委托 #${s.delegationId} 的 ${s.count} 条发起重试（安装器经各服务写接口逐条重做）。需要另一位平台管理员审核通过后执行。`
        : `把委托 #${s.delegationId} 的 ${s.count} 条标记为已人工处理并关闭。需要另一位平台管理员审核通过后生效。`,
      action === 'RETRY' ? '发起重试' : '标记已处理',
      { inputPlaceholder: '原因（必填）', inputValidator: (v) => Boolean(v && v.trim()) || '请填写原因', confirmButtonText: '提交审核' },
    );
    reason = String(r.value || '').trim();
  } catch {
    return;
  }
  try {
    const r = await requestResidualAction({ delegation_id: s.delegationId, ids: selected.value.map((x) => x.id), action, reason });
    ElMessage.success(`已提交审核单 #${r?.review?.id ?? ''}，等待另一位平台管理员审核`);
    load();
  } catch (e) {
    ElMessage.error(partnerErrorText(e));
  }
}

async function harvest() {
  try {
    const r = await harvestResiduals();
    ElMessage.success(`补收 ${r?.created ?? 0} 条`);
    load();
  } catch (e) {
    ElMessage.error(partnerErrorText(e));
  }
}

const detail = ref<Row | null>(null);
const drawer = ref(false);
async function openDetail(row: Row) {
  drawer.value = true;
  detail.value = row;
  try {
    detail.value = await fetchResidual(row.id);
  } catch (e) {
    ElMessage.error(partnerErrorText(e, '详情加载失败'));
  }
}

function time(v: string | null) {
  return v ? v.replace('T', ' ').slice(0, 19) : '—';
}

onMounted(load);
</script>

<template>
  <div class="residuals">
    <ElCard shadow="never">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="沙箱发布 / 回滚没撤干净的内容。重试与标记已处理都需要另一位平台管理员在「审核待办」里通过后才执行。"
      />
      <div class="residuals__bar">
        <ElSelect v-model="query.status" placeholder="状态" clearable class="residuals__status" @change="search">
          <ElOption v-for="(m, k) in STATUS" :key="k" :label="m.label" :value="k" />
        </ElSelect>
        <ElInputNumber v-model="query.delegation_id" :min="1" :controls="false" placeholder="委托单号（id）" @change="search" />
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
        <span class="residuals__spacer" />
        <ElButton :disabled="!selection.count" type="primary" @click="requestAction('RETRY')">发起重试</ElButton>
        <ElButton :disabled="!selection.count" @click="requestAction('DISMISS')">标记已处理</ElButton>
        <ElButton text @click="harvest">补收老记录</ElButton>
      </div>
      <ElTable v-loading="loading" :data="rows" row-key="id" @selection-change="(v: Row[]) => (selected = v)">
        <ElTableColumn type="selection" :selectable="selectable" width="44" />
        <ElTableColumn prop="id" label="#" width="70" />
        <ElTableColumn label="委托 / 发布" width="130">
          <template #default="{ row }">#{{ row.delegation_id }} / {{ row.publish_id ?? '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="140">
          <template #default="{ row }">{{ SOURCE[row.source] ?? row.source }}</template>
        </ElTableColumn>
        <ElTableColumn label="内容" min-width="280">
          <template #default="{ row }">
            <div class="residuals__label">{{ row.label }}</div>
            <div class="residuals__msg">{{ row.message }}</div>
            <div v-if="row.last_error" class="residuals__err">上次重试：{{ row.last_error }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="处理方式" width="110">
          <template #default="{ row }">
            <ElTag v-if="row.retryable" size="small">可重试</ElTag>
            <ElTag v-else size="small" type="info">人工处理</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="130">
          <template #default="{ row }">
            <ElTag size="small" :type="STATUS[row.status as Api.PartnerSandbox.ResidualStatus]?.type ?? 'info'">
              {{ STATUS[row.status as Api.PartnerSandbox.ResidualStatus]?.label ?? row.status }}
            </ElTag>
            <ElTag v-if="row.review_pending" size="small" type="warning" class="residuals__pending">待审 #{{ row.review_id }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="时间" width="170">
          <template #default="{ row }">{{ time(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="" width="70">
          <template #default="{ row }"><ElButton link type="primary" @click="openDetail(row)">详情</ElButton></template>
        </ElTableColumn>
      </ElTable>
      <ElPagination
        v-model:current-page="query.page"
        v-model:page-size="query.page_size"
        class="residuals__pager"
        layout="total, prev, pager, next, sizes"
        :total="total"
        @current-change="load"
        @size-change="search"
      />
    </ElCard>

    <ElDrawer v-model="drawer" title="残留详情" size="520px">
      <template v-if="detail">
        <ElDescriptions :column="1" border size="small">
          <ElDescriptionsItem label="条目">#{{ detail.id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="委托 / 发布">#{{ detail.delegation_id }} / {{ detail.publish_id ?? '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="客户企业">{{ detail.origin_company_id }}</ElDescriptionsItem>
          <ElDescriptionsItem label="来源">{{ SOURCE[detail.source] ?? detail.source }}</ElDescriptionsItem>
          <ElDescriptionsItem label="内容">{{ detail.label }}</ElDescriptionsItem>
          <ElDescriptionsItem label="说明">{{ detail.message }}</ElDescriptionsItem>
          <ElDescriptionsItem label="重试次数">{{ detail.attempts }}</ElDescriptionsItem>
          <ElDescriptionsItem label="上次错误">{{ detail.last_error || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="处理结果">{{ detail.resolution || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="安装器任务">{{ detail.task_id ?? '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="解决时间">{{ time(detail.resolved_at) }}</ElDescriptionsItem>
        </ElDescriptions>
        <div v-if="detail.entry" class="residuals__entry">
          <div class="residuals__label">补偿记录（重试时原样交给安装器）</div>
          <ElInput type="textarea" :rows="10" readonly :model-value="JSON.stringify(detail.entry, null, 2)" />
        </div>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
.residuals {
  &__bar {
    display: flex;
    gap: 8px;
    align-items: center;
    margin: 12px 0;
  }

  &__status {
    width: 140px;
  }

  &__spacer {
    flex: 1;
  }

  &__label {
    font-weight: 500;
  }

  &__msg {
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__err {
    font-size: 12px;
    color: var(--el-color-danger);
  }

  &__pending {
    margin-left: 4px;
  }

  &__pager {
    margin-top: 12px;
    justify-content: flex-end;
  }

  &__entry {
    margin-top: 12px;
  }
}
</style>
