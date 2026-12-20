<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElEmpty, ElInputNumber, ElOption, ElSelect } from 'element-plus';
import { LogApiError, SYS_ENDPOINTS, fetchPlatformRaw } from '@/service/api/log-center';
import { fmtAt } from '../log-center/components/log-center-dict';

/**
 * 平台管理 → 日志与审计 → 最近日志（平台后台 X2；A3 §2.4「只读查看最近 N 行」）。
 * 只能看白名单里的日志（按 key 选，不接受任意路径）；内容是 root 每分钟生成的脱敏尾部快照，后台不读原始文件。
 * 接口（X1 LG5）：GET sys/tail → { items: [{ key, group, lines, updated_at }] }；GET sys/tail/{key} → { key, lines: string[], mtime }。
 * 快照本身就是最近 200 行，「行数」只在前端截取最后 N 行。
 */
defineOptions({ name: 'PlatformLogTail' });

interface TailKey {
  key: string;
  title?: string;
  group?: string | null;
}

const keys = ref<TailKey[]>([]);
const key = ref('');
const lines = ref(200);
const text = ref('');
const updatedAt = ref('');
const loading = ref(false);
const error = ref('');
const missing = ref(false);

function keysOf(data: unknown): TailKey[] {
  const list = Array.isArray(data) ? data : (data as { items?: unknown })?.items;
  if (!Array.isArray(list)) return [];
  return list
    .map((x) =>
      typeof x === 'string' ? { key: x } : { key: String((x as TailKey)?.key ?? ''), title: (x as TailKey)?.title, group: (x as TailKey)?.group ?? null },
    )
    .filter((x) => x.key !== '');
}

async function loadKeys() {
  try {
    keys.value = keysOf(await fetchPlatformRaw(SYS_ENDPOINTS.tailKeys));
    if (!key.value && keys.value.length) key.value = keys.value[0].key;
  } catch (e) {
    if (e instanceof LogApiError && e.status === 404) missing.value = true;
    else error.value = (e as Error).message || '加载失败';
  }
}

async function loadTail() {
  if (!key.value) return;
  loading.value = true;
  error.value = '';
  try {
    const data = await fetchPlatformRaw<Record<string, any>>(SYS_ENDPOINTS.tail(key.value), { lines: lines.value });
    const all = Array.isArray(data?.lines) ? (data.lines as unknown[]).map(String) : null;
    const ls = all ? all.slice(-lines.value) : null;
    text.value = ls ? ls.join('\n') : typeof data?.text === 'string' ? data.text : typeof data === 'string' ? data : '';
    const t = data?.mtime ?? data?.updated_at;
    updatedAt.value = typeof t === 'string' ? t : '';
  } catch (e) {
    text.value = '';
    if (e instanceof LogApiError && e.status === 404) error.value = '这个日志暂时没有快照';
    else error.value = (e as Error).message || '加载失败';
  } finally {
    loading.value = false;
  }
}

onMounted(async () => {
  await loadKeys();
  if (key.value) await loadTail();
});
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">最近日志</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">只读查看白名单日志的最近若干行（已脱敏，约每分钟更新一次）。完整排障请走服务器 SSH。</div>
    </div>
    <ElEmpty v-if="missing" :image-size="80" description="日志尾部快照接口尚未上线（日志汇聚包 X1 交付后自动显示）" class="log-tail-missing" />
    <template v-else>
      <div class="mb-3 flex flex-wrap items-center gap-2">
        <ElSelect v-model="key" placeholder="选择日志" style="width: 260px" filterable>
          <ElOption v-for="k in keys" :key="k.key" :label="k.title || k.group ? `${k.title || k.group}（${k.key}）` : k.key" :value="k.key" />
        </ElSelect>
        <ElInputNumber v-model="lines" :min="20" :max="200" :step="20" />
        <span class="text-12px">行</span>
        <ElButton type="primary" :loading="loading" :disabled="!key" @click="loadTail">查看</ElButton>
        <span v-if="updatedAt" class="text-12px text-[var(--el-text-color-secondary)]">快照时间 {{ fmtAt(updatedAt) }}</span>
      </div>
      <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />
      <pre v-loading="loading" class="log-tail__pre">{{ text || '（空）' }}</pre>
    </template>
  </div>
</template>

<style scoped>
.log-tail__pre {
  min-height: 300px;
  max-height: calc(100vh - 260px);
  overflow: auto;
  margin: 0;
  padding: 12px;
  border-radius: 6px;
  background: var(--el-fill-color-darker);
  color: var(--el-text-color-primary);
  font-size: 12px;
  line-height: 1.5;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
