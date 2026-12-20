<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElEmpty, ElMessage, ElProgress, ElTag, ElTooltip } from 'element-plus';
import { type HsRequirements, fetchHsRequirements, hsErrorMessage } from '@/service/api/hardsys';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「需求」：完整度（按类别）、检查表（key / 检查项 / 权重 / 置信 / 答案 / 来源）、
 * 结构化需求清单（角色 / 对象 / 流程 / 页面 / 集成 / 非功能 / 开放问题，带编号，可被计划书点回）、历史问答。
 */
const props = defineProps<{ systemId: number; pm: PmState; focusId?: string | null }>();

const data = ref<HsRequirements | null>(null);
const loading = ref(false);
const view = ref<'items' | 'checklist' | 'qa'>('items');

async function load() {
  loading.value = true;
  try {
    data.value = await fetchHsRequirements(props.systemId);
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载需求失败'));
  } finally {
    loading.value = false;
  }
}
watch(() => props.pm.signals.requirements + props.pm.signals.question, load, { immediate: true });

watch(
  () => props.focusId,
  async (id) => {
    if (!id) return;
    view.value = 'items';
    await nextTick();
    const el = document.getElementById(`hs-req-${id}`);
    if (el) {
      el.scrollIntoView({ behavior: 'smooth', block: 'center' });
      el.classList.add('hs-flash');
      setTimeout(() => el.classList.remove('hs-flash'), 1600);
    }
  },
);

const catLabel: Record<string, string> = {
  goal: '目标',
  roles: '角色与权限',
  entities: '业务对象',
  flows: '核心流程',
  pages: '页面',
  integrations: '集成',
  nfr: '非功能',
  milestones: '里程碑',
  open_questions: '开放问题 / 默认项',
  org: '组织',
  entity: '对象',
  flow: '流程',
  page: '页面',
  integration: '集成',
  research: '研究补充',
};
const srcLabel: Record<string, string> = { user: '用户', research: '研究', ai: 'AI 推断', default: '默认', platform: '平台' };

const total = computed(() => data.value?.completeness.completeness ?? props.pm.stats.completeness ?? 0);
const cats = computed(() => Object.entries(data.value?.completeness.by_category ?? {}));
const itemCats = computed(() => Object.entries(data.value?.items ?? {}).filter(([, arr]) => Array.isArray(arr) && arr.length));
const checklist = computed(() => [...(data.value?.checklist ?? [])].sort((a, b) => a.confidence - b.confidence || b.weight - a.weight));
const gaps = computed(() => checklist.value.filter((c) => c.confidence < 0.8).length);

function confColor(c: number) {
  if (c >= 0.95) return '#67c23a';
  if (c >= 0.6) return '#e6a23c';
  return '#f56c6c';
}
</script>

<template>
  <div class="h-full flex flex-col">
    <div class="shrink-0 border-b border-#ebeef5 px-12px py-8px">
      <div class="flex items-center gap-10px">
        <span class="text-13px font-600">完整度 {{ Math.round(total) }}%</span>
        <span class="text-12px text-#909399">目标 95% · 缺口 {{ gaps }} 项 · 开放问题 {{ data?.completeness.open ?? 0 }}</span>
        <span class="flex-1" />
        <button type="button" class="text-12px" :class="view === 'items' ? 'text-#409eff font-600' : 'text-#606266'" @click="view = 'items'">需求清单</button>
        <button type="button" class="text-12px" :class="view === 'checklist' ? 'text-#409eff font-600' : 'text-#606266'" @click="view = 'checklist'">检查表</button>
        <button type="button" class="text-12px" :class="view === 'qa' ? 'text-#409eff font-600' : 'text-#606266'" @click="view = 'qa'">问答记录</button>
      </div>
      <div class="mt-6px grid grid-cols-4 gap-x-10px gap-y-4px">
        <div v-for="[k, v] in cats" :key="k" class="text-11px">
          <div class="flex justify-between text-#909399"><span>{{ catLabel[k] ?? k }}</span><span>{{ Math.round(v) }}%</span></div>
          <ElProgress :percentage="Math.min(100, Math.round(v))" :show-text="false" :stroke-width="4" :color="confColor(v / 100)" />
        </div>
      </div>
    </div>

    <div v-loading="loading" class="min-h-0 flex-1 overflow-y-auto px-14px py-10px">
      <!-- 需求清单 -->
      <template v-if="view === 'items'">
        <ElEmpty v-if="!itemCats.length" description="PM 还没有写入结构化需求，研究完成后会陆续出现" />
        <div v-for="[cat, arr] in itemCats" :key="cat" class="mb-14px">
          <div class="mb-6px text-12px font-600 text-#606266">{{ catLabel[cat] ?? cat }}（{{ arr.length }}）</div>
          <div v-for="it in arr" :id="`hs-req-${it.id}`" :key="it.id" class="hs-req-row">
            <ElTag size="small" effect="plain" class="shrink-0 font-mono">{{ it.id }}</ElTag>
            <span class="flex-1 text-13px leading-20px">{{ it.text }}</span>
            <ElTooltip :content="`置信 ${(it.confidence * 100).toFixed(0)}% · 来源 ${srcLabel[it.source] ?? it.source}`" placement="left">
              <span class="hs-conf shrink-0" :style="{ background: confColor(it.confidence) }" />
            </ElTooltip>
          </div>
        </div>
      </template>

      <!-- 检查表 -->
      <template v-else-if="view === 'checklist'">
        <table class="hs-ck-table">
          <thead><tr><th>检查项</th><th style="width: 46px">权重</th><th style="width: 70px">置信</th><th>答案 / 来源</th></tr></thead>
          <tbody>
            <tr v-for="c in checklist" :key="c.key">
              <td>
                <div>{{ c.label }}</div>
                <div class="text-11px text-#c0c4cc">{{ c.key }}<span v-if="c.origin === 'research'" class="ml-4px text-#67c23a">研究补充</span></div>
              </td>
              <td class="text-center">{{ c.weight }}</td>
              <td><ElProgress :percentage="Math.round(c.confidence * 100)" :stroke-width="6" :color="confColor(c.confidence)" :format="(p: number) => `${p}%`" /></td>
              <td>
                <span v-if="c.answer">{{ c.answer }}</span>
                <span v-else class="text-#c0c4cc">{{ c.ask || '—' }}</span>
                <ElTag v-if="c.source" size="small" effect="plain" class="ml-4px">{{ srcLabel[c.source] ?? c.source }}</ElTag>
              </td>
            </tr>
          </tbody>
        </table>
      </template>

      <!-- 问答记录 -->
      <template v-else>
        <ElEmpty v-if="!data?.questions.length" description="PM 还没有提问" />
        <div v-for="q in data?.questions ?? []" :key="q.id" class="mb-10px rounded-8px border border-#ebeef5 p-10px text-12px">
          <div class="flex items-center gap-6px">
            <ElTag size="small" effect="plain">第 {{ q.round }} 轮</ElTag>
            <ElTag size="small" :type="q.status === 'pending' ? 'warning' : q.status === 'defaulted' ? 'info' : 'success'" effect="light">
              {{ q.status === 'pending' ? '待答' : q.status === 'defaulted' ? '按默认' : '已答' }}
            </ElTag>
            <span class="text-#c0c4cc">{{ q.checklist_key }}</span>
          </div>
          <div class="mt-4px text-13px font-500">{{ q.question }}</div>
          <div class="mt-2px text-#909399">为什么问：{{ q.why }}</div>
          <div v-if="q.answer" class="mt-2px"><span class="text-#909399">答：</span>{{ q.answer }}</div>
        </div>
      </template>
    </div>
  </div>
</template>

<style scoped>
.hs-req-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 5px 6px;
  border-radius: 6px;
  transition: background 0.3s;
}
.hs-req-row:hover {
  background: #f5f7fa;
}
.hs-req-row.hs-flash {
  background: #fdf6ec;
}
.hs-conf {
  display: inline-block;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  margin-top: 6px;
}
.hs-ck-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.hs-ck-table th,
.hs-ck-table td {
  border-bottom: 1px solid #ebeef5;
  padding: 6px 6px;
  text-align: left;
  vertical-align: top;
}
.hs-ck-table th {
  color: #909399;
  font-weight: 500;
}
</style>
