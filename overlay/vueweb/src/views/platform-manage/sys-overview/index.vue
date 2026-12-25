<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElIcon, ElInput, ElOption, ElSelect, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import type { OpsModule, OpsStatus } from '@/service/api/ops-config';
import AmapSettingsCard from './components/amap-settings-card.vue';
import OpsModuleDetail from './components/ops-module-detail.vue';
import OpsStatusDot from './components/ops-status-dot.vue';
import {
  STATUS_META,
  SYS_PAGES,
  filterModules,
  internalLink,
  keyText,
  probeTag,
  probeText,
  snapshotStateText,
  sortModules,
  summaryOf,
  switchText,
} from './components/ops-config-view';
import { useOpsConfig } from './components/use-ops-config';

/**
 * 平台管理 → 系统设置 → 功能开关与接入状态（平台后台 W4；方案 product/admin-plan/A4 §2.2）。
 *
 * 每个模块一行：红黄绿 + 结论、开关、依赖（密钥只说配没配）、健康探针、为什么红 / 黄、去配置。
 * 数据来自服务器 root 每 5 分钟生成的脱敏快照（GET /api/v1/ops/config/status）；快照不新鲜或没通过自检一律显示「状态未知」。
 * 「立即探测」只是让服务器尽快重跑一次（POST /api/v1/ops/config/probe），除了「高德地图」卡片，本页没有修改入口。
 */
defineOptions({ name: 'PlatformSysOverview' });

const { snapshot, loading, error, probing, load, probe } = useOpsConfig();

const group = ref('');
const status = ref<OpsStatus | ''>('');
const q = ref('');

const stateText = computed(() => snapshotStateText(snapshot.value));
const usable = computed(() => snapshot.value?.state === 'ok');
const summary = computed(() => (usable.value ? summaryOf(snapshot.value) : []));
const groups = computed(() => snapshot.value?.groups ?? []);
const groupTitle = (id: string) => groups.value.find((g) => g.id === id)?.title ?? id;
const rows = computed<OpsModule[]>(() =>
  usable.value ? sortModules(filterModules(snapshot.value?.modules ?? [], { group: group.value, status: status.value, q: q.value })) : [],
);
const pageTitle = (key: string | null) => SYS_PAGES.find((p) => p.key === key)?.title ?? '';
const pagePath = (key: string | null) => (key ? `/platform-manage/${key}` : null);

function toggleStatus(s: OpsStatus) {
  status.value = status.value === s ? '' : s;
}

onMounted(() => load());
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">功能开关与接入状态</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          每个模块的开关、依赖、健康一屏看全。数据来自服务器每 5 分钟生成的脱敏快照<template v-if="snapshot?.generated_at">（{{ snapshot.generated_at }}，用时
          {{ snapshot.duration_ms }} ms）</template>；密钥只显示是否已配置。除了下面的高德地图，后台不提供填写或查看密钥的入口，换密钥走 SSH 和脚本。
        </div>
      </div>
      <div class="flex gap-2">
        <ElTooltip content="让服务器马上重跑一次检查（约 1–2 分钟出结果）" placement="top">
          <ElButton type="primary" plain :loading="probing" @click="probe">立即探测</ElButton>
        </ElTooltip>
        <ElButton :loading="loading" @click="load()">
          <ElIcon class="mr-1"><Refresh /></ElIcon>
          刷新
        </ElButton>
      </div>
    </div>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
    <ElAlert v-if="stateText" type="error" :title="stateText" :closable="false" class="mb-3" />
    <ElAlert v-if="snapshot?.probe_pending && !probing" type="info" title="有一次「立即探测」在排队，服务器每分钟处理一次" :closable="false" class="mb-3" />

    <AmapSettingsCard />

    <ElCard v-if="usable" shadow="never" class="mb-3">
      <div class="flex flex-wrap items-center gap-3">
        <button
          v-for="s in summary"
          :key="s.status"
          type="button"
          class="ops-sum"
          :class="{ 'ops-sum--on': status === s.status }"
          @click="toggleStatus(s.status)"
        >
          <OpsStatusDot :status="s.status" />
          <span class="ml-1 font-600">{{ s.count }}</span>
        </button>
        <span class="flex-1" />
        <ElSelect v-model="group" placeholder="全部分类" clearable class="w-160px">
          <ElOption v-for="g in groups" :key="g.id" :label="g.title" :value="g.id" />
        </ElSelect>
        <ElSelect v-model="status" placeholder="全部状态" clearable class="w-120px">
          <ElOption v-for="(m, k) in STATUS_META" :key="k" :label="m.text" :value="k" />
        </ElSelect>
        <ElInput v-model="q" placeholder="搜模块 / 配置键" clearable class="w-200px" />
      </div>
      <div class="mt-2 flex flex-wrap gap-2 text-12px">
        <span class="text-[var(--el-text-color-secondary)]">分页查看：</span>
        <RouterLink v-for="p in SYS_PAGES.slice(1)" :key="p.key" :to="`/platform-manage/${p.key}`" class="text-[var(--el-color-primary)]">
          {{ p.title }}
        </RouterLink>
      </div>
    </ElCard>

    <ElCard v-if="usable" shadow="never">
      <ElTable :data="rows" row-key="id" size="small" empty-text="没有符合条件的模块">
        <ElTableColumn type="expand">
          <template #default="{ row }">
            <div class="px-4 py-2">
              <OpsModuleDetail :module="row" />
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="150">
          <template #default="{ row }">
            <OpsStatusDot :status="row.status" :text="row.conclusion" />
          </template>
        </ElTableColumn>
        <ElTableColumn label="模块" min-width="190">
          <template #default="{ row }">
            <div class="font-600">{{ row.title }}</div>
            <div class="text-12px text-[var(--el-text-color-secondary)]">{{ groupTitle(row.group) }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="开关" width="130">
          <template #default="{ row }">{{ switchText(row) }}</template>
        </ElTableColumn>
        <ElTableColumn label="依赖" min-width="240">
          <template #default="{ row }">
            <div class="flex flex-wrap gap-1">
              <ElTooltip v-for="k in row.keys.slice(0, 6)" :key="`${k.src}:${k.key}`" :content="`${k.label}：${keyText(k)}`" placement="top">
                <ElTag size="small" :type="k.state === 'SET' ? 'success' : 'info'" effect="plain">
                  {{ k.state === 'SET' ? '✓' : '✗' }} {{ k.label }}
                </ElTag>
              </ElTooltip>
              <span v-if="row.keys.length > 6" class="text-12px text-[var(--el-text-color-secondary)]">等 {{ row.keys.length }} 项</span>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="健康" min-width="200">
          <template #default="{ row }">
            <div class="flex flex-wrap gap-1">
              <ElTooltip v-for="p in row.probes" :key="p.id" :content="`${p.label}：${probeText(p)}`" placement="top">
                <ElTag size="small" :type="probeTag(p)">{{ p.label }}</ElTag>
              </ElTooltip>
              <span v-if="!row.probes.length" class="text-12px text-[var(--el-text-color-secondary)]">—</span>
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="说明" min-width="260">
          <template #default="{ row }">
            <div v-for="(m, i) in row.messages" :key="i" class="text-12px leading-18px" :class="m.level === 'red' ? 'text-[var(--el-color-danger)]' : 'text-[var(--el-color-warning)]'">
              {{ m.text }}
            </div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="去配置" min-width="170">
          <template #default="{ row }">
            <div class="flex flex-col gap-1 text-12px">
              <RouterLink v-if="row.page && pagePath(row.page)" :to="pagePath(row.page)!" class="text-[var(--el-color-primary)]">{{ pageTitle(row.page) }}</RouterLink>
              <RouterLink v-if="internalLink(row.configure.link)" :to="internalLink(row.configure.link)!" class="text-[var(--el-color-primary)]">打开配置页</RouterLink>
              <code v-if="row.configure.script">{{ row.configure.script }}</code>
            </div>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>
  </div>
</template>

<style scoped>
.ops-sum {
  display: inline-flex;
  align-items: center;
  padding: 4px 10px;
  border: 1px solid var(--el-border-color);
  border-radius: 14px;
  background: transparent;
  cursor: pointer;
}
.ops-sum--on {
  border-color: var(--el-color-primary);
}
</style>
