<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDescriptions,
  ElDescriptionsItem,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { AdminReviewPanel, ReviewDiff, SubmitReviewDialog } from '@/components/admin-review';
import {
  type PromptEffective,
  type PromptSlotDetail,
  type PromptSlotSummary,
  type PromptVersion,
  type PromptVersionInput,
  contentErrorMessage,
  createPromptVersion,
  deletePromptVersion,
  fetchPromptEffective,
  fetchPromptSlot,
  fetchPromptSlots,
  promptReviewApi,
  publishPromptVersion,
  rollbackPrompt,
  updatePromptVersion,
} from '@/service/api/ai-content';
import PromptEditorDialog from './components/prompt-editor-dialog.vue';
import PromptTrialPanel from './components/prompt-trial-panel.vue';
import { compareItems, compareSides, effectiveText, parseCompanyIds, versionStatusMeta } from './components/prompt-view';

/**
 * 平台管理 → 系统设置 → AI 提示词库（平台后台第二波 X4；A4 §2.5 C3）。
 * 按阶段列出内置版与库版本；草稿可改可试跑；「设为生效」走双审（另一位平台管理员复核）；可按企业名单灰度；一键回滚到内置版。
 * 生效后下一次生成起作用（PromptLibrary 每次构建都读库，没有缓存）。
 */
defineOptions({ name: 'PlatformSysAiPrompts' });

const slots = ref<PromptSlotSummary[]>([]);
const active = ref<string>('clarify');
const detail = ref<PromptSlotDetail | null>(null);
const loading = ref(false);
const error = ref('');
const tab = ref<'versions' | 'builtin' | 'compare' | 'trial' | 'effective'>('versions');
const panel = ref<InstanceType<typeof AdminReviewPanel> | null>(null);

async function loadSlots() {
  try {
    slots.value = await fetchPromptSlots();
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  }
}

async function loadDetail() {
  loading.value = true;
  error.value = '';
  try {
    detail.value = await fetchPromptSlot(active.value);
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function reloadAll() {
  await Promise.all([loadSlots(), loadDetail()]);
}

watch(active, () => {
  tab.value = 'versions';
  loadDetail();
});
onMounted(reloadAll);

// ---------- 编辑 ----------
const editorOpen = ref(false);
const editing = ref<PromptVersion | null>(null);
const seed = ref<{ name: string; system: string; user: string; json_schema: Record<string, unknown> | null; model: string | null; use_reasoner: boolean } | null>(null);
const saving = ref(false);

function newFromBuiltin() {
  if (!detail.value) return;
  editing.value = null;
  seed.value = { name: '基于内置版', system: detail.value.builtin.system, user: '', json_schema: null, model: null, use_reasoner: false };
  editorOpen.value = true;
}

function copyVersion(v: PromptVersion) {
  editing.value = null;
  seed.value = { name: `${v.name}（副本）`.slice(0, 128), system: v.system_prompt, user: v.user_prompt_tpl ?? '', json_schema: v.json_schema, model: v.model, use_reasoner: v.use_reasoner };
  editorOpen.value = true;
}

function editVersion(v: PromptVersion) {
  editing.value = v;
  seed.value = null;
  editorOpen.value = true;
}

async function saveVersion(input: PromptVersionInput) {
  if (!detail.value) return;
  saving.value = true;
  try {
    if (editing.value) await updatePromptVersion(detail.value.slot, editing.value.id, input);
    else await createPromptVersion(detail.value.slot, input);
    ElMessage.success('草稿已保存（还没生效）');
    editorOpen.value = false;
    await reloadAll();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

async function removeVersion(v: PromptVersion) {
  if (!detail.value) return;
  try {
    await ElMessageBox.confirm(`删除草稿 v${v.version}「${v.name}」？`, '删除草稿', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await deletePromptVersion(detail.value.slot, v.id);
    ElMessage.success('已删除');
    await reloadAll();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '删除失败'));
  }
}

// ---------- 设为生效（双审） ----------
const publishOpen = ref(false);
const publishing = ref(false);
const publishTarget = ref<PromptVersion | null>(null);
const scope = ref<'full' | 'gray'>('full');
const grayText = ref('');

function openPublish(v: PromptVersion) {
  publishTarget.value = v;
  scope.value = v.status === 'gray' ? 'full' : 'gray';
  grayText.value = '';
  publishOpen.value = true;
}

const publishEffect = computed(() =>
  scope.value === 'full'
    ? '通过后对所有企业生效（下一次生成起），原全量版本与灰度版本停用。'
    : '通过后只对名单内企业生效，其余企业不变；原灰度版本停用。',
);

async function submitPublish(note: string) {
  if (!detail.value || !publishTarget.value) return;
  let ids: number[] | null = null;
  if (scope.value === 'gray') {
    const parsed = parseCompanyIds(grayText.value);
    if (parsed.error) {
      ElMessage.error(parsed.error);
      return;
    }
    ids = parsed.ids;
  }
  publishing.value = true;
  try {
    await publishPromptVersion(detail.value.slot, publishTarget.value.id, ids, note);
    ElMessage.success('已提交，等待另一位平台管理员复核');
    publishOpen.value = false;
    await reloadAll();
    panel.value?.reload();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '提交失败'));
  } finally {
    publishing.value = false;
  }
}

// ---------- 回滚 ----------
async function rollback(scopeKind: 'all' | 'gray') {
  if (!detail.value) return;
  const title = scopeKind === 'all' ? '回滚到内置版' : '停止灰度';
  const text =
    scopeKind === 'all'
      ? `「${detail.value.label}」的库版本全部停用，所有企业立即改用代码内置版。请写明原因：`
      : `只停用灰度版本，名单内企业立即回到全量版本（没有全量版本就是内置版）。请写明原因：`;
  let reason = '';
  try {
    const r = await ElMessageBox.prompt(text, title, {
      type: 'warning',
      confirmButtonText: title,
      cancelButtonText: '取消',
      inputValidator: (v: string) => (v && v.trim() ? true : '请填写原因'),
    });
    reason = r.value.trim();
  } catch {
    return;
  }
  try {
    const r = await rollbackPrompt(detail.value.slot, scopeKind, reason);
    ElMessage.success(`已停用 v${r.deactivated_versions.join('、v')}`);
    await reloadAll();
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '回滚失败'));
  }
}

// ---------- 对比 ----------
const sides = computed(() => (detail.value ? compareSides(detail.value) : []));
const leftKey = ref('builtin');
const rightKey = ref('builtin');
watch(sides, list => {
  if (!list.find(s => s.key === leftKey.value)) leftKey.value = 'builtin';
  const latest = list[1];
  if (!list.find(s => s.key === rightKey.value) || rightKey.value === 'builtin') rightKey.value = latest?.key ?? 'builtin';
});
const compare = computed(() => {
  const a = sides.value.find(s => s.key === leftKey.value);
  const b = sides.value.find(s => s.key === rightKey.value);
  return a && b ? compareItems(a, b) : [];
});

// ---------- 试跑 ----------
const trialVersion = ref<number | null>(null);
function openTrial(v: PromptVersion | null) {
  trialVersion.value = v?.id ?? null;
  tab.value = 'trial';
}

// ---------- 灰度命中预览 ----------
const probeCompany = ref('');
const probe = ref<PromptEffective | null>(null);
async function runProbe() {
  if (!detail.value) return;
  const id = Number(probeCompany.value);
  if (!Number.isInteger(id) || id <= 0) {
    ElMessage.error('请输入企业 ID');
    return;
  }
  try {
    probe.value = await fetchPromptEffective(detail.value.slot, id);
  } catch (e) {
    ElMessage.error(contentErrorMessage(e, '查询失败'));
  }
}

function slotPending(s: PromptSlotSummary) {
  return s.pending_change !== null;
}
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">AI 提示词库</div>
      <div class="text-12px text-[var(--el-text-color-secondary)] leading-relaxed">
        AI 生成系统各阶段的提示词。代码里有内置版；库版本经「设为生效 → 另一位平台管理员复核」后生效，可以先按企业名单灰度；出问题一键回滚到内置版。
        生效后下一次生成起作用。
      </div>
    </div>

    <ElCard shadow="never" class="mb-3">
      <AdminReviewPanel ref="panel" :api="promptReviewApi" title="待复核的生效申请" @changed="reloadAll" />
    </ElCard>

    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <div class="flex gap-3">
      <div class="w-260px flex-shrink-0">
        <div
          v-for="s in slots"
          :key="s.slot"
          class="slot-item"
          :class="{ 'slot-item--active': s.slot === active }"
          @click="active = s.slot"
        >
          <div class="flex items-center gap-1">
            <span class="font-500">{{ s.label }}</span>
            <ElTag v-if="slotPending(s)" type="warning" size="small">待复核</ElTag>
          </div>
          <div class="text-12px text-[var(--el-text-color-secondary)]">{{ effectiveText(s) }} · {{ s.versions_count }} 个库版本</div>
        </div>
      </div>

      <ElCard v-loading="loading" shadow="never" class="flex-1 min-w-0">
        <template v-if="detail">
          <div class="flex items-center gap-2 mb-2">
            <span class="text-15px font-600">{{ detail.label }}</span>
            <span class="text-12px text-[var(--el-text-color-secondary)]">{{ detail.description }}</span>
            <span class="ml-auto" />
            <ElButton size="small" :disabled="!detail.effective.gray" @click="rollback('gray')">停止灰度</ElButton>
            <ElButton size="small" type="danger" plain :disabled="!detail.effective.full && !detail.effective.gray" @click="rollback('all')">
              回滚到内置版
            </ElButton>
          </div>
          <ElDescriptions :column="2" size="small" border class="mb-3">
            <ElDescriptionsItem label="全量生效">
              {{ detail.effective.full ? `v${detail.effective.full.version} ${detail.effective.full.name}` : '内置版' }}
            </ElDescriptionsItem>
            <ElDescriptionsItem label="灰度">
              <template v-if="detail.effective.gray">
                v{{ detail.effective.gray.version }} {{ detail.effective.gray.name }} ·
                {{ detail.effective.gray.company_ids?.length }} 家企业（{{ detail.effective.gray.company_ids?.join('、') }}）
              </template>
              <template v-else>无</template>
            </ElDescriptionsItem>
          </ElDescriptions>
          <ElAlert v-if="detail.note" type="warning" :closable="false" :title="detail.note" class="mb-2" />

          <ElTabs v-model="tab">
            <ElTabPane label="库版本" name="versions">
              <div class="mb-2 flex gap-2">
                <ElButton size="small" type="primary" @click="newFromBuiltin">从内置版新建草稿</ElButton>
              </div>
              <ElTable :data="detail.versions" size="small" empty-text="还没有库版本：当前所有企业都用内置版">
                <ElTableColumn label="版本" width="70">
                  <template #default="{ row }">v{{ row.version }}</template>
                </ElTableColumn>
                <ElTableColumn label="名称" min-width="180" prop="name" show-overflow-tooltip />
                <ElTableColumn label="状态" width="140">
                  <template #default="{ row }">
                    <ElTag :type="versionStatusMeta(row.status).type" size="small">{{ versionStatusMeta(row.status).label }}</ElTag>
                    <ElTag v-if="row.pending" type="warning" size="small" class="ml-1">待复核</ElTag>
                  </template>
                </ElTableColumn>
                <ElTableColumn label="灰度企业" width="140" show-overflow-tooltip>
                  <template #default="{ row }">{{ row.company_ids ? row.company_ids.join('、') : '—' }}</template>
                </ElTableColumn>
                <ElTableColumn label="模型" width="120">
                  <template #default="{ row }">{{ row.model || '默认' }}{{ row.use_reasoner ? ' · 推理' : '' }}</template>
                </ElTableColumn>
                <ElTableColumn label="更新" width="150">
                  <template #default="{ row }">{{ (row.updated_at || '').slice(0, 16).replace('T', ' ') }}</template>
                </ElTableColumn>
                <ElTableColumn label="" width="300" fixed="right">
                  <template #default="{ row }">
                    <ElButton v-if="row.editable" link type="primary" size="small" @click="editVersion(row)">编辑</ElButton>
                    <ElButton link type="primary" size="small" @click="copyVersion(row)">复制为新版本</ElButton>
                    <ElButton link type="primary" size="small" @click="openTrial(row)">试跑</ElButton>
                    <ElButton
                      link
                      type="success"
                      size="small"
                      :disabled="row.pending || detail.pending_change !== null"
                      @click="openPublish(row)"
                    >
                      设为生效
                    </ElButton>
                    <ElButton v-if="row.deletable" link type="danger" size="small" @click="removeVersion(row)">删除</ElButton>
                  </template>
                </ElTableColumn>
              </ElTable>
            </ElTabPane>

            <ElTabPane label="内置版" name="builtin">
              <ElAlert v-if="detail.builtin.error" type="warning" :closable="false" :title="detail.builtin.error" class="mb-2" />
              <div class="text-12px text-[var(--el-text-color-secondary)] mb-1">
                代码里的默认提示词（{{ '{' + '{key}' + '}' }} 是生成时填入的内容）。参数：{{ JSON.stringify(detail.builtin.options) }}
              </div>
              <div class="font-500 mb-1">系统提示词</div>
              <pre class="prompt-pre">{{ detail.builtin.system }}</pre>
              <div class="font-500 mb-1 mt-2">user 消息</div>
              <pre class="prompt-pre">{{ detail.builtin.user }}</pre>
              <ElButton size="small" type="primary" class="mt-2" @click="newFromBuiltin">复制为新草稿</ElButton>
            </ElTabPane>

            <ElTabPane label="版本对比" name="compare">
              <div class="flex items-center gap-2 mb-2">
                <ElSelect v-model="leftKey" class="w-300px">
                  <ElOption v-for="s in sides" :key="s.key" :value="s.key" :label="s.label" />
                </ElSelect>
                <span>→</span>
                <ElSelect v-model="rightKey" class="w-300px">
                  <ElOption v-for="s in sides" :key="s.key" :value="s.key" :label="s.label" />
                </ElSelect>
              </div>
              <ReviewDiff :items="compare" :max-lines="200" />
              <ElEmpty v-if="!compare.length" description="两边完全相同" :image-size="60" />
            </ElTabPane>

            <ElTabPane label="试跑" name="trial">
              <PromptTrialPanel :detail="detail" :initial-version-id="trialVersion" />
            </ElTabPane>

            <ElTabPane label="灰度命中" name="effective">
              <div class="flex items-center gap-2">
                <ElInput v-model="probeCompany" class="w-200px" placeholder="企业 ID" @keyup.enter="runProbe" />
                <ElButton type="primary" @click="runProbe">查这家企业用哪个版本</ElButton>
              </div>
              <div v-if="probe" class="mt-2 text-13px">
                <template v-if="probe.source === 'builtin'">内置版</template>
                <template v-else>库版本 v{{ probe.version }}（{{ probe.gray_hit ? '命中灰度名单' : '全量版本' }}）</template>
              </div>
            </ElTabPane>
          </ElTabs>
        </template>
      </ElCard>
    </div>

    <PromptEditorDialog
      v-model="editorOpen"
      :version="editing"
      :seed="seed"
      :builtin="detail?.builtin ?? null"
      :placeholders="detail?.placeholders ?? []"
      :note="detail?.note ?? null"
      :saving="saving"
      @submit="saveVersion"
    />

    <SubmitReviewDialog
      v-model="publishOpen"
      :title="publishTarget ? `设为生效：v${publishTarget.version} ${publishTarget.name}` : '设为生效'"
      :effect="publishEffect"
      :loading="publishing"
      @submit="submitPublish"
    >
      <div class="mb-2">
        <ElRadioGroup v-model="scope" size="small">
          <ElRadioButton value="gray">按企业名单灰度</ElRadioButton>
          <ElRadioButton value="full">全量（所有企业）</ElRadioButton>
        </ElRadioGroup>
      </div>
      <ElInput
        v-if="scope === 'gray'"
        v-model="grayText"
        type="textarea"
        :rows="2"
        placeholder="企业 ID，逗号或换行分隔，最多 200 家"
      />
    </SubmitReviewDialog>
  </div>
</template>

<style scoped>
.slot-item {
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  margin-bottom: 6px;
  cursor: pointer;
}
.slot-item--active {
  border-color: var(--el-color-primary);
  background: var(--el-color-primary-light-9);
}
.prompt-pre {
  max-height: 420px;
  overflow: auto;
  background: var(--el-fill-color-lighter);
  padding: 8px;
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
