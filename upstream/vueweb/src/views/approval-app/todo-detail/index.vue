<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Share } from '@element-plus/icons-vue';
import {
  type ApprovalRuntimeInstance,
  ROLLBACK_TARGET_INITIATOR,
  actOnApprovalTask,
  extractApprovalRuntimeError,
  fetchApprovalInstance,
} from '@/service/api/approval-runtime';
import { uploadOssFile } from '@/service/api/oss';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import type { FormSchema } from '@/views/form-designer/types/schema';
import AppShell from '../components/app-shell.vue';
import ApprovalFormView from '../components/approval-form-view.vue';
import DocgenLinksPanel from '@/views/docgen/links-panel.vue';
import ApprovalTimeline from '../components/approval-timeline.vue';
import SignaturePad from '../components/signature-pad.vue';
import StatusBadge from '../components/status-badge.vue';
import { type Failure, describeActionFailure, describeSaveFailure } from '../utils/save-failure';
import {
  collectHiddenFieldIds,
  formatApprovalFlowVersion,
  loadApprovalColumnNames,
  loadApprovalFormSchema,
  readRollbackConfig,
  readSignatureConfig,
  resolveApprovalListHeading,
  schemaCacheKey,
} from '../utils/form-display';
import { buildApprovalTimeline } from '../utils/timeline';
import { kindView as jdy2KindView, readCommentRequired as jdy2ReadCommentRequired, readNodeKind as jdy2ReadNodeKind, rejectEnabled as jdy2RejectEnabled } from '@/jdy2/approval/node-kind'; // jdy2-r4: todo kind import
import Jdy2NotifyProgress from '@/jdy2/approval/notify-progress.vue';

defineOptions({ name: 'ApprovalAppTodoDetail' });

const route = useRoute();
const router = useRouter();

const loading = ref(false);
const acting = ref(false);
const instance = ref<ApprovalRuntimeInstance | null>(null);
const formSchema = ref<FormSchema | null>(null);
const userNameMap = ref<Map<number, string>>(new Map());
const columnName = ref('');

const instanceId = computed(() => Number(route.query.id || 0));
const taskId = computed(() => Number(route.query.taskId || 0));
const systemId = computed(() => Number(route.query.systemId || 0));
const listPath = '/approval-app/todo';

const resolvedSystemId = computed(() =>
  systemId.value > 0 ? systemId.value : Number(instance.value?.system_id || 0),
);
const resolvedColumnId = computed(() => Number(instance.value?.column_id || 0));

const currentNodeName = computed(() => {
  const nodeId = instance.value?.current_node_id;
  const run = instance.value?.node_runs?.find((n) => n.node_id === nodeId);
  return run?.node_name || nodeId || '-';
});

/** 待办对应的节点：优先取当前待办任务，取不到时退回实例的当前节点 */
const activeNodeId = computed(() => {
  const task = instance.value?.tasks?.find((t) => t.id === taskId.value);
  return task?.node_id || instance.value?.current_node_id || '';
});

/** 该节点设置为隐藏的字段：以后端已剪裁的清单为准，缺失时按流程快照兜底 */
const hiddenFieldIds = computed(() => {
  const declared = instance.value?.hidden_field_ids;
  if (declared) return new Set(declared);
  return collectHiddenFieldIds(instance.value?.flow_snapshot, activeNodeId.value);
});

/**
 * 该节点允许当前审批人改的字段。
 *
 * 只认后端下发的清单：改值要过服务端授权，前端自己从快照推一份出来只会给出做不到的操作。
 */
const editableFieldIds = computed(() => new Set(instance.value?.editable_field_ids || []));

const formView = ref<InstanceType<typeof ApprovalFormView> | null>(null);

const heading = computed(() =>
  resolveApprovalListHeading({
    columnName: columnName.value,
    nodeName: currentNodeName.value === '-' ? '' : currentNodeName.value,
    fallbackTitle:
      instance.value?.form_instance_id || `审批 #${instance.value?.id || instanceId.value}`,
  }),
);

const title = computed(() => heading.value.title);

/** 该实例发起时所用的流程版本，与设计器里的版本号一致 */
const flowVersion = computed(() => formatApprovalFlowVersion(instance.value?.flow_version));

const initiatorName = computed(() =>
  formatPlatformUserName(userNameMap.value, instance.value?.initiator_id),
);

const timeline = computed(() => buildApprovalTimeline(instance.value, userNameMap.value));

const canAct = computed(() => {
  if (!instance.value || instance.value.status !== 'running') return false;
  if (!taskId.value) return false;
  const task = instance.value.tasks?.find((t) => t.id === taskId.value);
  return task?.status === 'pending';
});

/** 当前节点的退回配置；后端也按同一份快照判定，前端这里只决定要不要显示入口 */
const rollbackConfig = computed(() =>
  readRollbackConfig(instance.value?.flow_snapshot, activeNodeId.value),
);

const SIGNATURE_BIZ_DOMAIN = 'approval-signature';

/** 当前节点的手写签名配置；必填对本节点的所有操作生效，后端按同一份快照再校验一次 */
const signatureConfig = computed(() =>
  readSignatureConfig(instance.value?.flow_snapshot, activeNodeId.value),
);

const signatureLabel = computed(
  () => `手写签名${signatureConfig.value.required ? '（必填）' : '（可选）'}`,
);

type SignaturePadRef = InstanceType<typeof SignaturePad> | null;

const decisionPad = ref<SignaturePadRef>(null);
const rollbackPad = ref<SignaturePadRef>(null);
const transferPad = ref<SignaturePadRef>(null);
const addSignPad = ref<SignaturePadRef>(null);

/** 必填却没签：提示后返回 true，调用方就此停下 */
function signatureMissing(pad: SignaturePadRef): boolean {
  if (!signatureConfig.value.required || (pad && !pad.isEmpty())) return false;
  ElMessage.warning('请先手写签名');
  return true;
}

/** 把画板上的签名传到 OSS，返回文件 id；没开签名或没签时为 undefined */
async function uploadSignature(pad: SignaturePadRef): Promise<number | undefined> {
  if (!signatureConfig.value.enabled || !pad) return undefined;
  const file = await pad.toFile();
  if (!file) return undefined;
  try {
    const record = await uploadOssFile(file, SIGNATURE_BIZ_DOMAIN, {
      visibility: 'private',
      bizId: String(instanceId.value),
    });
    return record.id;
  } catch (e) {
    const err = e as { response?: { data?: { message?: string } }; message?: string };
    throw new Error(`签名上传失败：${err.response?.data?.message || err.message || '请求失败'}`);
  }
}

/** 可退回的目标由后端按「实际跑过且已通过」算出，前端不自己推 */
const rollbackTargets = computed(() => instance.value?.rollback_targets ?? []);

const canRollback = computed(
  () => canAct.value && rollbackConfig.value.enabled && rollbackTargets.value.length > 0,
);

const rollbackVisible = ref(false);
const rollbackTarget = ref<string>('');
const rollbackComment = ref('');
const rollbackResumeMode = ref<'restart' | 'current'>('restart');

/** 只有退回给发起人才谈得上「重新提交后怎么走」，退给中间节点是那一级重批 */
const showResumeChoice = computed(
  () =>
    rollbackConfig.value.resumeMode === 'actor' &&
    rollbackTarget.value === ROLLBACK_TARGET_INITIATOR,
);

function openRollback(): void {
  rollbackTarget.value = rollbackTargets.value[0]?.node_id ?? '';
  rollbackComment.value = '';
  rollbackResumeMode.value = 'restart';
  rollbackPad.value?.clear();
  rollbackVisible.value = true;
}

async function submitRollback(): Promise<void> {
  if (!rollbackTarget.value) {
    ElMessage.warning('请选择退回到哪个节点');
    return;
  }
  if (rollbackConfig.value.commentRequired && !rollbackComment.value.trim()) {
    ElMessage.warning('请填写退回意见');
    return;
  }
  if (signatureMissing(rollbackPad.value)) return;

  acting.value = true;
  try {
    const signatureFileId = await uploadSignature(rollbackPad.value);
    await actOnApprovalTask({
      taskId: taskId.value,
      action: 'rollback',
      comment: rollbackComment.value.trim() || undefined,
      systemId: systemId.value > 0 ? systemId.value : undefined,
      targetNodeId: rollbackTarget.value,
      resumeMode: showResumeChoice.value ? rollbackResumeMode.value : undefined,
      signatureFileId,
    });
    rollbackVisible.value = false;
    ElMessage.success('已退回');
    router.push(listPath);
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
  } finally {
    acting.value = false;
  }
}

/**
 * 可转交的人由后端按节点配置给出。
 *
 * 候选人是设计时圈定的，不是全员选：受让人接手后完整继承本节点的字段权限，
 * 前端这里只负责把后端给的名单摆出来。
 */
const transferCandidates = computed(() =>
  (instance.value?.transfer_candidates ?? []).map((id) => ({
    id,
    name: formatPlatformUserName(userNameMap.value, id),
  })),
);

const canTransfer = computed(() => canAct.value && transferCandidates.value.length > 0);

const transferVisible = ref(false);
const transferAssignee = ref<number | undefined>(undefined);
const transferComment = ref('');

function openTransfer(): void {
  transferAssignee.value = transferCandidates.value[0]?.id;
  transferComment.value = '';
  transferPad.value?.clear();
  transferVisible.value = true;
}

async function submitTransfer(): Promise<void> {
  if (!transferAssignee.value) {
    ElMessage.warning('请选择转交给谁');
    return;
  }
  if (signatureMissing(transferPad.value)) return;

  acting.value = true;
  try {
    const signatureFileId = await uploadSignature(transferPad.value);
    await actOnApprovalTask({
      taskId: taskId.value,
      action: 'transfer',
      comment: transferComment.value.trim() || undefined,
      systemId: systemId.value > 0 ? systemId.value : undefined,
      assigneeId: transferAssignee.value,
      signatureFileId,
    });
    transferVisible.value = false;
    ElMessage.success('已转交');
    router.push(listPath);
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
  } finally {
    acting.value = false;
  }
}

/**
 * 加签：临时把人拉进本节点。
 *
 * 候选人和转交同源，都是设计时圈定的——加签人完整继承本节点的字段权限。
 * 可选的加签方式由后端按节点的多人审批策略给出，前端不自己推断。
 */
const addSignCandidates = computed(() =>
  (instance.value?.add_sign_candidates ?? []).map((id) => ({
    id,
    name: formatPlatformUserName(userNameMap.value, id),
  })),
);

const addSignModes = computed(() => instance.value?.add_sign_modes ?? []);

const canAddSign = computed(
  () => canAct.value && addSignCandidates.value.length > 0 && addSignModes.value.length > 0,
);

const ADD_SIGN_MODE_VIEW = {
  before: { label: '前加签', tip: '加签人先审，处理完再回到你这里由你拍板。' },
  after: { label: '后加签', tip: '你先审，同意后再转给加签人，他处理完本节点才继续。' },
  parallel: { label: '新增负责人', tip: '加签人与你平级，你们都通过后本节点才继续。' },
} as const;

const addSignVisible = ref(false);
const addSignMode = ref<'before' | 'after' | 'parallel'>('before');
const addSignAssignees = ref<number[]>([]);
const addSignComment = ref('');

const addSignModeTip = computed(() => ADD_SIGN_MODE_VIEW[addSignMode.value].tip);

function openAddSign(): void {
  addSignMode.value = addSignModes.value[0] ?? 'before';
  addSignAssignees.value = [];
  addSignComment.value = '';
  addSignPad.value?.clear();
  addSignVisible.value = true;
}

async function submitAddSign(): Promise<void> {
  if (addSignAssignees.value.length === 0) {
    ElMessage.warning('请选择加签人');
    return;
  }
  if (signatureMissing(addSignPad.value)) return;

  acting.value = true;
  try {
    const signatureFileId = await uploadSignature(addSignPad.value);
    await actOnApprovalTask({
      taskId: taskId.value,
      action: 'addsign',
      comment: addSignComment.value.trim() || undefined,
      systemId: systemId.value > 0 ? systemId.value : undefined,
      assigneeIds: addSignAssignees.value,
      signMode: addSignMode.value,
      signatureFileId,
    });
    addSignVisible.value = false;
    ElMessage.success('已加签');
    // 前加签把这条待办冻住了，后加签则要等自己同意后才轮到对方，
    // 两种都不该停在原页面，回列表更符合「这一步我处理完了」
    router.push(listPath);
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
  } finally {
    acting.value = false;
  }
}

async function load(): Promise<void> {
  if (!instanceId.value) return;
  loading.value = true;
  try {
    const [inst, names] = await Promise.all([
      fetchApprovalInstance(
        instanceId.value,
        systemId.value > 0 ? systemId.value : undefined,
        taskId.value,
      ),
      loadPlatformUserNameMap(),
    ]);
    instance.value = inst;
    userNameMap.value = names;
    const sid = systemId.value > 0 ? systemId.value : Number(instance.value?.system_id || 0);
    const cid = Number(instance.value?.column_id || 0);
    const [schema, columnNames] = await Promise.all([
      loadApprovalFormSchema(sid, cid, Number(instance.value?.form_definition_id || 0)),
      loadApprovalColumnNames([{ systemId: sid, columnId: cid }]),
    ]);
    formSchema.value = schema;
    columnName.value = columnNames.get(schemaCacheKey(sid, cid)) || '';
  } catch (e) {
    ElMessage.error(extractApprovalRuntimeError(e));
    instance.value = null;
    formSchema.value = null;
    columnName.value = '';
  } finally {
    loading.value = false;
  }
}

/**
 * 保存表单改动走的是表单接口，不能套审批运行时那套话术——
 * 它会把表单返回的 404 说成「审批运行时接口未部署」，排查时容易被带偏。
 */
function extractFormSaveError(e: unknown): string {
  const err = e as { response?: { data?: { message?: string } }; message?: string };
  return `表单改动保存失败：${err.response?.data?.message || err.message || '请求失败'}`;
}

/** 存完重新取一次：公式由服务端算，页面上显示的不一定是真正存下的。取的时候又改了的不动，免得冲掉 */
async function refreshSaved(): Promise<void> {
  try {
    const inst = await fetchApprovalInstance(
      instanceId.value,
      systemId.value > 0 ? systemId.value : undefined,
      taskId.value,
    );
    if (!formView.value?.dirty) instance.value = inst;
  } catch {
    ElMessage.warning('已保存，但页面没有刷新成功，请重新打开查看');
  }
}

/** 说得清的失败用弹窗，免得一闪就没；返回 false 表示没有专门的说法，照原来的提示 */
async function showFailure(failure: Failure | null): Promise<boolean> {
  if (!failure) return false;
  await ElMessageBox.alert(failure.text, failure.title, { confirmButtonText: '知道了' }).catch(() => {});
  if (failure.gone) await load();
  return true;
}

/** 单独保存表单改动，不推进流程：审批人可以改一半先存着 */
async function onSaveForm(): Promise<void> {
  if (!formView.value?.dirty) {
    ElMessage.info('表单没有改动');
    return;
  }
  acting.value = true;
  try {
    await formView.value.saveEdits();
    const kept = formView.value.keptTip;
    await refreshSaved();
    if (kept) await ElMessageBox.alert(`${kept}。`, '已保存', { confirmButtonText: '知道了' }).catch(() => {});
    else ElMessage.success('已保存');
  } catch (e) {
    if (await showFailure(describeSaveFailure(e, false))) return;
    ElMessage.error(extractFormSaveError(e));
  } finally {
    acting.value = false;
  }
}

// jdy2-r4: todo kind view —— 告知确认 / 下发办理：按钮叫「确认收到」「办完提交」，不出拒绝，意见可配必填
const jdy2CommentRequired = computed(() => jdy2ReadCommentRequired(instance.value?.flow_snapshot, activeNodeId.value));
const jdy2Kind = computed(() =>
  jdy2KindView(jdy2ReadNodeKind(instance.value?.flow_snapshot, activeNodeId.value), jdy2CommentRequired.value),
);
const jdy2CanReject = computed(() => jdy2RejectEnabled(instance.value?.flow_snapshot, activeNodeId.value));
function jdy2DecisionText(view: { title: string; label: string }, key: 'title' | 'label'): string {
  if (jdy2Kind.value.kind === 'approve' || decisionAction.value !== 'approve') return view[key];
  return key === 'title' ? jdy2Kind.value.commentTitle : jdy2Kind.value.commentLabel;
}

const DECISION_VIEW = {
  approve: { title: '同意', prompt: '请输入同意意见（可选）', label: '同意意见（可选）' },
  reject: { title: '拒绝', prompt: '请输入拒绝原因（可选）', label: '拒绝原因（可选）' },
} as const;

/** 开了手写签名才用对话框：输入框弹窗里放不下画板，没开的节点保持原来的交互 */
const decisionVisible = ref(false);
const decisionAction = ref<'approve' | 'reject'>('approve');
const decisionComment = ref('');

async function onAct(action: 'approve' | 'reject'): Promise<void> {
  if (!canAct.value) return;
  if (signatureConfig.value.enabled || (jdy2Kind.value.kind !== 'approve' && action === 'approve')) { // jdy2-r4: kind dialog
    decisionAction.value = action;
    decisionComment.value = '';
    decisionPad.value?.clear();
    decisionVisible.value = true;
    return;
  }

  let comment: string;
  try {
    ({ value: comment } = await ElMessageBox.prompt(
      DECISION_VIEW[action].prompt,
      DECISION_VIEW[action].title,
      {
        confirmButtonText: '确定',
        cancelButtonText: '取消',
        inputPlaceholder: '审批意见',
        inputValue: '',
      },
    ));
  } catch {
    return;
  }
  await commitDecision(action, comment, null);
}

async function submitDecision(): Promise<void> {
  if (decisionAction.value === 'approve' && jdy2CommentRequired.value && !decisionComment.value.trim()) { // jdy2-r4: comment required
    ElMessage.warning(`请填写${jdy2Kind.value.kind === 'notify' ? '意见' : '办理情况'}`);
    return;
  }
  if (signatureMissing(decisionPad.value)) return;
  await commitDecision(decisionAction.value, decisionComment.value.trim(), decisionPad.value);
}

async function confirmKept(kept: string, action: 'approve' | 'reject'): Promise<boolean> {
  const text = `内容已保存，但${kept}。要继续${action === 'reject' ? '拒绝' : '办理'}吗？`;
  return ElMessageBox.confirm(text, '请确认', { confirmButtonText: '继续', cancelButtonText: '先不办' }).then(
    () => true,
    () => false,
  );
}

async function commitDecision(
  action: 'approve' | 'reject',
  comment: string,
  pad: SignaturePadRef,
): Promise<void> {
  acting.value = true;
  let saved = false;
  try {
    // 签名先传：传不上去时表单和流程都还没动，重签一次即可
    const signatureFileId = await uploadSignature(pad);
    // 先把改动落到源表单，再推进流程：反过来的话流程走了、数据还是旧的
    try {
      saved = (await formView.value?.saveEdits()) === true;
    } catch (e) {
      if (await showFailure(describeSaveFailure(e, true))) return;
      ElMessage.error(extractFormSaveError(e));
      return;
    }
    // 有公式没重算：别让人以为批的是新值，先问一声
    const kept = saved ? formView.value?.keptTip : '';
    if (kept && !(await confirmKept(kept, action))) {
      decisionVisible.value = false;
      await refreshSaved();
      return;
    }
    const res = await actOnApprovalTask({
      taskId: taskId.value,
      action,
      comment: comment || undefined,
      systemId: systemId.value > 0 ? systemId.value : undefined,
      signatureFileId,
    });
    decisionVisible.value = false;
    // jdy2-p4: paused after approve
    if (action === 'approve' && res.instance_status === 'paused') {
      ElMessage.warning('已同意，但流程停在了下一步，没有人能接着审。请联系管理员处理');
    } else {
      ElMessage.success(action === 'reject' ? '已拒绝' : jdy2Kind.value.doneText); // jdy2-r4: done text
    }
    if (res.instance_status === 'running') {
      router.push(listPath);
    } else {
      await load();
    }
  } catch (e) {
    const failure = describeActionFailure(e, saved);
    if (failure?.gone) decisionVisible.value = false;
    if (await showFailure(failure)) return;
    ElMessage.error(extractApprovalRuntimeError(e));
  } finally {
    acting.value = false;
  }
}

function goList(): void {
  router.push(listPath);
}

watch(instanceId, load, { immediate: false });
onMounted(load);
</script>

<template>
  <AppShell title="我的待办">
    <template #actions>
      <ElButton @click="goList">返回列表</ElButton>
    </template>
    <div v-loading="loading" class="detail">
      <ElCard shadow="never" class="detail__main card-wrapper">
        <div class="detail__doc-title">
          <span class="detail__doc-heading">
            <span class="detail__doc-name">{{ heading.title }}</span>
            <template v-if="heading.nodeName">
              <ElIcon class="detail__doc-sep" :size="14"><Share /></ElIcon>
              <span class="detail__doc-node">{{ heading.nodeName }}</span>
            </template>
          </span>
          <ElTag size="small" type="primary" effect="light">审批</ElTag>
          <ElTag v-if="flowVersion" size="small" type="info" effect="plain">
            {{ flowVersion }}
          </ElTag>
        </div>

        <DocgenLinksPanel
          v-if="instance && resolvedSystemId > 0 && resolvedColumnId > 0 && instance.form_instance_id"
          :system-id="resolvedSystemId"
          :column-id="resolvedColumnId"
          :record-id="String(instance.form_instance_id)"
          :approval-instance-id="Number(instance.id)"
        />
        <ElEmpty v-if="!loading && !instance" description="实例不存在" />
        <ApprovalFormView
          v-else-if="instance"
          ref="formView"
          :schema="formSchema"
          :form-data="instance.form_data"
          :form-instance-id="instance.form_instance_id"
          :system-id="resolvedSystemId"
          :column-id="resolvedColumnId"
          :form-definition-id="instance.form_definition_id"
          :hidden-field-ids="hiddenFieldIds"
          :editable-field-ids="canAct ? editableFieldIds : null"
        />
      </ElCard>

      <ElCard shadow="never" class="detail__side card-wrapper">
        <div class="detail__section-title mb-12px">审批内容</div>

        <div class="side-block">
          <div class="side-block__title">基础信息</div>
          <div class="side-kv">
            <span>标题</span>
            <b>{{ title }}</b>
          </div>
          <div class="side-kv">
            <span>当前节点</span>
            <b>{{ currentNodeName }}</b>
          </div>
          <div class="side-kv">
            <span>发起人</span>
            <b>{{ initiatorName }}</b>
          </div>
          <div class="side-kv">
            <span>流程版本</span>
            <b>{{ flowVersion || '-' }}</b>
          </div>
          <div class="side-kv">
            <span>流程状态</span>
            <StatusBadge :status="instance?.status || ''" />
          </div>
        </div>

        <!-- jdy2-r4: todo progress -->
        <Jdy2NotifyProgress :instance="instance" :user-name-map="userNameMap" />

        <div class="side-block">
          <div class="side-block__title">历史记录</div>
          <ApprovalTimeline :items="timeline" />
        </div>

        <div v-if="canAct" class="side-actions">
          <div class="side-block__title mb-0">动作区</div>
          <ElButton type="primary" :loading="acting" @click="onAct('approve')">{{ jdy2Kind.approveLabel }}</ElButton><!-- jdy2-r4: kind buttons -->
          <ElButton v-if="jdy2Kind.kind === 'approve' || jdy2CanReject" :loading="acting" @click="onAct('reject')">拒绝</ElButton>
          <ElButton v-if="editableFieldIds.size" :loading="acting" @click="onSaveForm">
            保存修改
          </ElButton>
          <ElButton v-if="canRollback" :loading="acting" @click="openRollback">
            {{ rollbackConfig.label }}
          </ElButton>
          <ElButton v-if="canTransfer" :loading="acting" @click="openTransfer">转交</ElButton>
          <ElButton v-if="canAddSign" :loading="acting" @click="openAddSign">加签</ElButton>
        </div>
      </ElCard>
    </div>

    <ElDialog v-model="rollbackVisible" :title="rollbackConfig.label" width="460px">
      <div class="rollback-form">
        <div class="rollback-form__item">
          <label>退回到</label>
          <ElSelect v-model="rollbackTarget" class="w-full" placeholder="选择退回节点">
            <ElOption
              v-for="t in rollbackTargets"
              :key="t.node_id"
              :label="t.node_name || t.node_id"
              :value="t.node_id"
            />
          </ElSelect>
        </div>

        <div v-if="showResumeChoice" class="rollback-form__item">
          <label>发起人重新提交后</label>
          <ElRadioGroup v-model="rollbackResumeMode" class="rollback-form__radio">
            <ElRadio value="restart">重新依次审批</ElRadio>
            <ElRadio value="current">从当前节点审批</ElRadio>
          </ElRadioGroup>
        </div>

        <div class="rollback-form__item">
          <label>退回意见{{ rollbackConfig.commentRequired ? '（必填）' : '（可选）' }}</label>
          <ElInput
            v-model="rollbackComment"
            type="textarea"
            :rows="3"
            placeholder="请说明退回原因，发起人会看到"
          />
        </div>

        <div v-if="signatureConfig.enabled" class="rollback-form__item">
          <label>{{ signatureLabel }}</label>
          <SignaturePad ref="rollbackPad" />
        </div>
      </div>

      <template #footer>
        <ElButton @click="rollbackVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="submitRollback">确定退回</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="transferVisible" title="转交" width="460px">
      <div class="rollback-form">
        <div class="rollback-form__item">
          <label>转交给</label>
          <ElSelect v-model="transferAssignee" class="w-full" filterable placeholder="选择接手的人">
            <ElOption v-for="c in transferCandidates" :key="c.id" :label="c.name" :value="c.id" />
          </ElSelect>
          <p class="rollback-form__tip">
            可选范围在流程里按节点设定。转交后这条待办归对方处理，流程停在当前节点不动。
          </p>
        </div>

        <div class="rollback-form__item">
          <label>转交说明</label>
          <ElInput
            v-model="transferComment"
            type="textarea"
            :rows="3"
            placeholder="说明一下为什么转交（选填）"
          />
        </div>

        <div v-if="signatureConfig.enabled" class="rollback-form__item">
          <label>{{ signatureLabel }}</label>
          <SignaturePad ref="transferPad" />
        </div>
      </div>
      <template #footer>
        <ElButton @click="transferVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="submitTransfer">确定转交</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="addSignVisible" title="加签" width="460px">
      <div class="rollback-form">
        <div v-if="addSignModes.length > 1" class="rollback-form__item">
          <label>加签方式</label>
          <ElRadioGroup v-model="addSignMode">
            <ElRadio v-for="m in addSignModes" :key="m" :value="m">
              {{ ADD_SIGN_MODE_VIEW[m].label }}
            </ElRadio>
          </ElRadioGroup>
          <p class="rollback-form__tip">{{ addSignModeTip }}</p>
        </div>
        <p v-else class="rollback-form__tip">{{ addSignModeTip }}</p>

        <div class="rollback-form__item">
          <label>加签给</label>
          <ElSelect
            v-model="addSignAssignees"
            class="w-full"
            multiple
            filterable
            placeholder="选择要加进来的人"
          >
            <ElOption v-for="c in addSignCandidates" :key="c.id" :label="c.name" :value="c.id" />
          </ElSelect>
          <p class="rollback-form__tip">
            可选范围在流程里按节点设定。加签人看到的字段范围与你一致，且不能再次加签。
          </p>
        </div>

        <div class="rollback-form__item">
          <label>加签说明</label>
          <ElInput
            v-model="addSignComment"
            type="textarea"
            :rows="3"
            placeholder="说明一下为什么加签（选填）"
          />
        </div>

        <div v-if="signatureConfig.enabled" class="rollback-form__item">
          <label>{{ signatureLabel }}</label>
          <SignaturePad ref="addSignPad" />
        </div>
      </div>
      <template #footer>
        <ElButton @click="addSignVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="submitAddSign">确定加签</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="decisionVisible" :title="jdy2DecisionText(DECISION_VIEW[decisionAction], 'title')" width="460px"><!-- jdy2-r4: dialog texts -->
      <div class="rollback-form">
        <div class="rollback-form__item">
          <label>{{ jdy2DecisionText(DECISION_VIEW[decisionAction], 'label') }}</label>
          <ElInput v-model="decisionComment" type="textarea" :rows="3" :placeholder="jdy2Kind.kind === 'approve' ? '审批意见' : jdy2Kind.commentPlaceholder" />
        </div>

        <div v-if="signatureConfig.enabled" class="rollback-form__item">
          <label>{{ signatureLabel }}</label>
          <SignaturePad ref="decisionPad" />
        </div>
      </div>
      <template #footer>
        <ElButton @click="decisionVisible = false">取消</ElButton>
        <ElButton type="primary" :loading="acting" @click="submitDecision">确定</ElButton>
      </template>
    </ElDialog>
  </AppShell>
</template>

<style scoped lang="scss">
.detail {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 16px;
  align-items: start;

  @media (max-width: 1100px) {
    grid-template-columns: 1fr;
  }

  &__toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 16px;
  }

  &__section-title {
    font-size: 15px;
    font-weight: 600;
  }

  &__doc-title {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 18px;
    font-size: 18px;
    font-weight: 700;
  }

  &__doc-heading {
    display: inline-flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 6px 8px;
    min-width: 0;
  }

  &__doc-name {
    font-size: 18px;
    font-weight: 700;
    color: var(--el-text-color-primary);
  }

  &__doc-sep {
    flex-shrink: 0;
    color: var(--el-text-color-placeholder);
  }

  &__doc-node {
    font-size: 14px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}

.side-block {
  margin-bottom: 18px;
  padding-bottom: 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);

  &__title {
    margin-bottom: 10px;
    font-size: 14px;
    font-weight: 600;
  }
}

.side-kv {
  display: flex;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 8px;
  font-size: 13px;

  span {
    color: var(--el-text-color-secondary);
  }

  b {
    font-weight: 500;
    text-align: right;
  }
}

.side-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
  align-items: center;
}

.rollback-form {
  display: flex;
  flex-direction: column;
  gap: 16px;

  &__item {
    display: flex;
    flex-direction: column;
    gap: 8px;

    > label {
      font-size: 13px;
      font-weight: 600;
      color: var(--el-text-color-primary);
    }
  }

  &__radio {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 8px;
  }

  &__tip {
    margin: 0;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-secondary);
  }
}
</style>
