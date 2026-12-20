<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElDrawer, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { type IndustryTemplate, fetchIndustries, fetchIndustry, websiteAdminErrorMessage } from '@/service/api/website-admin';

/** 行业起稿模板（只读）：S4 的 resources/industry/*.json —— AI 起稿失败时退回的行业默认区块组合与示例文案 */
const items = ref<IndustryTemplate[]>([]);
const loading = ref(false);
const error = ref('');
const drawer = ref(false);
const current = ref<IndustryTemplate | null>(null);

async function load() {
  loading.value = true;
  error.value = '';
  try {
    items.value = await fetchIndustries();
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function open(row: IndustryTemplate) {
  drawer.value = true;
  current.value = null;
  try {
    current.value = await fetchIndustry(row.code);
  } catch (e) {
    error.value = websiteAdminErrorMessage(e, '加载失败');
  }
}

onMounted(() => load());
</script>

<template>
  <div>
    <ElAlert v-if="error" :title="error" type="error" show-icon :closable="false" class="mb-3" />
    <ElCard shadow="never">
      <ElTable v-loading="loading" :data="items" size="small" empty-text="没有行业模板（S4 resources/industry 为空）">
        <ElTableColumn label="行业" min-width="140">
          <template #default="{ row }">
            <div>{{ row.name }}</div>
            <div class="text-12px text-gray-400">{{ row.code }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="说明" prop="description" min-width="200" show-overflow-tooltip />
        <ElTableColumn label="推荐主题" min-width="140">
          <template #default="{ row }">
            <ElTag v-for="t in row.themes" :key="t" size="small" class="mr-1">{{ t }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="页面" width="80">
          <template #default="{ row }">{{ row.pages.length }}</template>
        </ElTableColumn>
        <ElTableColumn label="" width="80" align="right">
          <template #default="{ row }">
            <ElButton size="small" link type="primary" @click="open(row)">查看</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>
    <ElDrawer v-model="drawer" :title="current ? current.name : '行业模板'" size="60%" destroy-on-close>
      <template v-if="current">
        <div class="mb-3 text-12px text-gray-600">{{ current.description }}</div>
        <ElCard v-for="p in current.pages" :key="p.key" shadow="never" class="mb-2">
          <div class="mb-1 font-600">{{ p.title }}（{{ p.key }}）</div>
          <ElTag v-for="(s, i) in p.sections" :key="`${s}-${i}`" size="small" class="mb-1 mr-1">{{ i + 1 }}. {{ s }}</ElTag>
        </ElCard>
        <div class="mb-1 mt-3 font-600">原始 JSON</div>
        <pre class="max-h-120 overflow-auto rounded bg-gray-50 p-2 text-12px">{{ JSON.stringify(current.raw ?? {}, null, 2) }}</pre>
      </template>
    </ElDrawer>
  </div>
</template>
