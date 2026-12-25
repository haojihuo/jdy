<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import DOMPurify from 'dompurify';
import { ElAlert, ElButton, ElEmpty, ElInput, ElMessage, ElMessageBox, ElSelect, ElOption, ElTag, ElTooltip } from 'element-plus';
import {
  type HsPlan,
  type HsPlanBrief,
  approveHsPlan,
  editHsPlan,
  fetchHsPlan,
  fetchHsPlans,
  hsNotifyError,
  requestHsPlan,
} from '@/service/api/hardsys';
import { renderMarkdown } from '@/views/ai-insight/utils/markdown';
import type { PmState } from '../composables/use-pm';

/**
 * 右栏「计划书」：版本切换、九节 Markdown 渲染（需求编号可点 → 跳需求页）、评审意见、
 * 编辑模式（手改 Markdown → 后端 AI 回填 JSON 并报冲突 → 新版本 draft）、批准（有冲突要确认 force）。
 */
const props = defineProps<{ systemId: number; pm: PmState }>();
const emit = defineEmits<{ (e: 'goto-requirement', id: string): void; (e: 'changed'): void }>();

const list = ref<HsPlanBrief[]>([]);
const currentId = ref<number | null>(null);
const plan = ref<HsPlan | null>(null);
const loading = ref(false);
const editing = ref(false);
const draft = ref('');
const saving = ref(false);
const approving = ref(false);
const requesting = ref(false);

const status = computed(() => props.pm.status.value);
const busy = computed(() => props.pm.busy.value);
const completeness = computed(() => props.pm.stats.completeness || 0);

async function loadList(selectLatest = false) {
  try {
    const r = await fetchHsPlans(props.systemId);
    list.value = r.items;
    if (!list.value.length) {
      plan.value = null;
      currentId.value = null;
      return;
    }
    if (selectLatest || !currentId.value || !list.value.some((p) => p.id === currentId.value)) {
      currentId.value = list.value[0].id;
    }
    await loadPlan();
  } catch (err) {
    hsNotifyError(err, '加载计划书失败');
  }
}

async function loadPlan() {
  if (!currentId.value) return;
  loading.value = true;
  try {
    const r = await fetchHsPlan(props.systemId, currentId.value);
    plan.value = r.plan;
    editing.value = false;
  } finally {
    loading.value = false;
  }
}

watch(() => props.pm.signals.plan, () => loadList(true), { immediate: true });
watch(currentId, (v, old) => {
  if (v && v !== old) loadPlan();
});

/** 需求编号 [RL-01] 渲染成可点的 chip */
const html = computed(() => {
  if (!plan.value) return '';
  const raw = renderMarkdown(plan.value.markdown || '');
  const linked = raw.replace(/\[((?:RL|EN|FL|PG|IN|NF|OQ)-[A-Za-z0-9_.-]+)\]/g, '<a class="hs-ref" data-ref="$1">$1</a>');
  // 编号也可能出现在链接地址里，替换后属性会被截断，所以拼完要再净化一遍（和调研报告页同一个做法）
  return DOMPurify.sanitize(linked, { ADD_ATTR: ['target', 'data-more'] });
});

function onBodyClick(e: MouseEvent) {
  const t = e.target as HTMLElement;
  const ref = t?.getAttribute?.('data-ref');
  if (ref) emit('goto-requirement', ref);
}

function startEdit() {
  draft.value = plan.value?.markdown ?? '';
  editing.value = true;
}

async function save() {
  if (!plan.value) return;
  if (draft.value.trim() === (plan.value.markdown || '').trim()) {
    editing.value = false;
    return;
  }
  saving.value = true;
  try {
    const r = await editHsPlan(props.systemId, plan.value.id, draft.value);
    ElMessage.success(r.plan.conflicts?.length ? `已存为 v${r.plan.version}，AI 指出 ${r.plan.conflicts.length} 处冲突` : `已存为 v${r.plan.version}，无冲突`);
    editing.value = false;
    await loadList(true);
    emit('changed');
  } catch (err) {
    hsNotifyError(err, '保存失败');
  } finally {
    saving.value = false;
  }
}

async function approve() {
  if (!plan.value) return;
  const conflicts = plan.value.conflicts?.length ?? 0;
  try {
    await ElMessageBox.confirm(
      conflicts
        ? `这版计划书还有 ${conflicts} 处 AI 指出的冲突，确定按现在这版批准？批准后进入原型阶段。`
        : `批准计划书 v${plan.value.version}？批准后进入原型阶段，之后的改动要新开一版。`,
      '批准计划书',
      { type: conflicts ? 'warning' : 'info', confirmButtonText: '批准', cancelButtonText: '再看看' },
    );
  } catch {
    return;
  }
  approving.value = true;
  try {
    await approveHsPlan(props.systemId, plan.value.id, conflicts > 0);
    ElMessage.success('已批准');
    await loadList(true);
    await props.pm.nudge();
    emit('changed');
  } catch (err) {
    hsNotifyError(err, '批准失败');
  } finally {
    approving.value = false;
  }
}

async function requestPlan() {
  requesting.value = true;
  try {
    await requestHsPlan(props.systemId);
    ElMessage.success(completeness.value >= 95 ? 'PM 开始写计划书' : '未确认项按推荐默认处理，PM 开始写计划书');
    await props.pm.nudge();
  } catch (err) {
    hsNotifyError(err, '操作失败');
  } finally {
    requesting.value = false;
  }
}

const statusTag: Record<string, { text: string; type: 'success' | 'info' | 'warning' | 'danger' }> = {
  draft: { text: '草稿（您改过）', type: 'warning' },
  reviewed: { text: '已评审', type: 'info' },
  approved: { text: '已批准', type: 'success' },
  superseded: { text: '旧版本', type: 'info' },
};
const severityType: Record<string, 'danger' | 'warning' | 'info'> = { high: 'danger', medium: 'warning', low: 'info' };
</script>

<template>
  <div class="h-full flex flex-col">
    <div class="shrink-0 flex flex-wrap items-center gap-8px border-b border-#ebeef5 px-12px py-8px">
      <ElSelect v-if="list.length" v-model="currentId" size="small" style="width: 190px">
        <ElOption v-for="p in list" :key="p.id" :value="p.id" :label="`v${p.version} · ${statusTag[p.status]?.text ?? p.status}${p.conflicts ? ` · ${p.conflicts} 冲突` : ''}`" />
      </ElSelect>
      <ElTag v-if="plan" size="small" :type="statusTag[plan.status]?.type ?? 'info'">{{ statusTag[plan.status]?.text ?? plan.status }}</ElTag>
      <span class="flex-1" />
      <template v-if="plan && !editing">
        <ElButton size="small" :disabled="plan.status === 'approved' || busy" @click="startEdit">编辑 Markdown</ElButton>
        <ElButton size="small" type="primary" :disabled="plan.status === 'approved' || plan.status === 'superseded' || busy" :loading="approving" @click="approve">批准</ElButton>
      </template>
      <template v-else-if="editing">
        <ElButton size="small" @click="editing = false">取消</ElButton>
        <ElButton size="small" type="primary" :loading="saving" @click="save">保存并让 AI 核对</ElButton>
      </template>
    </div>

    <div v-if="!plan" class="flex-1 flex items-center justify-center">
      <ElEmpty :description="busy ? (status === 'planning' ? 'PM 正在写计划书…' : 'PM 工作中') : '还没有计划书'">
        <ElButton v-if="!busy && status !== 'approved'" type="primary" :loading="requesting" @click="requestPlan">
          {{ completeness >= 95 ? '现在生成计划书' : `完整度 ${Math.round(completeness)}%，按推荐默认生成` }}
        </ElButton>
      </ElEmpty>
    </div>

    <div v-else class="min-h-0 flex-1 overflow-y-auto px-14px py-10px">
      <ElAlert v-if="plan.conflicts?.length" type="warning" :closable="false" class="mb-10px">
        <template #title>AI 指出 {{ plan.conflicts.length }} 处冲突（您改的 Markdown 与其它内容矛盾）</template>
        <ul class="m-0 pl-16px text-12px leading-20px">
          <li v-for="(c, i) in plan.conflicts" :key="i">
            <b>{{ c.section }}</b>：{{ c.issue }}
            <span v-if="c.suggestion" class="text-#909399">—— 建议：{{ c.suggestion }}</span>
          </li>
        </ul>
      </ElAlert>
      <ElAlert v-if="plan.review?.issues?.length" :type="plan.review.verdict === 'pass' ? 'success' : 'info'" :closable="false" class="mb-10px">
        <template #title>第二意见评审：{{ plan.review.verdict === 'pass' ? '通过' : '有修改建议' }}（{{ plan.review.issues.length }} 条）</template>
        <ul class="m-0 pl-16px text-12px leading-20px">
          <li v-for="(it, i) in plan.review.issues" :key="i">
            <ElTag size="small" :type="severityType[it.severity] ?? 'info'" effect="plain" class="mr-4px">{{ it.severity }}</ElTag>
            <b>{{ it.section }}</b>：{{ it.issue }}
            <span v-if="it.fix" class="text-#909399">—— {{ it.fix }}</span>
          </li>
        </ul>
      </ElAlert>

      <ElInput v-if="editing" v-model="draft" type="textarea" :autosize="{ minRows: 24 }" class="hs-md-editor" />
      <div v-else class="hs-plan-md" @click="onBodyClick" v-html="html" />
      <ElTooltip v-if="!editing" content="点功能条目后的编号可跳到需求清单" placement="top">
        <div class="mt-12px text-center text-11px text-#c0c4cc">v{{ plan.version }} · {{ plan.created_at?.slice(0, 16).replace('T', ' ') }}</div>
      </ElTooltip>
    </div>
  </div>
</template>

<style scoped>
.hs-plan-md {
  font-size: 13px;
  line-height: 1.7;
  color: #303133;
}
.hs-plan-md :deep(h2) {
  font-size: 15px;
  margin: 18px 0 8px;
  padding-bottom: 4px;
  border-bottom: 1px solid #ebeef5;
}
.hs-plan-md :deep(h3) {
  font-size: 14px;
  margin: 12px 0 6px;
}
.hs-plan-md :deep(table) {
  border-collapse: collapse;
  width: 100%;
  margin: 8px 0;
  font-size: 12px;
}
.hs-plan-md :deep(th),
.hs-plan-md :deep(td) {
  border: 1px solid #ebeef5;
  padding: 4px 8px;
  text-align: left;
}
.hs-plan-md :deep(th) {
  background: #f5f7fa;
}
.hs-plan-md :deep(ul),
.hs-plan-md :deep(ol) {
  padding-left: 20px;
}
.hs-plan-md :deep(.hs-ref) {
  display: inline-block;
  padding: 0 6px;
  margin: 0 2px;
  border-radius: 4px;
  background: #ecf5ff;
  color: #409eff;
  font-size: 11px;
  cursor: pointer;
}
.hs-md-editor :deep(textarea) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  line-height: 1.6;
}
</style>
