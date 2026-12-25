<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDrawer } from 'element-plus';
import { AdminReviewPanel, type ReviewChange } from '@/components/admin-review';
import { createCaseReviewApi, createReleaseReviewApi, fetchBatches } from '@/service/api/data-release';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';
import { type BatchRow, batchKindText } from '../data-release-model';
import BatchDetail from './batch-detail.vue';

/** 等批准的单子：规则、批次、恢复运行一栏；单家动作（客户运维单）一栏。批次单上面先列出每家和数据量 */
const props = defineProps<{ canApprove: boolean; canApproveCase: boolean; showCase: boolean }>();
const emit = defineEmits<{ changed: [] }>();
const visible = defineModel<boolean>({ required: true });

const ruleApi = computed(() => createReleaseReviewApi(props.canApprove));
const caseApi = computed(() => createCaseReviewApi(props.canApproveCase));
const batches = ref<{ change: ReviewChange; batch: BatchRow | null }[]>([]);
const batchError = ref('');

async function loadBatches() {
  batchError.value = '';
  try {
    const pending = (await ruleApi.value.list('pending', 50)).items.filter((c) => c.meta.kind === 'batch');
    if (!pending.length) {
      batches.value = [];
      return;
    }
    const found: BatchRow[] = [];
    for (let page = 1; page <= 10; page += 1) {
      const r = await fetchBatches({ page });
      found.push(...r.items);
      if (!r.items.length || found.length >= r.total) break;
    }
    batches.value = pending.map((change) => ({ change, batch: found.find((b) => b.id === Number(change.meta.batch_id)) ?? null }));
  } catch (e) {
    batches.value = [];
    batchError.value = jdy2ErrorMessage(e, '名单明细没有加载出来');
  }
}
watch(visible, (open) => {
  if (open) void loadBatches();
});
function onChanged() {
  void loadBatches();
  emit('changed');
}
</script>

<template>
  <ElDrawer v-model="visible" title="等批准的单子" size="min(760px, 100vw)" append-to-body destroy-on-close>
    <ElAlert v-if="batchError" class="mb-12px" type="error" :closable="false" :title="`${batchError}，看清名单之前请不要批准。`"><ElButton size="small" @click="loadBatches">重新加载</ElButton></ElAlert>
    <section v-for="b in batches" :key="b.change.id" class="mb-16px">
      <ElAlert
        class="mb-8px"
        type="error"
        :closable="false"
        :title="b.batch ? `${b.batch.batch_no}：批准后将对下面 ${b.batch.items.length} 家企业${batchKindText(b.batch.kind)}${b.batch.kind === 'PURGE' ? '，无法恢复' : ''}` : `${b.change.title}：没有找到名单明细，请先不要批准`"
      />
      <BatchDetail v-if="b.batch" :items="b.batch.items" />
    </section>
    <AdminReviewPanel :api="ruleApi" title="规则、名单、恢复运行" empty-text="没有等批准的单子" @changed="onChanged" />
    <AdminReviewPanel v-if="showCase" class="mt-20px" :api="caseApi" title="单家企业的延长、暂停、恢复、放行" empty-text="没有等批准的单子" @changed="onChanged" />
  </ElDrawer>
</template>
