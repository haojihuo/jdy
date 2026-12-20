<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDialog,
  ElEmpty,
  ElRadio,
  ElRadioGroup,
  ElResult,
  ElSkeleton,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { fetchLatestPublish, fetchPrecheck, publishSubmission } from '@/service/api/partner-sandbox';
import { handlePartnerError, typeMeta } from './review-utils';
import TaskProgress from './task-progress.vue';
import PublishReport from './publish-report.vue';

/**
 * 发布对话框：预检 → 确认参数 → 进度 → 结果报告，一个对话框走完。
 *
 * 预检（P5 §3.5）：配额（billing /check）、冲突（生产指纹 ≠ 基线指纹）、阻塞级 lint。
 *  - 配额不够 / 有 error 级 lint：发布按钮置灰，先去处理
 *  - 冲突：每行只给「以沙箱为准覆盖」「本次不发布这个对象」两个选项（一期不做字段级三方合并）
 * 默认「不发布」：冲突说明生产在基线之后被别人改过，不确认就覆盖可能吞掉别人的改动。
 */
defineOptions({ name: 'DelegationReviewPublishDialog' });

const props = defineProps<{
  delegationId: number;
  submissionId: number;
  /** 审核时在右侧逐字段选择的删除字段处理 */
  fieldOverrides: Record<string, 'hide' | 'remove'>;
  /** 本次删除的字段数（提示用） */
  removedFieldCount: number;
}>();

const visible = defineModel<boolean>({ required: true });

const emit = defineEmits<{
  /** 发布任务已创建（页面据此刷新沙箱状态与最近发布卡片） */
  started: [taskId: number];
  /** 发布任务结束（成功或失败） */
  finished: [];
  'feature-disabled': [];
}>();

type Step = 'precheck' | 'progress' | 'report';

const step = ref<Step>('precheck');
const loading = ref(false);
const submitting = ref(false);
const precheck = ref<Api.PartnerSandbox.Precheck | null>(null);
const conflictChoice = reactive<Record<string, 'overwrite' | 'skip'>>({});
const hiddenFieldsMode = ref<'hide' | 'remove'>('hide');
const grayRelease = ref(true);
const taskId = ref<number | null>(null);
const finalTask = ref<Api.PartnerSandbox.TaskProgress | null>(null);
const record = ref<Api.PartnerSandbox.PublishRecord | null>(null);

const quotaIssues = computed(() => precheck.value?.quota_issues ?? []);
const conflicts = computed(() => precheck.value?.conflicts ?? []);
const blockingLint = computed(() => precheck.value?.blocking_lint ?? []);
const blocked = computed(() => !precheck.value || quotaIssues.value.length > 0 || blockingLint.value.length > 0);
const overrideRemoveCount = computed(() => Object.values(props.fieldOverrides).filter((v) => v === 'remove').length);

async function loadPrecheck() {
  loading.value = true;
  precheck.value = null;
  try {
    const res = await fetchPrecheck(props.delegationId, props.submissionId);
    precheck.value = res;
    Object.keys(conflictChoice).forEach((k) => delete conflictChoice[k]);
    (res.conflicts ?? []).forEach((c) => {
      conflictChoice[c.key] = 'skip';
    });
  } catch (e) {
    if (handlePartnerError(e, '发布预检失败') === 'feature_disabled') {
      emit('feature-disabled');
      visible.value = false;
    }
  } finally {
    loading.value = false;
  }
}

watch(visible, (v) => {
  if (!v) return;
  // 进度 / 结果阶段重新打开时保持原样（可能是用户中途关掉对话框又点开看进度）
  if (step.value === 'precheck') {
    hiddenFieldsMode.value = 'hide';
    grayRelease.value = true;
    loadPrecheck();
  }
});

async function confirmPublish() {
  if (blocked.value) return;
  submitting.value = true;
  try {
    const options: Api.PartnerSandbox.PublishOptions = {
      hidden_fields_mode: hiddenFieldsMode.value,
      field_overrides: { ...props.fieldOverrides },
      conflict_resolutions: { ...conflictChoice },
      gray_release: grayRelease.value,
    };
    const res = await publishSubmission(props.delegationId, props.submissionId, options);
    taskId.value = res.task_id;
    finalTask.value = null;
    record.value = null;
    step.value = 'progress';
    emit('started', res.task_id);
  } catch (e) {
    if (handlePartnerError(e, '发布失败') === 'feature_disabled') {
      emit('feature-disabled');
      visible.value = false;
    }
  } finally {
    submitting.value = false;
  }
}

async function onTaskFinished(task: Api.PartnerSandbox.TaskProgress) {
  finalTask.value = task;
  step.value = 'report';
  emit('finished');
  // 报告以发布记录为准；取不到时退回任务结果里的 report
  try {
    record.value = await fetchLatestPublish(props.delegationId);
  } catch {
    record.value = null;
  }
}

const report = computed(() => {
  if (record.value?.report) return record.value.report;
  // 任务结果可能是 {report:{…}}，也可能直接就是 {changes, skipped, incomplete}
  const result = finalTask.value?.result ?? null;
  const nested = result?.report;
  if (nested && typeof nested === 'object') return nested as Record<string, unknown>;
  return result;
});

const succeeded = computed(() => finalTask.value?.status === 'SUCCEEDED');

function close() {
  visible.value = false;
}

/** 结束后关闭时把对话框复位，下次打开重新预检 */
function onClosed() {
  if (step.value === 'report') {
    step.value = 'precheck';
    taskId.value = null;
    finalTask.value = null;
    record.value = null;
  }
}
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="step === 'precheck' ? '发布到生产' : step === 'progress' ? '正在发布' : '发布结果'"
    width="760px"
    class="dr-publish"
    align-center
    destroy-on-close
    :close-on-click-modal="false"
    @closed="onClosed"
  >
    <!-- ① 预检 -->
    <template v-if="step === 'precheck'">
      <ElSkeleton v-if="loading" :rows="6" animated />
      <ElEmpty v-else-if="!precheck" :image-size="70" description="预检没有结果">
        <ElButton type="primary" @click="loadPrecheck">重新预检</ElButton>
      </ElEmpty>
      <template v-else>
        <ElAlert
          v-if="!blocked && !conflicts.length"
          type="success"
          :closable="false"
          show-icon
          title="预检通过：配额充足，没有冲突。"
        />

        <section v-if="quotaIssues.length" class="dr-sec">
          <h4>配额不足 <ElTag type="danger" size="small" round>{{ quotaIssues.length }}</ElTag></h4>
          <ElTable :data="quotaIssues" size="small" border>
            <ElTableColumn label="项目" min-width="160">
              <template #default="{ row }">{{ row.name || row.key }}</template>
            </ElTableColumn>
            <ElTableColumn label="套餐上限" width="100" align="right">
              <template #default="{ row }">{{ row.limit ?? '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="已用" width="90" align="right">
              <template #default="{ row }">{{ row.used ?? '—' }}</template>
            </ElTableColumn>
            <ElTableColumn label="本次需要" width="100" align="right">
              <template #default="{ row }"><b class="is-danger">{{ row.need ?? '—' }}</b></template>
            </ElTableColumn>
          </ElTable>
          <p class="dr-hint">请先到「费用中心」升级套餐或购买资源包，再回来发布。</p>
        </section>

        <section v-if="blockingLint.length" class="dr-sec">
          <h4>必须先处理的问题 <ElTag type="danger" size="small" round>{{ blockingLint.length }}</ElTag></h4>
          <ElAlert
            v-for="(l, i) in blockingLint"
            :key="i"
            type="error"
            :closable="false"
            show-icon
            :title="l.msg"
            :description="[l.code, l.ref].filter(Boolean).join(' · ')"
            class="dr-sec__alert"
          />
          <p class="dr-hint">这些问题需要服务商在沙箱里修改后重新提交，请驳回本次提交并说明。</p>
        </section>

        <section v-if="conflicts.length" class="dr-sec">
          <h4>冲突对象 <ElTag type="warning" size="small" round>{{ conflicts.length }}</ElTag></h4>
          <p class="dr-hint is-top">这些对象在委托开始后被直接改过（如超管强制解锁），请逐个选择处理方式。</p>
          <ElTable :data="conflicts" size="small" border>
            <ElTableColumn label="对象" min-width="180">
              <template #default="{ row }">
                <ElTag size="small" effect="plain">{{ typeMeta(row.type).label }}</ElTag>
                <span class="dr-sec__name">{{ row.name || row.key }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="原因" prop="reason" min-width="180" show-overflow-tooltip />
            <ElTableColumn label="处理" width="220">
              <template #default="{ row }">
                <ElRadioGroup v-model="conflictChoice[row.key]" size="small">
                  <ElRadio value="overwrite">以沙箱为准覆盖</ElRadio>
                  <ElRadio value="skip">不发布</ElRadio>
                </ElRadioGroup>
              </template>
            </ElTableColumn>
          </ElTable>
        </section>

        <section class="dr-sec dr-opts">
          <h4>发布选项</h4>
          <div class="dr-opt">
            <div class="dr-opt__label">
              删除的字段
              <small v-if="removedFieldCount">本次删除 {{ removedFieldCount }} 个字段<template v-if="overrideRemoveCount">，其中 {{ overrideRemoveCount }} 个已单独选择彻底移除</template></small>
            </div>
            <ElRadioGroup v-model="hiddenFieldsMode">
              <ElRadio value="hide">隐藏（数据保留，推荐）</ElRadio>
              <ElRadio value="remove">彻底移除</ElRadio>
            </ElRadioGroup>
          </div>
          <p class="dr-hint">这是默认处理；在审核页逐字段单独选择过的以单独选择为准。</p>
          <div class="dr-opt">
            <div class="dr-opt__label">灰度上线</div>
            <ElSwitch v-model="grayRelease" />
          </div>
          <p class="dr-hint">
            开启后，新系统 / 新栏目先只对审核人可见，试用无误后再在系统里「全员上线」并配置发布范围；
            已有对象的修改发布后立即对原来能看到的人生效。
          </p>
        </section>
      </template>
    </template>

    <!-- ② 进度 -->
    <template v-else-if="step === 'progress' && taskId">
      <ElAlert
        type="info"
        :closable="false"
        show-icon
        title="发布在服务端执行，可以关闭对话框，稍后在页面下方「最近一次发布」查看结果。"
        class="dr-sec__alert"
      />
      <TaskProgress :task-id="taskId" title="发布进度" @finished="onTaskFinished" />
    </template>

    <!-- ③ 结果 -->
    <template v-else-if="step === 'report'">
      <ElResult
        :icon="succeeded ? 'success' : 'error'"
        :title="succeeded ? '发布完成' : '发布未成功'"
        :sub-title="succeeded
          ? (grayRelease ? '新系统 / 新栏目目前只对审核人可见，验收期内可一键回滚本次发布。' : '验收期内可一键回滚本次发布。')
          : (finalTask?.error || '关键步骤失败，已按发布前快照自动撤回；未能撤回的项列在下方。')"
      />
      <PublishReport :report="report" />
    </template>

    <template #footer>
      <template v-if="step === 'precheck'">
        <ElButton @click="close">取消</ElButton>
        <ElButton :loading="loading" @click="loadPrecheck">重新预检</ElButton>
        <ElButton type="primary" :disabled="blocked" :loading="submitting" @click="confirmPublish">确认发布</ElButton>
      </template>
      <ElButton v-else-if="step === 'progress'" @click="close">后台运行</ElButton>
      <ElButton v-else type="primary" @click="close">知道了</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.dr-sec {
  margin-top: 16px;

  &:first-child {
    margin-top: 0;
  }

  h4 {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 8px;
    font-size: 14px;
    font-weight: 600;
  }

  &__alert {
    margin-bottom: 8px;
  }

  &__name {
    margin-left: 6px;
  }

  .is-danger {
    color: var(--el-color-danger);
  }
}

.dr-opts {
  padding: 12px 14px;
  border-radius: 10px;
  background: var(--el-fill-color-lighter);
}

.dr-opt {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-top: 6px;

  &__label {
    display: flex;
    flex-direction: column;
    font-size: 13px;
    font-weight: 500;

    small {
      font-weight: 400;
      color: var(--el-text-color-secondary);
    }
  }
}

.dr-hint {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);

  &.is-top {
    margin: 0 0 8px;
  }
}
</style>
