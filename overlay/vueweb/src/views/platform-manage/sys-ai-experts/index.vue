<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElOption, ElSelect, ElTable, ElTableColumn, ElTag } from 'element-plus';
import ExpertLibrary from '@/views/ai-system/components/expert-library/index.vue';
import { type ExpertUsageRow, contentErrorMessage, fetchExpertUsage } from '@/service/api/ai-content';

/**
 * 平台管理 → 系统设置 → AI 行业专家（平台后台第二波 X4；A4 §2.5）。
 * 上半：内置（平台）专家的使用情况，按知识包版本分；下半：直接复用企业侧的专家库组件——平台企业的 AI 管理员在这里编辑的就是内置专家
 * （company_id 为空，所有企业可用），写操作由 ai-service 记审计（ai.expert.* / ai.expert_knowledge.*）。
 */
defineOptions({ name: 'PlatformSysAiExperts' });

const days = ref(90);
const rows = ref<ExpertUsageRow[]>([]);
const loading = ref(false);
const error = ref('');

async function load() {
  loading.value = true;
  error.value = '';
  try {
    rows.value = (await fetchExpertUsage(days.value)).experts;
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">AI 行业专家</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        内置专家对所有企业可用。改知识包后要在「知识包」里启用新版本才生效；已生成的系统不受影响。
      </div>
    </div>

    <ElCard v-loading="loading" shadow="never" class="mb-3">
      <div class="flex items-center gap-2 mb-2">
        <span class="font-500">使用情况</span>
        <ElSelect v-model="days" class="w-120px" size="small" @change="load">
          <ElOption :value="30" label="近 30 天" />
          <ElOption :value="90" label="近 90 天" />
          <ElOption :value="365" label="近一年" />
        </ElSelect>
        <ElButton size="small" @click="load">刷新</ElButton>
      </div>
      <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-2" />
      <ElTable :data="rows" size="small" empty-text="还没有内置专家">
        <ElTableColumn label="专家" min-width="160">
          <template #default="{ row }">
            {{ row.name }} <span class="text-12px text-[var(--el-text-color-secondary)]">{{ row.code }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="row.status === 'active' ? 'success' : 'info'">{{ row.status === 'active' ? '启用' : '停用' }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="当前知识包" width="100">
          <template #default="{ row }">{{ row.current_pack_version ? `v${row.current_pack_version}` : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="会话数" width="90" prop="sessions" />
        <ElTableColumn label="企业数" width="90" prop="companies" />
        <ElTableColumn label="按版本" min-width="220">
          <template #default="{ row }">
            <span v-for="v in row.by_version" :key="String(v.version)" class="mr-2 text-12px">
              {{ v.version ? `v${v.version}` : '未记版本' }}：{{ v.sessions }} 次 / {{ v.companies }} 家
            </span>
            <span v-if="!row.by_version.length" class="text-12px">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="最近使用" width="150">
          <template #default="{ row }">{{ (row.last_used_at || '—').slice(0, 16).replace('T', ' ') }}</template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ExpertLibrary />
  </div>
</template>
