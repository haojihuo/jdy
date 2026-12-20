<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElDatePicker, ElEmpty, ElTabPane, ElTabs } from 'element-plus';
import { LogApiError, SYS_ENDPOINTS, fetchPlatformRaw } from '@/service/api/log-center';
import LogGenericTable from '../log-center/components/log-generic-table.vue';

/**
 * 平台管理 → 日志与审计 → 系统运行（平台后台 X2；A3 §2.1 O 类、§2.4）。
 * 六个页签：错误 Top / 慢接口（sys/top）、任务看板（sys/jobs）、失败任务（sys/job-runs）、服务健康（sys/health）、汇聚状态（sys/sync）。
 * 数据由 X1（LG4 汇聚器、LG5 root log-digest.sh / jdy2-cronwrap / health 落库）写进 log-service，查询路径见 service/api/log-center.ts SYS_ENDPOINTS。
 * 接口还没上线（404）时显示「尚未上线」，不报错。
 */
defineOptions({ name: 'PlatformLogSystem' });

type TabKey = 'top' | 'slow' | 'jobs' | 'failed' | 'health' | 'sync';
const TABS: { key: TabKey; label: string; desc: string; path: string; params?: Record<string, string> }[] = [
  { key: 'top', label: '错误 Top', path: SYS_ENDPOINTS.top, desc: '各服务 ERROR 及以上按「服务 + 级别 + 消息指纹」汇总（数字已去掉、内容已脱敏），次数多的在前。' },
  { key: 'slow', label: '慢接口', path: SYS_ENDPOINTS.top, params: { level: 'slow,http5xx' }, desc: '来自 nginx 请求耗时 / 5xx 与 php-fpm 慢日志，按接口指纹汇总。' },
  { key: 'jobs', label: '任务看板', path: SYS_ENDPOINTS.jobs, desc: '各定时任务的运行次数、失败次数、最长耗时、最近一次与最近一次失败。' },
  { key: 'failed', label: '失败任务', path: SYS_ENDPOINTS.jobRuns, params: { failed: '1' }, desc: '退出码不为 0 的任务运行明细（含错误样例）。' },
  { key: 'health', label: '服务健康', path: SYS_ENDPOINTS.health, desc: '各探测目标（服务 /health、证书、磁盘）在时间范围内的最新结果。' },
  { key: 'sync', label: '汇聚状态', path: SYS_ENDPOINTS.sync, desc: '日志汇聚器各来源的游标、累计行数、最近成功与最近错误（时间范围不影响本页签）。' },
];

const tab = ref<TabKey>('top');
const range = ref<[string, string] | null>(null);
const blank = () => ({ items: [] as Array<Record<string, any>>, loading: false, error: '', missing: false, loaded: false });
const state = reactive<Record<TabKey, ReturnType<typeof blank>>>({
  top: blank(),
  slow: blank(),
  jobs: blank(),
  failed: blank(),
  health: blank(),
  sync: blank(),
});

function itemsOf(data: unknown): Array<Record<string, any>> {
  if (Array.isArray(data)) return data as Array<Record<string, any>>;
  const items = (data as { items?: unknown })?.items;
  return Array.isArray(items) ? (items as Array<Record<string, any>>) : [];
}

async function load(key: TabKey) {
  const s = state[key];
  s.loading = true;
  s.error = '';
  s.missing = false;
  try {
    const t = TABS.find((x) => x.key === key)!;
    const data = await fetchPlatformRaw(t.path, { ...t.params, from: range.value?.[0], to: range.value?.[1], per_page: 100 });
    s.items = itemsOf(data);
  } catch (e) {
    s.items = [];
    if (e instanceof LogApiError && e.status === 404) s.missing = true;
    else s.error = (e as Error).message || '加载失败';
  } finally {
    s.loading = false;
    s.loaded = true;
  }
}

function onTab(name: string | number) {
  const key = name as TabKey;
  if (!state[key].loaded) void load(key);
}

onMounted(() => load('top'));
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
      <div>
        <div class="text-16px font-600">系统运行</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">文件日志由服务器 root 定时脱敏摘要后入库，后台不直接读原始日志文件。</div>
      </div>
      <div class="flex gap-2">
        <ElDatePicker
          v-model="range"
          type="datetimerange"
          value-format="YYYY-MM-DD HH:mm:ss"
          start-placeholder="开始（默认最近 7 天）"
          end-placeholder="结束"
          style="width: 340px"
        />
        <ElButton type="primary" :loading="state[tab].loading" @click="load(tab)">查询</ElButton>
      </div>
    </div>
    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane v-for="t in TABS" :key="t.key" :label="t.label" :name="t.key">
        <div class="mb-2 text-12px text-[var(--el-text-color-secondary)]">{{ t.desc }}</div>
        <ElEmpty v-if="state[t.key].missing" :image-size="80" description="系统日志摘要接口尚未上线（日志汇聚包 X1 交付后自动显示）" class="log-sys-missing" />
        <template v-else>
          <ElAlert v-if="state[t.key].error" type="error" :title="state[t.key].error" :closable="false" class="mb-3" />
          <LogGenericTable :items="state[t.key].items" :loading="state[t.key].loading" />
        </template>
      </ElTabPane>
    </ElTabs>
  </div>
</template>
