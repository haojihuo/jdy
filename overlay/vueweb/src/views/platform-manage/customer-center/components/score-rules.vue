<script setup lang="ts">
import { computed, onMounted, ref, shallowRef } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElInputNumber,
  ElMessage,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { ArrowLeft, Refresh } from '@element-plus/icons-vue';
import { AdminReviewPanel, SubmitReviewDialog, createReviewApi } from '@/components/admin-review';
import {
  SCORE_RULES_BASE,
  fetchRuleVersion,
  fetchScoreRules,
  previewRules,
  submitRuleChange,
  writeErrorMessage,
} from '@/service/api/customer-center';
import { DASH, DIST_LABELS, RULE_SOURCE, changedRules, flattenRules, formatTime, groupRuleSchema } from '../customer-center-utils';

/**
 * 画像评分规则（X3：契约 23 C6 + E2；A2 §3.3 口径）。入口：客户中心列表页头「评分规则」（?view=score-rules）。
 *   · 生效规则按组展示，可改参数 → 「试算」看新旧分布对比（不写库）→ 「提交复核」生成变更单；
 *   · 变更单由另一位平台管理员在上方「待复核」里通过 / 拒绝（通用双审组件，X4），通过即生效为新版本并立即重算全部客户；
 *   · 历史版本可查看与上一版的差异，可提交「回滚到此版本」（同样要复核）。
 */
defineOptions({ name: 'CustomerCenterScoreRules' });

const emit = defineEmits<{ back: [] }>();

const reviewApi = createReviewApi(SCORE_RULES_BASE);
const panel = ref<{ reload: () => Promise<void> | void } | null>(null);

const idx = shallowRef<Api.CustomerCenter.ScoreRulesIndex | null>(null);
const loading = ref(false);
const loadError = ref<string | null>(null);
const activeFlat = ref<Record<string, number | null>>({});
const draft = ref<Record<string, number | null>>({});
const pendingCount = ref(0);

const groups = computed(() => groupRuleSchema(idx.value?.schema ?? []));
const changed = computed(() => changedRules(activeFlat.value, draft.value));
const changedKeys = computed(() => Object.entries(changed.value).flatMap(([g, o]) => Object.keys(o).map((k) => `${g}.${k}`)));

async function load() {
  loading.value = true;
  try {
    const d = await fetchScoreRules();
    idx.value = d;
    activeFlat.value = flattenRules(d.active.config);
    draft.value = { ...activeFlat.value };
    loadError.value = null;
  } catch (e) {
    loadError.value = writeErrorMessage(e, '评分规则加载失败');
  } finally {
    loading.value = false;
  }
}

function reset() {
  draft.value = { ...activeFlat.value };
  preview.value = null;
}

function precision(s: Api.CustomerCenter.RuleSchemaItem): number {
  if (s.type === 'int') return 0;
  const step = String(s.step);
  return step.includes('.') ? step.split('.')[1].length : 0;
}

// ---------------- 试算 ----------------
const preview = shallowRef<Api.CustomerCenter.RulePreviewResult | null>(null);
const previewing = ref(false);

async function runPreview() {
  previewing.value = true;
  try {
    preview.value = await previewRules(changed.value);
  } catch (e) {
    preview.value = null;
    ElMessage.error(writeErrorMessage(e, '试算失败'));
  } finally {
    previewing.value = false;
  }
}

const distRows = computed(() => {
  const p = preview.value?.preview;
  if (!p) return [];
  return (Object.keys(DIST_LABELS) as (keyof typeof DIST_LABELS)[]).map((k) => ({
    key: k,
    title: DIST_LABELS[k].title,
    cells: DIST_LABELS[k].keys.map(([v, text]) => ({ text, before: p.before[k]?.[v] ?? 0, after: p.after[k]?.[v] ?? 0 })),
  }));
});

// ---------------- 提交 / 回滚 ----------------
const submitOpen = ref(false);
const submitting = ref(false);
const rollbackTo = ref<number | null>(null);

const submitTitle = computed(() => (rollbackTo.value ? `提交复核：回滚到 v${rollbackTo.value}` : `提交复核：改 ${changedKeys.value.length} 项评分参数`));
const SUBMIT_EFFECT = '另一位平台管理员复核通过后立即生效为新版本，并按新规则重算全部客户（列表、详情、当天趋势点）；复核前旧规则照常生效。';

function openSubmit(version: number | null) {
  rollbackTo.value = version;
  submitOpen.value = true;
}

async function doSubmit(note: string) {
  if (!idx.value) return;
  submitting.value = true;
  try {
    await submitRuleChange(
      rollbackTo.value
        ? { base_version: idx.value.active.version, reason: note, rollback_to: rollbackTo.value }
        : { base_version: idx.value.active.version, reason: note, config: changed.value },
    );
    ElMessage.success('已提交，等另一位平台管理员复核');
    submitOpen.value = false;
    await panel.value?.reload();
    await load();
    preview.value = null;
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '提交失败'));
  } finally {
    submitting.value = false;
  }
}

// ---------------- 版本详情 ----------------
const versionOpen = ref(false);
const versionDetail = shallowRef<Api.CustomerCenter.RuleVersion | null>(null);

async function showVersion(v: number) {
  try {
    versionDetail.value = await fetchRuleVersion(v);
    versionOpen.value = true;
  } catch (e) {
    ElMessage.error(writeErrorMessage(e, '版本加载失败'));
  }
}

function onReviewChanged() {
  void load();
}

onMounted(() => {
  void load();
});
</script>

<template>
  <ElCard class="card-wrapper cc-rules" shadow="never">
    <div class="cc-page-head">
      <div class="flex items-start gap-10px">
        <ElButton :icon="ArrowLeft" circle class="cc-back" title="返回客户列表" @click="emit('back')" />
        <div>
          <h1 class="cc-page-title">
            画像评分规则
            <ElTag v-if="idx" size="small" type="success" class="ml-6px">生效 v{{ idx.active.version }}</ElTag>
          </h1>
          <p class="cc-page-subtitle">
            健康分 = 五个子分加权（活跃 A / 使用深度 U / 搭建 B / 付费 P / 体验 E），以及活跃度、流失风险、付费潜力的判定阈值。改动要另一位平台管理员复核后才生效。
          </p>
        </div>
      </div>
      <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
    </div>

    <ElAlert v-if="loadError" type="error" :title="loadError" show-icon :closable="false" class="mb-12px" />

    <AdminReviewPanel
      ref="panel"
      :api="reviewApi"
      title="待复核的规则变更"
      empty-text="没有待复核的规则变更"
      class="mb-16px"
      @changed="onReviewChanged"
      @loaded="(n: number) => (pendingCount = n)"
    />

    <template v-if="idx">
      <div class="cc-section-title">
        生效规则 v{{ idx.active.version }}「{{ idx.active.name }}」
        <span class="cc-muted font-400">· 生效于 {{ formatTime(idx.active.activated_at) }} · 当前快照 {{ idx.snapshot_companies }} 家</span>
      </div>
      <ElAlert
        v-if="pendingCount > 0"
        type="warning"
        show-icon
        :closable="false"
        class="mb-10px"
        title="已有一张待复核的变更单：先复核、拒绝或撤回它，才能再提交新的。"
      />
      <div class="cc-rule-groups">
        <div v-for="g in groups" :key="g.group" class="cc-rule-group">
          <div class="cc-rule-group__title">{{ g.group }}</div>
          <div v-for="s in g.items" :key="s.key" class="cc-rule-item" :class="{ 'is-changed': changedKeys.includes(s.key) }">
            <ElTooltip :content="s.hint || s.key" placement="top" :disabled="!s.hint">
              <span class="cc-rule-item__label">{{ s.label }}</span>
            </ElTooltip>
            <ElInputNumber
              v-model="draft[s.key]"
              size="small"
              :min="s.min"
              :max="s.max"
              :step="s.step"
              :precision="precision(s)"
              controls-position="right"
              class="cc-rule-item__input"
            />
            <span v-if="changedKeys.includes(s.key)" class="cc-muted">原 {{ activeFlat[s.key] ?? DASH }}</span>
          </div>
        </div>
      </div>
      <div class="cc-rule-actions">
        <span class="cc-muted">已改 {{ changedKeys.length }} 项</span>
        <ElButton :disabled="!changedKeys.length" @click="reset">还原</ElButton>
        <ElButton :loading="previewing" :disabled="!changedKeys.length" @click="runPreview">试算</ElButton>
        <ElButton type="primary" :disabled="!changedKeys.length || pendingCount > 0" @click="openSubmit(null)">提交复核</ElButton>
      </div>

      <div v-if="preview" class="cc-rule-preview">
        <div class="cc-section-title">试算结果（不写库，按当前快照重算）</div>
        <ElTable :data="preview.items" size="small" border class="mb-10px">
          <ElTableColumn label="参数" prop="label" min-width="160">
            <template #default="{ row }">{{ row.group ? `${row.group} · ` : '' }}{{ row.label }}</template>
          </ElTableColumn>
          <ElTableColumn label="原值" prop="before" width="100" />
          <ElTableColumn label="新值" prop="after" width="100" />
        </ElTable>
        <template v-if="preview.preview">
          <div class="cc-muted mb-6px">
            参与统计 {{ preview.preview.total }} 家，结果变化 {{ preview.preview.changed }} 家；平均健康分
            {{ preview.preview.before.health_avg ?? DASH }} → {{ preview.preview.after.health_avg ?? DASH }}
          </div>
          <div class="cc-rule-dist">
            <div v-for="r in distRows" :key="r.key" class="cc-rule-dist__row">
              <span class="cc-rule-dist__title">{{ r.title }}</span>
              <span v-for="c in r.cells" :key="c.text" class="cc-rule-dist__cell" :class="{ 'is-diff': c.before !== c.after }">
                {{ c.text }} {{ c.before }} → {{ c.after }}
              </span>
            </div>
          </div>
          <ElTable v-if="preview.preview.samples?.length" :data="preview.preview.samples" size="small" border max-height="260" class="mt-10px">
            <ElTableColumn label="客户" min-width="160">
              <template #default="{ row }">{{ row.name || `客户 ${row.company_id}` }}</template>
            </ElTableColumn>
            <ElTableColumn label="健康分" width="120">
              <template #default="{ row }">{{ row.before.health_score ?? DASH }} → {{ row.after.health_score ?? DASH }}</template>
            </ElTableColumn>
            <ElTableColumn label="风险" width="110">
              <template #default="{ row }">{{ row.before.risk ?? DASH }} → {{ row.after.risk ?? DASH }}</template>
            </ElTableColumn>
            <ElTableColumn label="活跃度" width="130">
              <template #default="{ row }">{{ row.before.activity ?? DASH }} → {{ row.after.activity ?? DASH }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
        <div v-else class="cc-muted">客户数超过 {{ idx.rescore_limit }} 家，不做试算分布（通过后仍会重算）</div>
      </div>

      <div class="cc-section-title mt-16px">版本记录</div>
      <ElTable :data="idx.versions" size="small" border>
        <ElTableColumn label="版本" width="80">
          <template #default="{ row }">v{{ row.version }}</template>
        </ElTableColumn>
        <ElTableColumn label="名称" prop="name" min-width="160" />
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="row.status === 'active' ? 'success' : 'info'">{{ row.status === 'active' ? '生效中' : '已停用' }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="80">
          <template #default="{ row }">{{ RULE_SOURCE[row.source] ?? row.source }}</template>
        </ElTableColumn>
        <ElTableColumn label="提交 / 复核人" width="130">
          <template #default="{ row }">{{ row.created_by || DASH }} / {{ row.approved_by || DASH }}</template>
        </ElTableColumn>
        <ElTableColumn label="生效时间" width="170">
          <template #default="{ row }">{{ formatTime(row.activated_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="说明" prop="note" min-width="160" show-overflow-tooltip />
        <ElTableColumn label="操作" width="170" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="showVersion(row.version)">差异</ElButton>
            <ElButton v-if="row.status !== 'active'" link type="warning" :disabled="pendingCount > 0" @click="openSubmit(row.version)">回滚到此版本</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>

    <SubmitReviewDialog v-model="submitOpen" :title="submitTitle" :effect="SUBMIT_EFFECT" :loading="submitting" @submit="doSubmit" />

    <ElDialog v-model="versionOpen" :title="versionDetail ? `v${versionDetail.version} 与上一版的差异` : '版本差异'" width="560px" append-to-body>
      <template v-if="versionDetail">
        <ElTable v-if="versionDetail.diff_from_previous?.length" :data="versionDetail.diff_from_previous" size="small" border>
          <ElTableColumn label="参数" min-width="180">
            <template #default="{ row }">{{ row.group ? `${row.group} · ` : '' }}{{ row.label }}</template>
          </ElTableColumn>
          <ElTableColumn label="上一版" prop="before" width="100" />
          <ElTableColumn label="本版" prop="after" width="100" />
        </ElTable>
        <div v-else class="cc-muted">这是第一个版本（或与上一版相同）</div>
      </template>
    </ElDialog>
  </ElCard>
</template>

<style scoped lang="scss">
.cc-rule-groups {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: 12px;
}

.cc-rule-group {
  padding: 10px 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}

.cc-rule-group__title {
  margin-bottom: 8px;
  font-weight: 600;
}

.cc-rule-item {
  display: grid;
  grid-template-columns: 1fr 130px 64px;
  align-items: center;
  gap: 8px;
  padding: 3px 0;
  font-size: 13px;
}

.cc-rule-item.is-changed .cc-rule-item__label {
  color: var(--el-color-warning);
  font-weight: 600;
}

.cc-rule-item__input {
  width: 130px;
}

.cc-rule-actions {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
  margin: 12px 0;
}

.cc-rule-dist__row {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  padding: 4px 0;
  font-size: 13px;
}

.cc-rule-dist__title {
  width: 70px;
  font-weight: 600;
}

.cc-rule-dist__cell.is-diff {
  color: var(--el-color-warning);
  font-weight: 600;
}
</style>
