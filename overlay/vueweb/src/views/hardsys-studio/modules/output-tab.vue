<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCollapse, ElCollapseItem, ElEmpty, ElMessage, ElOption, ElSelect, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import { Download, Refresh } from '@element-plus/icons-vue';
import { type HsSelfCheckItem, type HsVersion, type HsVersionBrief, downloadHsVersion, fetchHsVersion, fetchHsVersions, hsNotifyError } from '@/service/api/hardsys';
import { renderMarkdown } from '@/views/ai-insight/utils/markdown';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「输出」（第 4 批 a）：交付版本列表 → 变更说明（程序生成的 changelog）/ 自检七项报告 / 冒烟用例 / 导出代码 zip。
 */
const props = defineProps<{ systemId: number; pm: PmState }>();
const emit = defineEmits<{ (e: 'open-tab', tab: string): void }>();

const list = ref<HsVersionBrief[]>([]);
const currentId = ref<number | null>(null);
const version = ref<HsVersion | null>(null);
const loading = ref(false);
const exporting = ref(false);
const open = ref<string[]>(['changelog', 'selfcheck']);

const slug = computed(() => props.pm.overview.value?.system.slug ?? 'system');
const STATUS: Record<string, { text: string; type: 'success' | 'info' | 'warning' }> = {
  built: { text: '已构建', type: 'info' },
  deployed: { text: '已部署', type: 'success' },
  retired: { text: '旧版本', type: 'info' },
};

async function loadList(selectCurrent = false) {
  loading.value = true;
  try {
    const r = await fetchHsVersions(props.systemId);
    list.value = r.items;
    if (!r.items.length) {
      version.value = null;
      currentId.value = null;
      return;
    }
    if (selectCurrent || !currentId.value || !r.items.some((v) => v.id === currentId.value)) {
      currentId.value = r.current_version_id && r.items.some((v) => v.id === r.current_version_id) ? r.current_version_id : r.items[0].id;
    }
    await loadOne();
  } catch (err) {
    hsNotifyError(err, '加载版本失败');
  } finally {
    loading.value = false;
  }
}

async function loadOne() {
  if (!currentId.value) return;
  try {
    const r = await fetchHsVersion(props.systemId, currentId.value);
    version.value = r.version;
  } catch (err) {
    hsNotifyError(err, '加载失败');
  }
}

// 交付了新版本（pipeline 事件 succeeded / versionId 变）就刷新
watch(
  () => [props.pm.pipeline.versionId, props.pm.pipeline.status] as const,
  ([vid, st], old) => {
    if (!old || vid !== old[0] || (st === 'succeeded' && st !== old[1])) loadList(true);
  },
  { immediate: true },
);
watch(currentId, (v, old) => {
  if (v && v !== old) loadOne();
});

async function exportZip() {
  if (!version.value) return;
  exporting.value = true;
  try {
    await downloadHsVersion(props.systemId, version.value, slug.value);
  } catch (err) {
    hsNotifyError(err, '导出失败');
  } finally {
    exporting.value = false;
  }
}

const checks = computed<HsSelfCheckItem[]>(() => {
  const r = version.value?.reports;
  if (!r) return [];
  const out = [...(r.selfcheck ?? [])];
  if (r.smoke) out.push(r.smoke);
  return out;
});
const smokeCases = computed(() => version.value?.reports?.smoke?.cases ?? []);
const allOk = computed(() => checks.value.length > 0 && checks.value.every((c) => c.ok));

function fmtMs(ms?: number) {
  return ms ? `${(ms / 1000).toFixed(1)}s` : '—';
}
function copyCommit() {
  if (!version.value?.commit) return;
  navigator.clipboard?.writeText(version.value.commit).then(() => ElMessage.success('已复制 commit'));
}
</script>

<template>
  <div class="hs-output-tab h-full flex flex-col overflow-hidden">
    <div v-if="!list.length" class="h-full flex items-center justify-center">
      <ElEmpty :description="pm.pipelineBusy.value ? '正在开发，交付后版本会出现在这里' : '还没有交付版本；原型批准后在「开发」里开始'">
        <ElButton @click="emit('open-tab', 'develop')">去「开发」</ElButton>
      </ElEmpty>
    </div>

    <template v-else>
      <div class="shrink-0 flex flex-wrap items-center gap-8px border-b border-#ebeef5 px-12px py-8px">
        <ElSelect v-model="currentId" size="small" style="width: 220px">
          <ElOption v-for="v in list" :key="v.id" :value="v.id" :label="`v${v.version} · ${STATUS[v.status]?.text ?? v.status}${v.is_current ? '（当前）' : ''}`" />
        </ElSelect>
        <ElTag v-if="version" size="small" :type="STATUS[version.status]?.type ?? 'info'">{{ STATUS[version.status]?.text ?? version.status }}</ElTag>
        <ElTag v-if="checks.length" size="small" effect="plain" :type="allOk ? 'success' : 'danger'">自检 {{ checks.filter((c) => c.ok).length }}/{{ checks.length }}</ElTag>
        <ElTooltip v-if="version?.commit" content="点击复制完整 commit" placement="bottom">
          <span class="cursor-pointer font-mono text-12px text-#909399" @click="copyCommit">{{ version.short_commit }}</span>
        </ElTooltip>
        <span v-if="version" class="text-12px text-#909399">{{ version.files_count }} 个文件</span>
        <span class="flex-1" />
        <ElButton size="small" :icon="Refresh" :loading="loading" @click="loadList()">刷新</ElButton>
        <ElButton v-if="version" size="small" type="primary" plain :icon="Download" :loading="exporting" @click="exportZip">导出代码 zip</ElButton>
      </div>

      <div v-if="version" class="min-h-0 flex-1 overflow-y-auto p-12px">
        <ElCollapse v-model="open">
          <ElCollapseItem name="changelog" title="变更说明">
            <div class="hs-md text-13px" v-html="renderMarkdown(version.changelog || '')" />
          </ElCollapseItem>
          <ElCollapseItem name="selfcheck" :title="`自检报告（${checks.filter((c) => c.ok).length}/${checks.length} 通过）`">
            <div v-if="!checks.length" class="text-12px text-#909399">这版没有自检报告</div>
            <div v-for="c in checks" :key="c.name" class="mb-8px rounded-8px border p-10px" :class="c.ok ? 'border-#e1f3d8 bg-#f0f9eb' : 'border-#fde2e2 bg-#fef0f0'">
              <div class="flex items-center gap-8px text-13px">
                <ElTag size="small" :type="c.ok ? 'success' : 'danger'" effect="dark">{{ c.ok ? '通过' : '未通过' }}</ElTag>
                <span class="font-500">{{ c.label }}</span>
                <span class="text-12px text-#909399">{{ c.name }}</span>
                <span class="flex-1" />
                <span class="text-12px text-#909399">{{ fmtMs(c.ms) }}</span>
              </div>
              <pre class="mt-6px whitespace-pre-wrap break-all text-12px leading-18px text-#606266 m-0">{{ c.detail }}</pre>
              <div v-if="c.files?.length" class="mt-4px text-12px text-#909399">相关文件：{{ c.files.join('、') }}</div>
            </div>
          </ElCollapseItem>
          <ElCollapseItem v-if="smokeCases.length" name="smoke" :title="`沙箱冒烟用例（${smokeCases.filter((c) => c.ok).length}/${smokeCases.length}）`">
            <ElTable :data="smokeCases" size="small" stripe>
              <ElTableColumn prop="path" label="接口" min-width="180">
                <template #default="{ row }">GET {{ row.path }}</template>
              </ElTableColumn>
              <ElTableColumn prop="who" label="以谁的身份" width="120" />
              <ElTableColumn prop="expect" label="期望" width="70" />
              <ElTableColumn prop="got" label="实际" width="90" />
              <ElTableColumn label="结果" width="80">
                <template #default="{ row }"><ElTag size="small" :type="row.ok ? 'success' : 'danger'" effect="plain">{{ row.ok ? '✓' : '✗' }}</ElTag></template>
              </ElTableColumn>
            </ElTable>
          </ElCollapseItem>
          <ElCollapseItem name="meta" title="版本信息">
            <div class="grid grid-cols-2 gap-x-16px gap-y-4px text-12px text-#606266">
              <div>版本：v{{ version.version }}</div>
              <div>状态：{{ STATUS[version.status]?.text ?? version.status }}</div>
              <div>commit：<span class="font-mono">{{ version.commit }}</span></div>
              <div>文件数：{{ version.files_count }}</div>
              <div>部署：{{ version.deployment_id ? `#${version.deployment_id}` : '—' }}</div>
              <div>流水线：{{ version.run_id ? `#${version.run_id}` : '—' }}</div>
              <div>时间：{{ version.created_at }}</div>
            </div>
          </ElCollapseItem>
        </ElCollapse>
      </div>
    </template>
  </div>
</template>

<style scoped>
.hs-md :deep(h1),
.hs-md :deep(h2),
.hs-md :deep(h3) {
  margin: 10px 0 6px;
  font-size: 14px;
  font-weight: 600;
}
.hs-md :deep(ul) {
  padding-left: 20px;
  margin: 4px 0;
}
.hs-md :deep(code) {
  padding: 0 4px;
  border-radius: 3px;
  background: #f5f7fa;
  font-size: 12px;
}
</style>
