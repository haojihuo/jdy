<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElCard, ElMessage, ElTabPane, ElTabs } from 'element-plus';
import { type GuideStats, fetchGuideEntries } from '@/service/api/ai-guide';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import BuildsPanel from './modules/builds-panel.vue';
import EntriesPanel from './modules/entries-panel.vue';
import EntryDrawer from './modules/entry-drawer.vue';
import EvalPanel from './modules/eval-panel.vue';
import GapsPanel from './modules/gaps-panel.vue';

/**
 * 平台管理 → 教程资料库（product/guide）：教程问答唯一的依据。
 * 地址带 ?key=资料编号 时直接打开那一条（教程问答的来源会链过来）。
 */
defineOptions({ name: 'PlatformSysGuide' });

const route = useRoute();
const tab = ref('entries');
const stats = ref<GuideStats | null>(null);
/** 资料、问题有改动时 +1，各页签重新取数 */
const reload = ref(0);
const drawer = ref<InstanceType<typeof EntryDrawer> | null>(null);
const entries = ref<InstanceType<typeof EntriesPanel> | null>(null);

const modules = computed(() => stats.value?.modules ?? []);
const gapLabel = computed(() =>
  stats.value?.gaps ? `没答好的问题（${stats.value.gaps}）` : '没答好的问题',
);

const changed = () => {
  reload.value += 1;
};

async function openKey(key: string) {
  try {
    const find = async (status?: string) => {
      // 关键词最多 60 字，编号更长时先按前半截查再精确比对
      const query = { keyword: key.slice(0, 60), page_size: 100, status };
      return (await fetchGuideEntries(query)).items.find((e) => e.key === key);
    };
    const hit = (await find()) ?? (await find('removed'));
    if (hit) drawer.value?.show(hit.id);
    else ElMessage.warning('没有找到这条资料，可能已经被删除');
  } catch (e) {
    ElMessage.error(jdy2ErrorMessage(e, '资料没有打开'));
  }
}

async function showConflicts() {
  tab.value = 'entries';
  await nextTick();
  entries.value?.reset('conflict');
}

watch(
  () => route.query.key,
  (key) => {
    if (typeof key === 'string' && key && route.path.endsWith('/sys-guide')) {
      tab.value = 'entries';
      nextTick(() => openKey(key));
    }
  },
  { immediate: true },
);
</script>

<template>
  <div class="h-full overflow-auto">
    <ElCard shadow="never">
      <ElTabs v-model="tab">
        <ElTabPane name="entries" label="资料">
          <EntriesPanel
            ref="entries"
            :reload="reload"
            @stats="stats = $event"
            @open="(id, options) => drawer?.show(id, options)"
            @create="drawer?.create()"
            @gaps="tab = 'gaps'"
          />
        </ElTabPane>
        <ElTabPane name="gaps" :label="gapLabel" lazy>
          <GapsPanel
            :reload="reload"
            @fill="drawer?.create($event)"
            @changed="changed"
            @open-key="openKey"
          />
        </ElTabPane>
        <ElTabPane name="builds" label="重建与版本" lazy>
          <BuildsPanel @changed="changed" @conflicts="showConflicts" />
        </ElTabPane>
        <ElTabPane name="eval" label="质量评测" lazy>
          <EvalPanel />
        </ElTabPane>
      </ElTabs>
    </ElCard>
    <EntryDrawer ref="drawer" :modules="modules" @changed="changed" />
  </div>
</template>

<style scoped lang="scss">
/* 全局把表格单元格的左右留白清成了 0，相邻两列的字会贴在一起 */
:deep(.el-table .cell) {
  padding-right: 14px;
}
</style>
