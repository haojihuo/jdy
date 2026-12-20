<script setup lang="ts">
import { onMounted, ref, watch } from 'vue';
import { ElButton, ElMessage, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { type HsAuditRow, fetchHsAudit, hsErrorMessage } from '@/service/api/hardsys';

/** 控制面审计：设置变更、成员入场、沙箱经 SDK 调平台的每一次（含被拒绝的）。最近 200 条。 */
const props = defineProps<{ systemId: number }>();

const rows = ref<HsAuditRow[]>([]);
const loading = ref(false);
const action = ref('');

const ACTIONS = [
  { value: '', label: '全部' },
  { value: 'admin.system', label: '设置变更' },
  { value: 'admin.deploy', label: '部署' },
  { value: 'admin.undeploy', label: '下线' },
  { value: 'gw.', label: '入场 / 网关' },
  { value: 'sdk.', label: '沙箱调平台' },
];

async function load() {
  loading.value = true;
  try {
    rows.value = (await fetchHsAudit(props.systemId, action.value || undefined)).items;
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载失败'));
  } finally {
    loading.value = false;
  }
}

onMounted(load);
watch([() => props.systemId, action], load);

function fmt(ts: string) {
  return String(ts).slice(0, 19).replace('T', ' ');
}

function detailText(d: Record<string, unknown> | null) {
  if (!d) return '';
  try {
    const s = JSON.stringify(d);
    return s.length > 120 ? `${s.slice(0, 120)}…` : s;
  } catch {
    return '';
  }
}
</script>

<template>
  <div>
    <div class="mb-8px flex items-center gap-8px">
      <ElSelect v-model="action" size="small" style="width: 160px">
        <ElOption v-for="a in ACTIONS" :key="a.value" :label="a.label" :value="a.value" />
      </ElSelect>
      <ElButton size="small" :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
    </div>
    <ElTable v-loading="loading" :data="rows" size="small" max-height="560" style="width: 100%">
      <ElTableColumn label="时间" width="150">
        <template #default="{ row }">{{ fmt(row.created_at) }}</template>
      </ElTableColumn>
      <ElTableColumn label="来源" width="70">
        <template #default="{ row }">
          <ElTag size="small" effect="plain">{{ row.actor }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="动作" prop="action" min-width="160" show-overflow-tooltip />
      <ElTableColumn label="结果" width="80">
        <template #default="{ row }">
          <ElTag :type="row.result === 'ok' ? 'success' : 'danger'" size="small">{{ row.result }}</ElTag>
        </template>
      </ElTableColumn>
      <ElTableColumn label="用户" prop="user_id" width="70" />
      <ElTableColumn label="资源" prop="resource" min-width="120" show-overflow-tooltip />
      <ElTableColumn label="明细" min-width="200" show-overflow-tooltip>
        <template #default="{ row }">
          <span class="font-mono text-12px text-#606266">{{ detailText(row.detail) }}</span>
        </template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>
