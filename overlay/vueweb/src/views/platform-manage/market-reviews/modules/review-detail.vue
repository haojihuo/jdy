<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElImage,
  ElInput,
  ElOption,
  ElProgress,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { formatDateTime } from '@/components/billing/billing-format';
import {
  PRODUCT_TYPES,
  PriceCheckPanel,
  ReviewStages,
  SOURCE_TYPES,
  ScanReport,
  SellerFeatureOff,
  SellerStatusTag,
  VERSION_STATUS,
  featureName,
  handleSellerError,
  hintOf,
  isFeatureOff,
  labelOf,
  refLabel,
  resolveSellerError,
} from '@/components/market-seller';
import SiteReviewPanel from '../site-items/site-review-panel.vue'; // Q1：官网素材预览
import { isSiteItem } from '@/views/app-market/site-items/api';
import {
  approveReviewTask,
  rerunReviewTask,
  retrySignReviewTask,
  fetchReviewTask,
  rejectReviewTask,
} from '@/service/api/market-admin';

/**
 * 审核详情（M2 §2.4、契约 §7.3）：审核进度、机审报告、试装 / 冒烟、相似商品、定价校验、作品同意记录，
 * 底部操作：通过 / 驳回（标准原因 + 定位到机审条目）。
 * 「与上一版差异」「转复核」后端还没有，先不显示（契约 product/61 §12）。
 *
 * 「进审核沙箱」按钮本轮不渲染：它依赖委托身份 target_kind=review（users-service 归委托第二批 W 包），
 * 契约 §0.2 开关 MARKET_REVIEW_ENTER_SANDBOX 默认关、总控要求本轮隐藏；委托第二批完成后另派小包补回。
 */
defineOptions({ name: 'MarketReviewDetail' });

const props = defineProps<{ taskId: number | null }>();
const emit = defineEmits<{ done: []; stale: [] }>();

const loading = ref(false);
const task = ref<Api.MarketAdmin.ReviewTask | null>(null);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const tab = ref('machine');


async function load() {
  if (!props.taskId) return;
  loading.value = true;
  off.value = { off: false };
  try {
    task.value = await fetchReviewTask(props.taskId);
  } catch (e) {
    const f = isFeatureOff(e);
    if (f.off) off.value = f;
    else handleSellerError(e, '加载审核详情失败');
    task.value = null;
  } finally {
    loading.value = false;
  }
}

watch(() => props.taskId, load, { immediate: true });

/** 机审报告扁平成条目，给「驳回 → 定位」多选 */
const machineIssues = computed<Api.MarketPartner.ScanIssue[]>(() => {
  const r = task.value?.machine_report;
  if (!r) return [];
  if (Array.isArray(r)) return r;
  return Object.values(r).flatMap((v) => (Array.isArray(v) ? v : []));
});

const smoke = computed(() => (task.value?.smoke ?? null) as Record<string, any> | null);
const smokeSteps = computed<any[]>(() => (Array.isArray(smoke.value?.steps) ? smoke.value!.steps : []));
const smokeShots = computed<string[]>(() =>
  (Array.isArray(smoke.value?.screenshots) ? smoke.value!.screenshots : []).map((s: any) => (typeof s === 'string' ? s : s?.url)).filter(Boolean),
);

const similar = computed(() => [...(task.value?.similar ?? [])].sort((a, b) => b.score - a.score));
function simLevel(score: number) {
  // G8 阈值（总控定）：≥0.95 疑似重复，≥0.85 转人工重点看
  if (score >= 0.95) return { label: '疑似重复', type: 'danger' as const };
  if (score >= 0.85) return { label: '人工重点', type: 'warning' as const };
  return { label: '正常', type: 'info' as const };
}

const consent = computed(() => (task.value?.consent ?? null) as Record<string, any> | null);
const isFirst = computed(() => !task.value?.version || /^1\.0(\.0)?$/.test(String(task.value.version)));

// ---------------- 操作 ----------------

/** 标准驳回原因（M2 §2.4：驳回附标准原因 + 定位到表单 / 字段） */
const REJECT_REASONS: { code: string; label: string }[] = [
  { code: 'SECURITY', label: '包安全（脚本 / 外联 / 权限）' },
  { code: 'DATA_RESIDUE', label: '原企业数据残留 / 个人信息' },
  { code: 'SMOKE_FAILED', label: '试装或冒烟未通过' },
  { code: 'PLAGIARISM', label: '与在售商品或平台模板高度相似' },
  { code: 'CONTENT_MISMATCH', label: '标题 / 截图与实际不符' },
  { code: 'EXAGGERATION', label: '夸大或无法兑现的承诺' },
  { code: 'PRICING', label: '定价不合理' },
  { code: 'IP_CONSENT', label: '来源或客户同意记录不符' },
  { code: 'MATERIAL_INCOMPLETE', label: '资料不完整' },
  { code: 'OTHER', label: '其他' },
];

const acting = ref(false);
const rejectOpen = ref(false);
const rejectForm = reactive<{ reason_code: string; reason: string; locate: number[] }>({ reason_code: '', reason: '', locate: [] });

async function approve() {
  if (!task.value) return;
  acting.value = true;
  try {
    await approveReviewTask(task.value.id);
    emit('done');
  } catch (e) {
    handleSellerError(e, '审核通过失败');
    // 提审后安装包被换过：这张审核单已作废，关掉并刷新列表
    if (resolveSellerError(e)?.data?.state === 'PACKAGE_CHANGED') emit('stale');
  } finally {
    acting.value = false;
  }
}

async function reject() {
  if (!task.value) return;
  if (!rejectForm.reason_code || !rejectForm.reason.trim()) {
    handleSellerError(new Error('请选择驳回原因并填写说明'));
    return;
  }
  acting.value = true;
  try {
    const locate = rejectForm.locate.map((i) => {
      const it = machineIssues.value[i];
      return { code: it?.code, ref: it?.ref ?? null, path: it?.path ?? null, msg: it?.msg ?? '' };
    });
    await rejectReviewTask(task.value.id, { reason_code: rejectForm.reason_code, reason: rejectForm.reason.trim(), locate });
    rejectOpen.value = false;
    emit('done');
  } catch (e) {
    handleSellerError(e, '驳回失败');
  } finally {
    acting.value = false;
  }
}

// MB 审核单状态：MANUAL 才能人审通过 / 驳回；RUNNING（机审 / 试装卡住）可重跑；SIGN_FAILED 可重试签名
const canAct = computed(() => String(task.value?.status ?? '') === 'MANUAL');
const canRerun = computed(() => String(task.value?.status ?? '') === 'RUNNING');
const canRetrySign = computed(() => String(task.value?.status ?? '') === 'SIGN_FAILED');

async function pipelineAct(kind: 'rerun' | 'sign') {
  if (!task.value) return;
  acting.value = true;
  try {
    if (kind === 'rerun') await rerunReviewTask(task.value.id);
    else await retrySignReviewTask(task.value.id);
    emit('done');
  } catch (e) {
    handleSellerError(e, kind === 'rerun' ? '重跑失败' : '重试签名失败');
  } finally {
    acting.value = false;
  }
}

function issueLabel(i: number) {
  const it = machineIssues.value[i];
  return `${hintOf(it.code)?.name ?? it.code} · ${refLabel(it.ref) || it.path || ''}`;
}
</script>

<template>
  <div class="review-detail">
    <ElSkeleton v-if="loading" :rows="8" animated />
    <SellerFeatureOff v-else-if="off.off" :feature="featureName(off.feature) || '上架审核'" :not-ready="off.notReady" @retry="load" />
    <ElEmpty v-else-if="!task" description="请选择一个审核任务" />
    <template v-else>
      <div class="review-detail__head">
        <div>
          <h3>{{ task.product_title || task.product?.title || `商品 #${task.product_id}` }}</h3>
          <p class="ms-sub">
            {{ labelOf(PRODUCT_TYPES, task.product_type) }} · v{{ task.version }} ·
            {{ task.partner_name || (task.partner_id ? `伙伴 #${task.partner_id}` : '平台自营') }} · 来源
            {{ labelOf(SOURCE_TYPES, task.source_type) }}
          </p>
        </div>
        <div class="review-detail__tags">
          <ElTag v-if="task.is_major !== null && task.is_major !== undefined" :type="task.is_major ? 'danger' : 'success'" size="small">
            {{ task.is_major ? '大版本 · 全流程' : '小版本 · 人审只看差异' }}
          </ElTag>
          <SellerStatusTag :map="VERSION_STATUS" :value="task.stage || task.status" />
          <span v-if="task.sla_due_at" class="ms-sub">SLA {{ formatDateTime(task.sla_due_at) }}</span>
        </div>
      </div>

      <ReviewStages :stages="task.stages" :review-status="task.stage || task.status" :is-first="isFirst" />

      <ElTabs v-model="tab" class="review-detail__tabs">
        <ElTabPane label="机审报告" name="machine">
          <ScanReport :report="task.machine_report" max-height="420" />
        </ElTabPane>
        <ElTabPane label="试装与冒烟" name="smoke">
          <ElEmpty v-if="!smoke" description="还没有试装结果" :image-size="64" />
          <template v-else>
            <ElAlert
              :type="smoke.passed === false || smoke.status === 'FAILED' ? 'error' : 'success'"
              :closable="false"
              show-icon
              :title="smoke.summary || (smoke.passed === false || smoke.status === 'FAILED' ? '试装未通过' : '试装通过')"
            />
            <ElTable v-if="smokeSteps.length" :data="smokeSteps" size="small" border class="mt-2">
              <ElTableColumn label="步骤" prop="name" min-width="160" />
              <ElTableColumn label="结果" width="90">
                <template #default="{ row }">
                  <ElTag :type="row.passed === false || row.status === 'FAILED' ? 'danger' : 'success'" size="small">
                    {{ row.passed === false || row.status === 'FAILED' ? '失败' : '通过' }}
                  </ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="说明" min-width="220">
                <template #default="{ row }">{{ row.msg || row.error || '' }}</template>
              </ElTableColumn>
            </ElTable>
            <div v-if="smokeShots.length" class="review-detail__shots">
              <ElImage v-for="u in smokeShots" :key="u" :src="u" :preview-src-list="smokeShots" fit="cover" class="review-detail__shot" />
            </div>
            <pre v-if="smoke.log" class="review-detail__log">{{ smoke.log }}</pre>
          </template>
        </ElTabPane>
        <ElTabPane :label="`相似商品 ${similar.length || ''}`" name="similar">
          <ElEmpty v-if="!similar.length" description="结构指纹没有命中相似商品" :image-size="64" />
          <ElTable v-else :data="similar" size="small" border>
            <ElTableColumn label="商品" min-width="200">
              <template #default="{ row }">
                {{ row.title }}
                <span class="ms-sub">#{{ row.product_id }} {{ row.owner || '' }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="相似度" min-width="200">
              <template #default="{ row }">
                <ElProgress :percentage="Math.round(row.score * 100)" :status="row.score >= 0.95 ? 'exception' : row.score >= 0.85 ? 'warning' : undefined" />
              </template>
            </ElTableColumn>
            <ElTableColumn label="判定" width="110">
              <template #default="{ row }">
                <ElTag :type="simLevel(row.score).type" size="small">{{ simLevel(row.score).label }}</ElTag>
              </template>
            </ElTableColumn>
          </ElTable>
          <p class="ms-sub">阈值：≥ 85% 转人工重点看，≥ 95% 疑似重复（倒卖 / 抄袭），驳回时选「与在售商品高度相似」。</p>
        </ElTabPane>
        <ElTabPane label="定价校验" name="pricing">
          <PriceCheckPanel v-if="task.pricing" :result="task.pricing" />
          <ElEmpty v-else description="没有定价校验结果（免费商品或尚未计算）" :image-size="64" />
        </ElTabPane>
        <ElTabPane label="作品同意记录" name="consent">
          <ElEmpty v-if="!consent" description="本企业作品，无需客户同意" :image-size="64" />
          <dl v-else class="pp-kv">
            <div>
              <dt>复用授权</dt>
              <dd>{{ ({ none: '不可复用', generic_only: '仅通用部分（需客户同意包版本）', full: '完全复用' } as Record<string, string>)[consent.reuse_grant] || consent.reuse_grant || '—' }}</dd>
            </div>
            <div>
              <dt>客户同意</dt>
              <dd>{{ consent.consent_status || (consent.consented_at ? '已同意' : '未同意') }}</dd>
            </div>
            <div>
              <dt>同意时间</dt>
              <dd>{{ formatDateTime(consent.consented_at) }}</dd>
            </div>
            <div>
              <dt>包哈希</dt>
              <dd>
                <ElTag :type="consent.hash_match === false ? 'danger' : 'success'" size="small">
                  {{ consent.hash_match === false ? '与同意时的包不一致，须重新取得同意' : '一致' }}
                </ElTag>
              </dd>
            </div>
            <div>
              <dt>同意记录</dt>
              <dd class="ms-mono">{{ consent.ref || consent.ip_consent_ref || '—' }}</dd>
            </div>
          </dl>
        </ElTabPane>
        <ElTabPane v-if="isSiteItem(task.product)" label="官网素材" name="site"><SiteReviewPanel :review-id="task.id" /></ElTabPane>
      </ElTabs>

      <div v-if="canAct" class="review-detail__actions">
        <!-- 「进审核沙箱」按钮本轮不渲染（见文件头注释：MARKET_REVIEW_ENTER_SANDBOX） -->
        <ElButton type="primary" :loading="acting" @click="approve">审核通过</ElButton>
        <ElButton type="danger" plain :disabled="acting" @click="rejectOpen = true">驳回</ElButton>
      </div>
      <div v-else-if="canRerun || canRetrySign" class="review-detail__actions">
        <ElButton v-if="canRerun" :loading="acting" @click="pipelineAct('rerun')">重跑当前阶段</ElButton>
        <ElButton v-if="canRetrySign" type="warning" :loading="acting" @click="pipelineAct('sign')">重试签名</ElButton>
      </div>
    </template>

    <ElDialog v-model="rejectOpen" title="驳回" width="560px" append-to-body>
      <ElForm label-width="88px">
        <ElFormItem label="驳回原因" required>
          <ElSelect v-model="rejectForm.reason_code" placeholder="选择标准原因" style="width: 100%">
            <ElOption v-for="r in REJECT_REASONS" :key="r.code" :value="r.code" :label="r.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="说明" required>
          <ElInput v-model="rejectForm.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="告诉伙伴哪里要改、怎么改" />
        </ElFormItem>
        <ElFormItem v-if="machineIssues.length" label="定位">
          <ElSelect v-model="rejectForm.locate" multiple collapse-tags collapse-tags-tooltip placeholder="选择机审条目（伙伴端会定位到对象 / 字段）" style="width: 100%">
            <ElOption v-for="(_, i) in machineIssues" :key="i" :value="i" :label="issueLabel(i)" />
          </ElSelect>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="rejectOpen = false">取消</ElButton>
        <ElButton type="danger" :loading="acting" @click="reject">确认驳回</ElButton>
      </template>
    </ElDialog>

  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.review-detail {
  display: flex;
  flex-direction: column;
  gap: 14px;

  &__head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 8px;

    h3 {
      margin: 0;
      font-size: 17px;
    }

    p {
      margin: 4px 0 0;
    }
  }

  &__tags {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  &__shots {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-top: 10px;
  }

  &__shot {
    width: 160px;
    height: 100px;
    border-radius: 6px;
    border: 1px solid var(--el-border-color-lighter);
  }

  &__log {
    max-height: 220px;
    overflow: auto;
    margin: 10px 0 0;
    padding: 10px;
    border-radius: 6px;
    background: var(--el-fill-color-light);
    font-size: 12px;
    white-space: pre-wrap;
  }

  &__actions {
    position: sticky;
    bottom: 0;
    display: flex;
    gap: 8px;
    padding: 12px 0 4px;
    background: var(--el-bg-color);
    border-top: 1px solid var(--el-border-color-lighter);

    .el-button + .el-button {
      margin-left: 0;
    }
  }
}

.mt-2 {
  margin-top: 8px;
}
</style>
