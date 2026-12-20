<script setup lang="ts">
import { computed, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElRadioButton, ElRadioGroup, ElScrollbar } from 'element-plus';
import {
  type AiRewriteMode,
  type SectionInstance,
  extractWebsiteErrorMessage,
  websiteApi,
  websiteErrorCode,
} from '@/service/api/website';
import { quotePoints } from '@/service/api/points';
import { textChanges } from './schema-form/schema-utils';
import { rewriteInfoOnce } from './rewrite-points';

/**
 * 企业官网 S3：「AI 改写这个区块的文案」—— 调 S4 的改写接口（WEBSITE_PATHS.aiRewrite），只改文字不改结构；
 * 返回的新参数先给客户看「改了哪些字」，点「采用」才写回草稿（随后照常保存，服务端 H7 校验）。每次 2 AI 点（H2）。
 */
defineOptions({ name: 'WebsiteAiRewrite' });

const props = defineProps<{ pageKey: string; section: SectionInstance; disabled?: boolean }>();
const emit = defineEmits<{ apply: [props: Record<string, unknown>] }>();

const MODES: { value: AiRewriteMode; label: string }[] = [
  { value: 'professional', label: '更专业' },
  { value: 'concise', label: '更简洁' },
  { value: 'qualification', label: '突出资质' },
  { value: 'cases', label: '突出案例' },
  { value: 'custom', label: '自己说' },
];

const visible = ref(false);
const mode = ref<AiRewriteMode>('professional');
const instruction = ref('');
const loading = ref(false);
const error = ref('');
const result = ref<Record<string, unknown> | null>(null);
const pointsUsed = ref<number | null>(null);

const changes = computed(() => (result.value ? textChanges(props.section.props, result.value) : []));

/**
 * G2：统一点数模式（billing points/prices 的 mode=true）下按价目表显示：
 * 每次扣多少点取官网 AI 的 options.points.rewrite（site-service 点数模式下就是价目表 site_rewrite 的价），
 * 可用点数取 points/quote，和费用中心「点数」页同一个数。非点数模式什么都不变（仍写「每次消耗 2 AI 点」）。
 */
const pointsMode = ref(false);
const rewritePoints = ref<number | null>(null);
const available = ref<number | null>(null);
const fmtPts = (n: number) => Math.round(n).toLocaleString('zh-CN');
const tipText = computed(() => {
  if (!pointsMode.value || rewritePoints.value === null) return 'AI 只改文字，不改区块结构。每次消耗 2 AI 点。';
  return `AI 只改文字，不改区块结构。每次扣 ${fmtPts(rewritePoints.value)} 点（按价目表，没改成不扣）。`;
});
const balanceText = computed(() => {
  if (!pointsMode.value || rewritePoints.value === null || available.value === null) return '';
  if (available.value < 0) return `这次要 ${fmtPts(rewritePoints.value)} 点，点数不限`;
  return `这次要 ${fmtPts(rewritePoints.value)} 点，现在可用 ${fmtPts(available.value)} 点`;
});
async function loadPoints(withBalance: boolean): Promise<void> {
  const info = await rewriteInfoOnce();
  pointsMode.value = info.mode;
  rewritePoints.value = info.points;
  if (!info.mode || !withBalance) return;
  try {
    const q = await quotePoints('site_rewrite', 1);
    available.value = Number.isFinite(Number(q.available)) ? Number(q.available) : null;
    if (rewritePoints.value === null && Number.isFinite(Number(q.points))) rewritePoints.value = Number(q.points);
  } catch {
    available.value = null;
  }
}
loadPoints(false).catch(() => undefined);

function openDialog(): void {
  visible.value = true;
  result.value = null;
  error.value = '';
  if (pointsMode.value) loadPoints(true).catch(() => undefined);
}

async function run(): Promise<void> {
  if (mode.value === 'custom' && instruction.value.trim().length < 2) {
    error.value = '请说一下想怎么改（至少 2 个字）';
    return;
  }
  loading.value = true;
  error.value = '';
  result.value = null;
  try {
    const api = await websiteApi();
    const res = await api.aiRewrite({
      page: props.pageKey,
      section_id: props.section.id,
      type: props.section.type,
      variant: props.section.variant,
      props: JSON.parse(JSON.stringify(props.section.props)),
      mode: mode.value,
      instruction: mode.value === 'custom' ? instruction.value.trim().slice(0, 200) : undefined,
    });
    result.value = res.props && typeof res.props === 'object' ? res.props : null;
    pointsUsed.value = typeof res.points_used === 'number' ? res.points_used : null;
    if (!result.value) error.value = 'AI 没有返回可用的文案，请换个说法再试';
  } catch (e) {
    const code = websiteErrorCode(e);
    const quota = code === 'QUOTA_EXCEEDED' || code === 'AI_QUOTA_EXCEEDED' || code === 'INSUFFICIENT_POINTS' || code === 'INSUFFICIENT_BALANCE';
    if (quota && pointsMode.value) {
      await loadPoints(true).catch(() => undefined);
      const need = rewritePoints.value ?? 0;
      const have = Math.max(0, available.value ?? 0);
      error.value = `点数不够：这次要 ${fmtPts(need)} 点，现在可用 ${fmtPts(have)} 点，还差 ${fmtPts(Math.max(0, need - have))} 点。请到费用中心「点数」页买点数后再试，这次没有扣点。`;
    } else {
      error.value = quota ? 'AI 点数不足，请到套餐中心充值后再试' : extractWebsiteErrorMessage(e, 'AI 改写失败，请稍后再试');
    }
  } finally {
    loading.value = false;
  }
}

function apply(): void {
  if (!result.value) return;
  emit('apply', result.value);
  visible.value = false;
}

function short(s: string): string {
  const t = s.replace(/<[^>]*>/g, '').trim();
  return t.length > 160 ? `${t.slice(0, 160)}…` : t || '（空）';
}
</script>

<template>
  <div>
    <ElButton class="ai-btn w-full" :disabled="props.disabled" @click="openDialog">✦ AI 改写这个区块的文案</ElButton>
    <p class="ai-tip">{{ tipText }}</p>

    <ElDialog v-model="visible" title="AI 改写文案" width="620px" append-to-body :close-on-click-modal="!loading">
      <ElRadioGroup v-model="mode" :disabled="loading">
        <ElRadioButton v-for="m in MODES" :key="m.value" :value="m.value">{{ m.label }}</ElRadioButton>
      </ElRadioGroup>
      <ElInput
        v-if="mode === 'custom'"
        v-model="instruction"
        class="mt-10px"
        maxlength="200"
        show-word-limit
        placeholder="例如：语气更亲切，突出 24 小时响应"
        :disabled="loading"
      />
      <p v-if="balanceText" class="ai-sub mt-10px">{{ balanceText }}</p>
      <ElAlert v-if="error" class="mt-10px" type="error" :title="error" :closable="false" />
      <div v-if="result" class="mt-12px">
        <p class="ai-sub">改了 {{ changes.length }} 处文字{{ pointsUsed !== null ? `，消耗 ${pointsUsed} 点` : '' }}：</p>
        <ElScrollbar max-height="300px">
          <div v-for="c in changes" :key="c.path" class="ai-diff">
            <div class="ai-diff__before">{{ short(c.before) }}</div>
            <div class="ai-diff__after">{{ short(c.after) }}</div>
          </div>
          <p v-if="changes.length === 0" class="ai-sub">文字没有变化</p>
        </ElScrollbar>
      </div>
      <template #footer>
        <ElButton :disabled="loading" @click="visible = false">取消</ElButton>
        <ElButton v-if="!result" type="primary" :loading="loading" @click="run">开始改写</ElButton>
        <template v-else>
          <ElButton :loading="loading" @click="run">再改一版</ElButton>
          <ElButton type="primary" :disabled="changes.length === 0" @click="apply">采用</ElButton>
        </template>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
.ai-btn {
  border-color: #b9a6ff;
  color: #6b46ff;
  background: linear-gradient(90deg, #f5f1ff, #eef4ff);
}
.ai-tip {
  margin-top: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.ai-sub {
  font-size: 13px;
  color: var(--el-text-color-regular);
  margin-bottom: 6px;
}
.ai-diff {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  padding: 8px 10px;
  margin-bottom: 6px;
  font-size: 13px;
  line-height: 1.6;
}
.ai-diff__before {
  color: var(--el-text-color-secondary);
  text-decoration: line-through;
}
.ai-diff__after {
  color: var(--el-color-success-dark-2);
}
</style>
