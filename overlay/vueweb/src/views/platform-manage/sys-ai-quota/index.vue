<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElCheckbox,
  ElDialog,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTooltip,
} from 'element-plus';
import {
  type AiSettingChanges,
  type AiSettingDiff,
  type AiSettingItem,
  type AiSettingsListing,
  contentErrorDetails,
  contentErrorMessage,
  fetchAiSettings,
  previewAiSettings,
  saveAiSettings,
} from '@/service/api/ai-content';
import { type SettingDraft, collectChanges, formatSetting } from './components/quota-model';

/**
 * 平台管理 → AI 配置 → AI 额度与限流（平台后台第三波 Y4；A4 C7）。
 * 原来写在 ai-service .env 里的 AI_QUOTA_* / AI_RATE_* / AI_SSE_* 迁到平台库 ai_platform_settings：env 是默认值，
 * 这里改了就覆盖（最多 30 秒生效），「恢复默认」= 删掉库值回到 env。每项有上下限，影响全平台，按 L2：写原因 + 确认。
 */
defineOptions({ name: 'PlatformSysAiQuota' });

const listing = ref<AiSettingsListing | null>(null);
const loading = ref(false);
const error = ref('');
const drafts = reactive<Record<string, SettingDraft>>({});
const rowErrors = ref<Record<string, string>>({});

async function load() {
  loading.value = true;
  error.value = '';
  try {
    listing.value = await fetchAiSettings();
    for (const k of Object.keys(drafts)) delete drafts[k];
    for (const it of listing.value.items) drafts[it.key] = { draft: it.effective ?? undefined, reset: false };
    rowErrors.value = {};
  } catch (e) {
    error.value = contentErrorMessage(e, '加载失败');
  } finally {
    loading.value = false;
  }
}
onMounted(load);

const groups = computed(() =>
  (listing.value?.groups ?? []).map(g => ({ ...g, items: (listing.value?.items ?? []).filter(i => i.group === g.key) })),
);
const pending = computed(() => collectChanges(listing.value?.items ?? [], drafts));
const pendingCount = computed(() => Object.keys(pending.value.changes).length);

function rowChanged(it: AiSettingItem): boolean {
  return Object.prototype.hasOwnProperty.call(pending.value.changes, it.key);
}

function markReset(it: AiSettingItem) {
  drafts[it.key] = { draft: it.default ?? undefined, reset: true };
}

function onInput(it: AiSettingItem, v: number | undefined | null) {
  drafts[it.key] = { draft: v ?? undefined, reset: false };
}

function discard() {
  for (const it of listing.value?.items ?? []) drafts[it.key] = { draft: it.effective ?? undefined, reset: false };
  rowErrors.value = {};
}

// ---------- 确认弹窗（L2：原因 + 二次确认） ----------
const confirmOpen = ref(false);
const diff = ref<AiSettingDiff[]>([]);
const changes = ref<AiSettingChanges>({});
const reason = ref('');
const confirmed = ref(false);
const saving = ref(false);

async function openConfirm() {
  const { changes: c, errors } = pending.value;
  rowErrors.value = errors;
  if (Object.keys(errors).length) {
    ElMessage.error('有设置项不合法，请按提示修改');
    return;
  }
  if (!Object.keys(c).length) {
    ElMessage.info('没有改动');
    return;
  }
  try {
    const r = await previewAiSettings(c);
    diff.value = r.diff;
    changes.value = c;
    reason.value = '';
    confirmed.value = false;
    confirmOpen.value = true;
  } catch (e) {
    const d = contentErrorDetails(e);
    if (d && !Array.isArray(d)) rowErrors.value = d;
    ElMessage.error(contentErrorMessage(e, '校验失败'));
  }
}

async function submit() {
  if (!reason.value.trim() || !confirmed.value) return;
  saving.value = true;
  try {
    await saveAiSettings(changes.value, reason.value.trim());
    ElMessage.success(`已保存，最多 ${listing.value?.cache_ttl ?? 30} 秒内对全平台生效`);
    confirmOpen.value = false;
    await load();
  } catch (e) {
    const d = contentErrorDetails(e);
    if (d && !Array.isArray(d)) rowErrors.value = d;
    ElMessage.error(contentErrorMessage(e, '保存失败'));
  } finally {
    saving.value = false;
  }
}

function sourceText(s: 'env' | 'db') {
  return s === 'env' ? '默认（env）' : '平台设置';
}
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3 flex items-start justify-between gap-3">
      <div>
        <div class="text-16px font-600">AI 额度与限流</div>
        <div class="text-12px text-[var(--el-text-color-secondary)]">
          点数折算、起步余额、预占、频率限制、流式连接上限。默认值来自服务器 env；这里改了就以平台设置为准，最多
          {{ listing?.cache_ttl ?? 30 }} 秒内对全平台生效。「恢复默认」回到 env 值。修改影响所有企业，需写原因并确认（L2），记入审计。
        </div>
      </div>
      <div class="flex shrink-0 gap-2">
        <ElButton :disabled="!pendingCount" @click="discard">放弃修改</ElButton>
        <ElButton type="primary" :disabled="!pendingCount" @click="openConfirm">保存修改（{{ pendingCount }}）</ElButton>
      </div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <ElCard v-for="g in groups" :key="g.key" v-loading="loading" shadow="never" class="mb-3">
      <template #header>
        <span class="font-600">{{ g.label }}</span>
      </template>
      <ElTable :data="g.items" size="small" row-key="key">
        <ElTableColumn label="设置项" min-width="220">
          <template #default="{ row }">
            <div class="flex items-center gap-1">
              <span>{{ row.label }}</span>
              <ElTooltip :content="row.help" placement="top">
                <span class="cursor-help text-[var(--el-text-color-secondary)]">ⓘ</span>
              </ElTooltip>
            </div>
            <div class="text-11px text-[var(--el-text-color-secondary)] font-mono">{{ row.env }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="默认（env）" width="120">
          <template #default="{ row }">{{ formatSetting(row, row.default) }}</template>
        </ElTableColumn>
        <ElTableColumn label="允许范围" width="170">
          <template #default="{ row }">
            {{ row.min }} ~ {{ row.max }}<span v-if="row.allow_zero">，0 = 不限</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="生效值" width="220">
          <template #default="{ row }">
            <div class="flex items-center gap-1">
              <ElInputNumber
                :model-value="drafts[row.key]?.draft ?? undefined"
                size="small"
                controls-position="right"
                :step="row.type === 'int' ? 1 : 0.1"
                :precision="row.type === 'int' ? 0 : undefined"
                class="!w-140px"
                @update:model-value="(v: number | undefined | null) => onInput(row, v)"
              />
              <span v-if="row.unit" class="text-12px">{{ row.unit }}</span>
            </div>
            <div v-if="rowErrors[row.key]" class="text-11px text-[var(--el-color-danger)]">{{ rowErrors[row.key] }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="来源" width="150">
          <template #default="{ row }">
            <ElTag v-if="drafts[row.key]?.reset && row.overridden" size="small" type="warning">将恢复默认</ElTag>
            <ElTag v-else-if="rowChanged(row)" size="small" type="warning">待保存</ElTag>
            <ElTag v-else-if="row.overridden" size="small" type="success">平台设置</ElTag>
            <ElTag v-else size="small" type="info">默认</ElTag>
            <ElTooltip v-if="row.invalid_row" content="库里的值不合法，已忽略，按 env 默认生效" placement="top">
              <ElTag size="small" type="danger" class="ml-1">库值无效</ElTag>
            </ElTooltip>
          </template>
        </ElTableColumn>
        <ElTableColumn label="最近修改" min-width="200">
          <template #default="{ row }">
            <template v-if="row.updated_at">
              <div class="text-12px">{{ row.updated_by_name || row.updated_by || '—' }} · {{ row.updated_at.slice(0, 16).replace('T', ' ') }}</div>
              <div class="text-11px text-[var(--el-text-color-secondary)] truncate" :title="row.reason || ''">{{ row.reason }}</div>
            </template>
            <span v-else class="text-[var(--el-text-color-secondary)]">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="100" fixed="right">
          <template #default="{ row }">
            <ElButton v-if="row.overridden || row.invalid_row" link type="warning" size="small" @click="markReset(row)">恢复默认</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </ElCard>

    <ElCard v-if="listing?.readonly?.length" shadow="never">
      <template #header><span class="font-600">只读开关</span></template>
      <div v-for="r in listing.readonly" :key="r.key" class="mb-1 text-13px">
        {{ r.label }}：<ElTag size="small" :type="r.value ? 'success' : 'info'">{{ r.value ? '开' : '关' }}</ElTag>
        <span class="ml-2 text-12px text-[var(--el-text-color-secondary)]">{{ r.help }}</span>
      </div>
    </ElCard>

    <ElDialog v-model="confirmOpen" title="确认修改 AI 额度与限流" width="640px" :close-on-click-modal="false">
      <ElAlert type="warning" :closable="false" class="mb-3" title="这些设置对所有企业生效（L2）：请核对改动、写明原因并确认。" />
      <ElTable :data="diff" size="small" class="mb-3">
        <ElTableColumn label="设置项" prop="label" min-width="180" />
        <ElTableColumn label="改前" width="150">
          <template #default="{ row }">{{ row.before }}<span class="text-11px text-[var(--el-text-color-secondary)]">（{{ sourceText(row.before_source) }}）</span></template>
        </ElTableColumn>
        <ElTableColumn label="改后" width="150">
          <template #default="{ row }">
            <b>{{ row.after }}</b><span class="text-11px text-[var(--el-text-color-secondary)]">（{{ sourceText(row.after_source) }}）</span>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElInput v-model="reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="修改原因（必填，记入审计日志）" />
      <ElCheckbox v-model="confirmed" class="mt-2">我已核对，确认对全平台生效</ElCheckbox>
      <template #footer>
        <ElButton @click="confirmOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" :disabled="!reason.trim() || !confirmed" @click="submit">确认修改</ElButton>
      </template>
    </ElDialog>
  </div>
</template>
