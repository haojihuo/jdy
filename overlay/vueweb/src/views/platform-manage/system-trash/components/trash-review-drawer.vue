<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDrawer, ElMessage } from 'element-plus';
import { AdminReviewPanel, type ReviewAction, type ReviewChange } from '@/components/admin-review';
import { createTrashReviewApi, retryTrashRequest } from '@/service/api/system-trash';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type TrashRow, execFailure } from '../system-trash-model';

/** 审批进度：row 为空 = 全部「找回 / 延长」的单子；有 row = 只看这一条留底。复核、拒绝、撤回沿用客户运维单的双审组件 */
const props = defineProps<{ row: TrashRow | null; canApprove: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const visible = defineModel<boolean>({ required: true });

const trashId = computed(() => props.row?.trash_id ?? null);
const companyId = computed(() => props.row?.company_id ?? null);
const api = computed(() => {
  const base = createTrashReviewApi(trashId.value);
  if (props.canApprove) return base;
  // 没有复核权限的人只看进度；自己提交的仍可撤回
  return {
    ...base,
    async list(...args: Parameters<typeof base.list>) {
      const r = await base.list(...args);
      return { ...r, items: r.items.map((c) => ({ ...c, actions: { ...c.actions, approve: false, reject: false } })) };
    },
  };
});

const panel = ref<InstanceType<typeof AdminReviewPanel> | null>(null);
const failed = ref<{ change: ReviewChange; reason: string; retryable: boolean }[]>([]);
const retrying = ref<number | string | null>(null);

async function loadFailed() {
  const target = api.value;
  const cid = companyId.value;
  try {
    const r = await target.list('history', 200, cid);
    // 留底编号每家企业各自从 1 开始，企业也要对上
    if (target !== api.value || cid !== companyId.value) return;
    // 看单条时只看最近一次的结果；看全部时只留还能重试的，免得一直挂着旧单
    const items = trashId.value === null ? r.items : r.items.slice(0, 1);
    failed.value = items.flatMap((change) => {
      const f = execFailure(change);
      return f && (trashId.value !== null || f.retryable) ? [{ change, ...f }] : [];
    });
  } catch {
    failed.value = []; // 处理记录读不到时，下面的面板自己会报错
  }
}

watch(
  [visible, api],
  ([open]) => {
    failed.value = [];
    if (open) void loadFailed();
  },
  { immediate: true },
);

function onChanged(_action: ReviewAction, change: ReviewChange) {
  const f = execFailure(change);
  if (f) ElMessage.error(`复核通过了，但没有执行成功。${f.reason}`);
  void loadFailed();
  emit('changed');
}

async function retry(change: ReviewChange) {
  if (retrying.value !== null) return;
  retrying.value = change.id;
  try {
    const f = execFailure(await retryTrashRequest(change.id));
    if (f) ElMessage.error(f.reason);
    else ElMessage.success('已执行');
    await Promise.all([loadFailed(), panel.value?.reload()]);
    emit('changed');
  } catch (e) {
    if ((e as Error)?.message !== 'cancelled') ElMessage.error(jdy2ErrorMessage(e, '重试没有成功'));
  } finally {
    retrying.value = null;
  }
}
</script>

<template>
  <ElDrawer v-model="visible" :title="row ? `审批进度：${row.name ?? '（没有名称）'}` : '找回和延长的审批'" size="min(720px, 100vw)" append-to-body destroy-on-close>
    <ElAlert v-for="f in failed" :key="f.change.id" type="warning" :closable="false" class="mb-8px" :title="`${f.change.title}：审批通过了，但没有执行成功`">
      <div class="break-words">{{ f.reason }}</div>
      <ElButton v-if="f.retryable && canApprove" size="small" class="mt-4px" :loading="retrying === f.change.id" @click="retry(f.change)">再执行一次</ElButton>
    </ElAlert>
    <AdminReviewPanel ref="panel" :api="api" :subject-id="companyId" title="等待复核" empty-text="没有等待复核的申请" @changed="onChanged" />
  </ElDrawer>
</template>
