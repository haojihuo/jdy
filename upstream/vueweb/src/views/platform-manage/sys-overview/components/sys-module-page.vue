<script setup lang="ts">
import { computed, onMounted } from 'vue';
import { ElAlert, ElButton, ElCard, ElEmpty, ElIcon } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import OpsModuleDetail from './ops-module-detail.vue';
import OpsStatusDot from './ops-status-dot.vue';
import { getSysPage, modulesForPage, snapshotStateText, sortModules, switchText } from './ops-config-view';
import { useOpsConfig } from './use-ops-config';

/**
 * 平台后台 W4（A4 C5）：只读通道页的共用骨架。按快照里 module.page === pageKey 取模块，一个模块一张卡。
 * 只读 + 探测；本期没有任何修改入口，也没有显示 / 输入密钥的地方（A4 §2.6）。
 */
defineOptions({ name: 'SysModulePage' });

const props = defineProps<{ pageKey: string }>();

const def = computed(() => getSysPage(props.pageKey));
const { snapshot, loading, error, probing, load, probe } = useOpsConfig();
const modules = computed(() => sortModules(modulesForPage(snapshot.value, props.pageKey)));
const stateText = computed(() => snapshotStateText(snapshot.value));

onMounted(() => load());
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">{{ def?.title }}</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          {{ def?.intro }} 只读；数据来自服务器每 5 分钟生成的脱敏快照<template v-if="snapshot?.generated_at">（{{ snapshot.generated_at }}）</template>，密钥只显示是否已配置。
        </div>
      </div>
      <div class="flex gap-2">
        <ElButton type="primary" plain :loading="probing" @click="probe">立即探测</ElButton>
        <ElButton :loading="loading" @click="load()">
          <ElIcon class="mr-1"><Refresh /></ElIcon>
          刷新
        </ElButton>
      </div>
    </div>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert v-if="stateText" type="error" :title="stateText" :closable="false" class="mb-3" />

    <div v-if="modules.length" class="grid gap-3">
      <ElCard v-for="m in modules" :key="m.id" shadow="never">
        <template #header>
          <div class="flex flex-wrap items-center gap-3">
            <OpsStatusDot :status="m.status" :text="m.conclusion" />
            <span class="font-600">{{ m.title }}</span>
            <span class="text-12px text-[var(--el-text-color-secondary)]">{{ switchText(m) }}</span>
          </div>
        </template>
        <OpsModuleDetail :module="m" />
      </ElCard>
    </div>
    <ElEmpty v-else-if="!loading && !error && !stateText" description="快照里没有这一页的模块" />
  </div>
</template>
