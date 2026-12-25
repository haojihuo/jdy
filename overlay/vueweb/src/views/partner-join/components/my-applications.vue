<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElButton, ElMessage, ElPagination, ElTabPane, ElTable, ElTableColumn, ElTabs, ElTag } from 'element-plus';
import {
  ACTOR_LABEL,
  PURPOSES,
  fetchApplications,
  formatTime,
  showPartnerError,
} from '@/service/api/partner-flow';
import { usePartnerEntry } from '@/components/partner/use-partner-entry';
import { canHandleApplication } from '@/components/partner/partner-pending';
import FlowStatusTag from './flow-status-tag.vue';

/** 我的申请（P2 §8.1）：全部 / 待我办理 / 平台处理中 / 已结束 */
defineOptions({ name: 'PartnerMyApplications' });

const emit = defineEmits<{ open: [no: string] }>();

const tab = ref<'all' | 'todo' | 'platform' | 'ended'>('all');
const rows = ref<Api.PartnerFlow.ApplicationRow[]>([]);
const total = ref(0);
const page = ref(1);
const loading = ref(false);

async function load() {
  loading.value = true;
  try {
    const r = await fetchApplications({ tab: tab.value === 'all' ? undefined : tab.value, page: page.value, page_size: 20 });
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    showPartnerError(e, '读取申请列表失败');
  } finally {
    loading.value = false;
  }
}

const entry = usePartnerEntry();
/** 轮到企业办理：新申请是 draft，第一步提交后才 running，两种都要办 */
function myTurn(r: Api.PartnerFlow.ApplicationRow) {
  return r.current_actor === 'E' && ['draft', 'running'].includes(r.status);
}
/** 只能看的人（财务等）不写「去办理」；本人的自然人申请由本人办 */
function canHandle() {
  const me = entry.me.value;
  return canHandleApplication(me) || Boolean(me?.person_memberships?.length);
}

watch(tab, () => {
  page.value = 1;
  load();
});
onMounted(() => {
  load();
  entry.load();
});

defineExpose({ reload: load });
</script>

<template>
  <div>
    <ElTabs v-model="tab">
      <ElTabPane label="全部" name="all" />
      <ElTabPane label="待我办理" name="todo" />
      <ElTabPane label="平台处理中" name="platform" />
      <ElTabPane label="已结束" name="ended" />
    </ElTabs>
    <ElTable v-loading="loading" :data="rows" border stripe @row-click="(r: Api.PartnerFlow.ApplicationRow) => emit('open', r.instance_no)">
      <ElTableColumn prop="instance_no" label="申请号" width="190" />
      <ElTableColumn label="用途" width="90">
        <template #default="{ row }">{{ PURPOSES[row.purpose as Api.PartnerFlow.Purpose]?.label ?? row.purpose }}</template>
      </ElTableColumn>
      <ElTableColumn label="角色 / 档位" min-width="180">
        <template #default="{ row }">
          {{ row.role_name }}
          <span v-if="row.tier_name" class="pma-muted">
            · <template v-if="row.from_tier_name">{{ row.from_tier_name }} → </template>{{ row.tier_name }}
          </span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="当前步骤" min-width="160">
        <template #default="{ row }">
          <span>{{ row.current_node_name || '-' }}</span>
          <ElTag v-if="myTurn(row)" size="small" type="warning" class="ml-6px">待我办理</ElTag>
          <span v-else-if="row.current_actor" class="pma-muted ml-6px">{{ ACTOR_LABEL[row.current_actor as Api.PartnerFlow.Actor] }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }"><FlowStatusTag :status="row.status" /></template>
      </ElTableColumn>
      <ElTableColumn label="发起时间" width="150">
        <template #default="{ row }">{{ formatTime(row.started_at || row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="操作" width="90" fixed="right">
        <template #default="{ row }">
          <ElButton link type="primary" @click.stop="emit('open', row.instance_no)">
            {{ myTurn(row) && canHandle() ? '去办理' : '查看' }}
          </ElButton>
        </template>
      </ElTableColumn>
    </ElTable>
    <div v-if="total > 20" class="pma-pager">
      <ElPagination v-model:current-page="page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
    </div>
  </div>
</template>

<style scoped>
.pma-muted {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pma-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
