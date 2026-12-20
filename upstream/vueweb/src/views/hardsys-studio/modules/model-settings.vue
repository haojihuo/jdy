<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElButton, ElInputNumber, ElMessage, ElOption, ElSelect, ElTag, ElTooltip } from 'element-plus';
import { type HsModelSettings, type HsStageRow, fetchHsModelSettings, hsErrorMessage, putHsModelSettings } from '@/service/api/hardsys';

/**
 * 设置 → 模型：每个阶段的 primary / reviewer / arbiter / effort / max_tokens 可改（只能选 config 里声明的模型），
 * 旁边显示评测基线分（hs:eval 写入 hs_model_evals 的 suite × model 平均分），看分改路由。
 */
const data = ref<HsModelSettings | null>(null);
const loading = ref(false);
const saving = ref(false);
const edits = reactive<Record<string, { primary: string | null; reviewer: string | null; arbiter: string | null; effort: string | null; max_tokens: number | null }>>({});

async function load() {
  loading.value = true;
  try {
    data.value = await fetchHsModelSettings();
    for (const s of data.value.stages) {
      edits[s.stage] = { primary: s.primary, reviewer: s.reviewer, arbiter: s.arbiter, effort: s.effort, max_tokens: s.max_tokens };
    }
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '加载模型设置失败'));
  } finally {
    loading.value = false;
  }
}
onMounted(load);

const models = computed(() => data.value?.models ?? []);
const efforts = ['low', 'medium', 'high', 'max'];

/** suite → 这个阶段该看哪套评测 */
const suiteOfStage: Record<string, string[]> = {
  pm_brain: ['requirements'],
  research_read: ['research'],
  research_skim: ['research'],
  research_conclude: ['research', 'plan'],
  plan: ['plan'],
  quick: ['smoke'],
};

function score(stage: string, model: string | null) {
  if (!model || !data.value) return null;
  const suites = suiteOfStage[stage] ?? [];
  const rows = data.value.scores.filter((s) => s.model === model && (suites.length === 0 || suites.includes(s.suite)));
  if (!rows.length) return null;
  const avg = rows.reduce((a, r) => a + r.avg_score * r.n, 0) / rows.reduce((a, r) => a + r.n, 0);
  return { avg, n: rows.reduce((a, r) => a + r.n, 0), suites: rows.map((r) => `${r.suite} ${r.avg_score.toFixed(2)}`).join(' · ') };
}

function changed(s: HsStageRow) {
  const e = edits[s.stage];
  const d = (s.default ?? {}) as Record<string, unknown>;
  return (
    e.primary !== (d.primary ?? null) ||
    (e.reviewer ?? null) !== (d.reviewer ?? null) ||
    (e.arbiter ?? null) !== (d.arbiter ?? null) ||
    (e.effort ?? null) !== (d.effort ?? null) ||
    (e.max_tokens ?? null) !== (d.max_tokens ?? null)
  );
}

async function save() {
  if (!data.value) return;
  const stages: Record<string, Record<string, unknown>> = {};
  for (const s of data.value.stages) {
    if (!changed(s)) continue;
    const e = edits[s.stage];
    const d = (s.default ?? {}) as Record<string, unknown>;
    const p: Record<string, unknown> = {};
    if (e.primary !== (d.primary ?? null)) p.primary = e.primary;
    if ((e.reviewer ?? null) !== (d.reviewer ?? null)) p.reviewer = e.reviewer ?? '';
    if ((e.arbiter ?? null) !== (d.arbiter ?? null)) p.arbiter = e.arbiter ?? '';
    if ((e.effort ?? null) !== (d.effort ?? null) && e.effort) p.effort = e.effort;
    if ((e.max_tokens ?? null) !== (d.max_tokens ?? null) && e.max_tokens) p.max_tokens = e.max_tokens;
    stages[s.stage] = p;
  }
  saving.value = true;
  try {
    await putHsModelSettings(stages);
    ElMessage.success('已保存，下一次模型调用起生效');
    await load();
  } catch (err) {
    ElMessage.error(hsErrorMessage(err, '保存失败'));
  } finally {
    saving.value = false;
  }
}

function resetStage(s: HsStageRow) {
  const d = (s.default ?? {}) as Record<string, any>;
  edits[s.stage] = {
    primary: d.primary ?? null,
    reviewer: d.reviewer ?? null,
    arbiter: d.arbiter ?? null,
    effort: d.effort ?? null,
    max_tokens: d.max_tokens ?? null,
  };
}
</script>

<template>
  <div v-loading="loading" class="hs-models">
    <div class="mb-8px flex items-center gap-8px">
      <span class="text-12px text-#909399">按阶段路由：primary 主用 → fallback 兜底；reviewer 出第二意见；arbiter 仲裁分歧。分数来自 `hs:eval` 评测基线（suite 平均分，0~1）。</span>
      <span class="flex-1" />
      <ElButton size="small" :loading="loading" @click="load">刷新</ElButton>
      <ElButton size="small" type="primary" :loading="saving" @click="save">保存覆盖</ElButton>
    </div>

    <div class="mb-10px flex flex-wrap gap-6px">
      <ElTooltip v-for="m in models" :key="m.id" :content="`${m.provider} · ${m.configured ? '已配密钥' : '未配密钥'}${m.notes ? ' · ' + m.notes : ''}`" placement="top">
        <ElTag size="small" :type="m.configured ? (m.enabled ? 'success' : 'info') : 'danger'" effect="plain">
          {{ m.id }}<span v-if="m.vision" class="ml-2px">👁</span>
        </ElTag>
      </ElTooltip>
    </div>

    <table class="hs-table">
      <thead>
        <tr>
          <th style="width: 150px">阶段</th>
          <th>主用 primary</th>
          <th>第二意见 reviewer</th>
          <th>仲裁 arbiter</th>
          <th style="width: 90px">effort</th>
          <th style="width: 120px">max_tokens</th>
          <th style="width: 60px"></th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="s in data?.stages ?? []" :key="s.stage" :class="{ 'is-changed': changed(s) }">
          <td>
            <div class="font-500">{{ s.label }}</div>
            <div class="text-11px text-#c0c4cc">{{ s.stage }}<span v-if="s.fallback.length"> · 兜底 {{ s.fallback.join(', ') }}</span></div>
          </td>
          <td v-for="role in (['primary', 'reviewer', 'arbiter'] as const)" :key="role">
            <ElSelect v-model="edits[s.stage][role]" size="small" :clearable="role !== 'primary'" placeholder="（无）" style="width: 100%">
              <ElOption v-for="m in models" :key="m.id" :value="m.id" :label="m.id" :disabled="!m.enabled || !m.configured">
                <div class="flex items-center justify-between gap-8px">
                  <span>{{ m.id }}</span>
                  <span v-if="score(s.stage, m.id)" class="text-11px text-#67c23a">{{ score(s.stage, m.id)!.avg.toFixed(2) }}</span>
                </div>
              </ElOption>
            </ElSelect>
            <div v-if="score(s.stage, edits[s.stage][role])" class="mt-2px text-11px text-#909399" :title="score(s.stage, edits[s.stage][role])!.suites">
              基线 {{ score(s.stage, edits[s.stage][role])!.avg.toFixed(2) }}（{{ score(s.stage, edits[s.stage][role])!.n }} 例）
            </div>
          </td>
          <td>
            <ElSelect v-model="edits[s.stage].effort" size="small" clearable placeholder="默认" style="width: 100%">
              <ElOption v-for="e in efforts" :key="e" :value="e" :label="e" />
            </ElSelect>
          </td>
          <td>
            <ElInputNumber v-model="edits[s.stage].max_tokens" size="small" :min="256" :max="131072" :step="1024" controls-position="right" style="width: 100%" />
          </td>
          <td>
            <ElButton v-if="changed(s)" size="small" text type="primary" @click="resetStage(s)">还原</ElButton>
          </td>
        </tr>
      </tbody>
    </table>

    <div v-if="data?.scores.length" class="mt-12px">
      <div class="mb-4px text-12px font-600 text-#606266">评测基线（最近所有批次平均）</div>
      <table class="hs-table">
        <thead><tr><th>suite</th><th>模型</th><th>平均分</th><th>通过 / 例数</th><th>最近</th></tr></thead>
        <tbody>
          <tr v-for="r in data.scores" :key="`${r.suite}-${r.model}`">
            <td>{{ r.suite }}</td>
            <td class="font-mono">{{ r.model }}</td>
            <td :class="r.avg_score >= 0.8 ? 'text-#67c23a' : r.avg_score >= 0.6 ? 'text-#e6a23c' : 'text-#f56c6c'">{{ r.avg_score.toFixed(3) }}</td>
            <td>{{ r.passed }} / {{ r.n }}</td>
            <td class="text-#909399">{{ r.last_at?.slice(0, 16) }}</td>
          </tr>
        </tbody>
      </table>
    </div>
    <div v-else class="mt-12px text-12px text-#c0c4cc">还没有评测分数。在服务器上跑 `php artisan hs:eval requirements|research|plan` 后这里会出现基线。</div>
  </div>
</template>

<style scoped>
.hs-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
.hs-table th,
.hs-table td {
  border-bottom: 1px solid #ebeef5;
  padding: 6px 6px;
  text-align: left;
  vertical-align: top;
}
.hs-table th {
  color: #909399;
  font-weight: 500;
}
.hs-table tr.is-changed td {
  background: #fdf6ec;
}
</style>
