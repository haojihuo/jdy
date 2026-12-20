<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElAlert, ElMessage, ElTable, ElTableColumn, ElTag } from 'element-plus';
import type { CostSource, CostSyncInfo } from '@/service/api/cost-accounting';
import { costApi } from '@/service/api/cost-accounting';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { num, yuan } from './format';

defineOptions({ name: 'CostSourcesTab' });

const props = defineProps<{ month: string }>();
const loading = ref(false);
const items = ref<CostSource[]>([]);
const sync = ref<CostSyncInfo | null>(null);

const STATUS: Record<string, { text: string; type: 'success' | 'warning' | 'danger' }> = {
  ok: { text: '已接上', type: 'success' },
  partial: { text: '部分接上', type: 'warning' },
  none: { text: '没有计量', type: 'danger' },
};

async function load() {
  loading.value = true;
  try {
    const r = await costApi.sources({ month: props.month });
    items.value = r.items;
    sync.value = r.last_sync;
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '加载成本来源失败'));
  } finally {
    loading.value = false;
  }
}

watch(() => props.month, load);
onMounted(load);
</script>

<template>
  <div v-loading="loading">
    <p class="tip">平台每一种要花钱的东西，成本从哪里来、怎么算、还缺什么。「没有计量」的只能按固定成本估。</p>
    <ElAlert
      v-if="sync && !sync.ai_ok"
      type="error"
      :closable="false"
      show-icon
      class="mb-12px"
      :title="`AI 模型账本读不到：${sync.ai_error ?? '未知原因'}`"
    />
    <p v-if="sync" class="tip">
      最近同步 {{ sync.at }}：模型调用 {{ sync.ai }} 笔、计量 {{ sync.usage }} 笔、存储 {{ sync.storage }} 笔、扣点 {{ sync.points }} 笔。
    </p>
    <ElTable :data="items" size="small" border>
      <ElTableColumn prop="name" label="成本" width="150" fixed />
      <ElTableColumn label="状态" width="100">
        <template #default="{ row }">
          <ElTag :type="STATUS[row.status]?.type ?? 'info'" size="small">{{ STATUS[row.status]?.text ?? row.status }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn prop="where" label="数据从哪来" min-width="220" />
      <ElTableColumn prop="how" label="怎么算" min-width="220" />
      <ElTableColumn prop="gap" label="还缺什么" min-width="220" />
      <ElTableColumn label="本月" width="130" align="right">
        <template #default="{ row }">
          {{ num(row.entries) }} 笔
          <div class="muted">{{ yuan(row.cost_yuan, 4) }}</div>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped src="./shared.css"></style>
