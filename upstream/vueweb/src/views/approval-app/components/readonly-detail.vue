<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { Share } from '@element-plus/icons-vue';
import {
  type ApprovalRuntimeInstance,
  extractApprovalRuntimeError,
  fetchApprovalInstance,
  fetchApprovalStatesByForms,
  markCcTaskRead,
  revokeApprovalInstance,
} from '@/service/api/approval-runtime';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import type { FormSchema } from '@/views/form-designer/types/schema';
import AppShell from '../components/app-shell.vue';
import ApprovalFormView from '../components/approval-form-view.vue';
import DocgenLinksPanel from '@/views/docgen/links-panel.vue';
import StatusBadge from '../components/status-badge.vue';
import ApprovalTimeline from '../components/approval-timeline.vue';
import {
  collectHiddenFieldIds,
  formatApprovalFlowVersion,
  loadApprovalColumnNames,
  loadApprovalFormSchema,
  resolveApprovalListHeading,
  schemaCacheKey,
} from '../utils/form-display';
import { formatApprovalDateTime } from '../utils/datetime';
import { pendingHandlerIds } from '../utils/pending-handlers';
import { approvalResultLabel, buildApprovalTimeline } from '../utils/timeline';
import Jdy2NotifyProgress from '@/jdy2/approval/notify-progress.vue'; // jdy2-r4: readonly import

/**
 * 我发起的 / 我的已办 / 抄送我的 共用的详情页。
 *
 * 除一种情况外都是只读：单子被退回给发起人时，他要能在这儿直接改完重新提交——
 * 退回的意义就在于此，只标个状态让他自己去数据管理里找，等于没有入口。
 */
defineOptions({ name: 'ApprovalAppReadonlyDetail' });

const props = withDefaults(
  defineProps<{
    pageTitle?: string;
    listPath?: string;
    mode?: 'initiated' | 'done' | 'cc';
  }>(),
  {
    pageTitle: '审批详情',
    listPath: '/approval-app/initiated',
    mode: 'initiated',
  },
);

const route = useRoute();
const router = useRouter();
const loading = ref(false);
const instance = ref<ApprovalRuntimeInstance | null>(null);
const formSchema = ref<FormSchema | null>(null);
const userNameMap = ref<Map<number, string>>(new Map());
const columnName = ref('');
const instanceId = computed(() => Number(route.query.id || 0));
const systemId = computed(() => Number(route.query.systemId || 0));
const resolvedSystemId = computed(() =>
  systemId.value > 0 ? systemId.value : Number(instance.value?.system_id || 0),
);
const resolvedColumnId = computed(() => Number(instance.value?.column_id || 0));

const routeTaskId = computed(() => Number(route.query.taskId || 0));

const myTask = computed(() => {
  if (!routeTaskId.value) return null;
  return instance.value?.tasks?.find((t) => t.id === routeTaskId.value) || null;
});

const currentNodeName = computed(() => {
  const nodeId = instance.value?.current_node_id;
  const run = instance.value?.node_runs?.find((n) => n.node_id === nodeId);
  if (run?.node_name) return run.node_name;
  if (instance.value?.status === 'approved') return '流程结束';
  if (instance.value?.status === 'rejected') return '已拒绝';
  return nodeId || '-';
});

/**
 * 字段属性是「审批人在该节点看到什么」的配置，只在从待办/抄送任务进来时生效；
 * 发起人查看自己提交的数据（无 taskId）不受限制。
 */
const hiddenFieldIds = computed(() => {
  const declared = instance.value?.hidden_field_ids;
  if (declared) return new Set(declared);
  return collectHiddenFieldIds(instance.value?.flow_snapshot, myTask.value?.node_id);
});

const heading = computed(() => {
  let nodeName = '';
  if (props.mode === 'done' || props.mode === 'cc') {
    nodeName = myTask.value?.node_name || currentNodeName.value;
  } else {
    nodeName = currentNodeName.value;
  }
  if (nodeName === '-') nodeName = '';
  return resolveApprovalListHeading({
    columnName: columnName.value,
    nodeName,
    fallbackTitle:
      instance.value?.form_instance_id || `审批 #${instance.value?.id || instanceId.value}`,
  });
});

const title = computed(() => heading.value.title);

/** 该实例发起时所用的流程版本，与设计器里的版本号一致 */
const flowVersion = computed(() => formatApprovalFlowVersion(instance.value?.flow_version));

const timeline = computed(() => buildApprovalTimeline(instance.value, userNameMap.value));

const pendingHandlerNames = computed(() => {
  const ids = pendingHandlerIds(instance.value);
  if (ids.length === 0) return '-';
  return ids.map((id) => formatPlatformUserName(userNameMap.value, id)).join('、');
});

/**
 * 抄送打开即已读。
 *
 * 不等它、也不报它的错：知会内容已经在屏幕上了，标记没写成不该让人看到一个红条，
 * 更不该拦住渲染。真失败了下次打开会再标一次，读取时刻只认第一次写进去的那个。
 */
function markReadIfCc(sid: number): void {
  if (props.mode !== 'cc' || !routeTaskId.value) return;

  markCcTaskRead({ taskId: routeTaskId.value, systemId: sid }).catch(() => {});
}

async function load(): Promise<void> {
  if (!instanceId.value) return;
  loading.value = true;
  try {
    const [inst, names] = await Promise.all([
      fetchApprovalInstance(
        instanceId.value,
        systemId.value > 0 ? systemId.value : undefined,
        routeTaskId.value,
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
    markReadIfCc(sid);
    await checkSuperseded(sid);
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
 * 这条实例已被同一张表单更新的实例取代。
 *
 * 撤回后重新提交会另起一条实例，旧的这条永远停在已撤回；后端只认最新那条放行，
 * 这里再给修改入口，点了只会得到「已锁定」。
 */
const superseded = ref(false);

async function checkSuperseded(sid: number): Promise<void> {
  superseded.value = false;
  const inst = instance.value;
  const status = inst?.status;
  if (props.mode !== 'initiated' || !inst || sid <= 0) return;
  if (status !== 'returned' && status !== 'revoked') return;
  try {
    const [latest] = await fetchApprovalStatesByForms({
      systemId: sid,
      formInstanceIds: [String(inst.form_instance_id)],
    });
    superseded.value = Boolean(latest) && Number(latest.instance_id) !== Number(inst.id);
  } catch {
    // 查不到就按原样给入口，是否放行由后端按最新实例判
  }
}

/**
 * 发起人整表改的两种情形：被退回、以及自己撤回过。
 * 字段授权是给审批人用的，不套在发起人身上。
 */
const canEditByInitiator = computed(() => {
  if (props.mode !== 'initiated' || superseded.value) return false;
  const status = instance.value?.status;
  return status === 'returned' || status === 'revoked';
});

/** 撤回过的单子重新提交是另起一条审批，和退回的接着走不是一回事 */
const isRevoked = computed(() => instance.value?.status === 'revoked');

/** 节点解析不出审批人，流程停在半路；此时没有任何人能推动它 */
const isPaused = computed(() => instance.value?.status === 'paused');

/** jdy2-p4：停在条件分支上和找不到审批人是两回事，说清楚该怎么办 */
const pausedHint = computed(() =>
  instance.value?.node_runs?.some(
    (run) => run.node_type === 'condition' && run.node_id === instance.value?.current_node_id,
  )
    ? '单据内容不符合条件分支里的任何一种情况，流程停在这一步。管理员可以在「流转设置」里给它选一条路，或者退回给发起人；发起人也可以撤回后修改内容重新提交。'
    : '当前节点没有解析出可用的审批人，流程停在这一步。可撤回后重新提交，或联系管理员调整流转设置。',
);

/** 撤回入口只给发起人，且要流程设置里开了撤回、当前进度还允许 */
const canRevoke = computed(() => props.mode === 'initiated' && instance.value?.can_revoke === true);

const formView = ref<InstanceType<typeof ApprovalFormView> | null>(null);
const saving = ref(false);

function extractFormSaveError(e: unknown): string {
  const err = e as { response?: { data?: { message?: string } }; message?: string };
  return err.response?.data?.message || err.message || '请求失败';
}

async function onSaveDraft(): Promise<void> {
  if (!formView.value?.dirty) {
    ElMessage.info('表单没有改动');
    return;
  }
  saving.value = true;
  try {
    await formView.value.saveEdits();
    ElMessage.success('已保存');
  } catch (e) {
    ElMessage.error(`保存失败：${extractFormSaveError(e)}`);
  } finally {
    saving.value = false;
  }
}

async function onResubmit(): Promise<void> {
  saving.value = true;
  try {
    // 带 submit_mode 才会接着原实例往下走；不带只是存一下数据，流程还停在退回态
    await formView.value?.saveEdits('submit');
    ElMessage.success('已重新提交');
    // 撤回后重新提交会另起一条实例，留在这条已作废的详情上没有意义
    if (isRevoked.value) {
      router.push(props.listPath);
      return;
    }
    await load();
  } catch (e) {
    ElMessage.error(`重新提交失败：${extractFormSaveError(e)}`);
  } finally {
    saving.value = false;
  }
}

async function onRevoke(): Promise<void> {
  const { value } = await ElMessageBox.prompt('撤回后单子作废，可修改后重新提交', '撤回', {
    confirmButtonText: '确定撤回',
    cancelButtonText: '取消',
    inputPlaceholder: '撤回原因（可选）',
    inputValue: '',
  }).catch(() => ({ value: null }) as { value: string | null });
  if (value === null) return;

  saving.value = true;
  try {
    await revokeApprovalInstance({
      instanceId: instanceId.value,
      comment: value || undefined,
      systemId: resolvedSystemId.value > 0 ? resolvedSystemId.value : undefined,
    });
    ElMessage.success('已撤回');
    await load();
  } catch (e) {
    ElMessage.error(`撤回失败：${extractApprovalRuntimeError(e)}`);
  } finally {
    saving.value = false;
  }
}

function goList(): void {
  router.push(props.listPath);
}

watch(instanceId, load);
onMounted(load);
</script>

<template>
  <AppShell :title="pageTitle">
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
          <StatusBadge v-if="mode === 'initiated'" :status="instance?.status || ''" />
          <ElTag v-else size="small" type="primary" effect="light">审批</ElTag>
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
        <ElAlert
          v-if="superseded"
          class="mb-12px"
          type="info"
          :closable="false"
          show-icon
          title="该单据已重新提交"
          description="这是撤回前的审批记录，仅作留档；最新进度请在「我发起的」列表中查看。"
        />
        <!-- 暂停只有一个徽标的话，发起人看到的是一张停住又没人处理的单子，不知道为什么、也不知道该做什么 -->
        <ElAlert
          v-if="isPaused"
          class="mb-12px"
          type="warning"
          :closable="false"
          show-icon
          title="流程已暂停"
          :description="pausedHint"
        />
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
          :edit-all="canEditByInitiator"
        />
        <div v-if="canEditByInitiator && instance" class="detail__resubmit">
          <ElButton :loading="saving" @click="onSaveDraft">保存修改</ElButton>
          <ElButton type="primary" :loading="saving" @click="onResubmit">
            {{ isRevoked ? '重新提交审批' : '重新提交' }}
          </ElButton>
        </div>
        <div v-else-if="canRevoke && instance" class="detail__resubmit">
          <ElButton :loading="saving" @click="onRevoke">撤回</ElButton>
        </div>
      </ElCard>

      <ElCard shadow="never" class="detail__side card-wrapper">
        <div class="detail__section-title mb-12px">
          {{ mode === 'cc' ? '抄送内容' : '审批内容' }}
        </div>

        <div class="side-block">
          <div class="side-block__title">
            {{ mode === 'done' ? '处理摘要' : mode === 'cc' ? '只读信息' : '流程摘要' }}
          </div>
          <div class="side-kv">
            <span>标题</span>
            <b>{{ title }}</b>
          </div>
          <div v-if="mode === 'done'" class="side-kv">
            <span>处理节点</span>
            <b>{{ myTask?.node_name || currentNodeName }}</b>
          </div>
          <div v-else class="side-kv">
            <span>当前节点</span>
            <b>{{ currentNodeName }}</b>
          </div>
          <div class="side-kv">
            <span>流程版本</span>
            <b>{{ flowVersion || '-' }}</b>
          </div>
          <div v-if="mode === 'done'" class="side-kv">
            <span>审批结果</span>
            <b class="result">{{ approvalResultLabel(myTask?.action) }}</b>
          </div>
          <div v-if="mode !== 'done'" class="side-kv">
            <span>流程状态</span>
            <StatusBadge :status="instance?.status || ''" />
          </div>
          <div v-if="mode === 'initiated'" class="side-kv">
            <span>当前处理人</span>
            <b>{{ pendingHandlerNames }}</b>
          </div>
          <div v-if="mode === 'done'" class="side-kv">
            <span>完成时间</span>
            <b>{{ formatApprovalDateTime(myTask?.completed_at || instance?.ended_at) }}</b>
          </div>
        </div>

        <!-- jdy2-r4: readonly progress -->
        <Jdy2NotifyProgress
          :instance="instance"
          :user-name-map="userNameMap"
          :can-remind="mode === 'initiated'"
          :system-id="resolvedSystemId"
          @reminded="load"
        />

        <div class="side-block side-block--last">
          <div class="side-block__title">审批轨迹</div>
          <ApprovalTimeline :items="timeline" />
        </div>
      </ElCard>
    </div>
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

  &__resubmit {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid var(--el-border-color-lighter);
  }
}

.side-block {
  margin-bottom: 18px;
  padding-bottom: 12px;
  border-bottom: 1px solid var(--el-border-color-lighter);

  &--last {
    margin-bottom: 0;
    padding-bottom: 0;
    border-bottom: 0;
  }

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

  .result {
    color: var(--el-color-danger);
  }
}
</style>
