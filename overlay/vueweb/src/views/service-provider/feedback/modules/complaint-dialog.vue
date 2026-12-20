<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElEmpty, ElForm, ElFormItem, ElInput, ElMessage, ElOption, ElOptionGroup, ElSelect } from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type { Complaint, ComplaintTarget, ComplaintTargets } from '@/service/api/partner-score';
import { PartnerScoreApiError, createComplaint, errorText, fetchComplaintTargets } from '@/service/api/partner-score';
import type { UploadedFile } from './complaint-text';
import { EMPTY_TEXT, TYPE_TEXT, targetText } from './complaint-text';
import EvidenceUpload from './evidence-upload.vue';

/**
 * 发起投诉。能投诉谁由后端给（只有本企业合作过、且当前这个人管得着的），前端不自己判断；
 * 同一家服务商的同类问题已有处理中的投诉时，不让重复提交，引导去看进度。
 */
defineOptions({ name: 'ComplaintDialog' });
const props = defineProps<{ modelValue: boolean; /** 预选的对象 coop:<id> / delegation:<id> */ preset?: string }>();
const emit = defineEmits<{ 'update:modelValue': [boolean]; submitted: [Complaint]; view: [string] }>();

const MIN = 10;
const loading = ref(false);
const loadError = ref('');
const targets = ref<ComplaintTarget[]>([]);
const emptyReason = ref<ComplaintTargets['empty_reason']>(null);
const saving = ref(false);
const uploading = ref(false);
const form = reactive({ target: '', type: '' as Api.PartnerScore.ComplaintType | '', content: '', files: [] as UploadedFile[] });

const selected = computed(() => targets.value.find((t) => t.target === form.target));
/** 处理中的同类投诉 */
const openNo = computed(() => selected.value?.open_complaints.find((c) => c.type === form.type)?.complaint_no ?? '');
/** 同一家服务商的几次合作归到一组 */
const groups = computed(() => {
  const m = new Map<number, { name: string; items: ComplaintTarget[] }>();
  targets.value.forEach((t) => {
    if (!m.has(t.subject_id)) m.set(t.subject_id, { name: t.partner_name, items: [] });
    m.get(t.subject_id)!.items.push(t);
  });
  return [...m.entries()];
});

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    const r = await fetchComplaintTargets();
    targets.value = r.items;
    emptyReason.value = r.empty_reason;
    if (props.preset && r.items.some((t) => t.target === props.preset)) form.target = props.preset;
    else if (r.items.length === 1) form.target = r.items[0].target;
  } catch (e) {
    loadError.value = errorText(e, '暂时打不开，请稍后再试');
  } finally {
    loading.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    if (!open) return;
    Object.assign(form, { target: '', type: '', content: '', files: [] });
    targets.value = [];
    emptyReason.value = null;
    void load();
  },
  { immediate: true }
);

function goView(no: string) {
  emit('update:modelValue', false);
  emit('view', no);
}

async function submit() {
  if (saving.value) return;
  if (!form.target) return void ElMessage.warning('请选择要投诉的服务商');
  if (!form.type) return void ElMessage.warning('请选择遇到了什么问题');
  if (form.content.trim().length < MIN) return void ElMessage.warning(`请把情况写清楚，至少 ${MIN} 个字`);
  if (uploading.value) return void ElMessage.warning('附件还在上传，请稍等');
  saving.value = true;
  try {
    const c = await createComplaint({ target: form.target, type: form.type, content: form.content.trim(), evidence: form.files.map((f) => f.id) });
    ElMessage.success('投诉已提交，平台会在 2 个工作日内答复');
    emit('update:modelValue', false);
    emit('submitted', c);
  } catch (e) {
    // 同事刚提交过同一件事：直接带去看那一张
    const no = e instanceof PartnerScoreApiError && e.code === 'DUPLICATE' ? (e.data as { complaint_no?: string } | undefined)?.complaint_no : '';
    if (no) {
      ElMessage.info('你的企业已经投诉过这件事，正在处理中');
      goView(no);
    } else {
      handlePartnerError(e, '提交失败');
    }
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    title="发起投诉"
    width="min(580px, 94vw)"
    :close-on-click-modal="false"
    destroy-on-close
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div v-loading="loading" class="complaint-dialog">
      <ElAlert v-if="loadError" type="error" :closable="false" show-icon :title="loadError">
        <ElButton link type="primary" @click="load">重新加载</ElButton>
      </ElAlert>
      <ElEmpty v-else-if="!loading && !targets.length" :image-size="80" :description="EMPTY_TEXT[emptyReason ?? 'NO_RELATION']" />
      <ElForm v-else label-position="top" @submit.prevent>
        <ElFormItem label="要投诉哪家服务商" required>
          <ElSelect v-model="form.target" filterable placeholder="选择合作过的服务商" style="width: 100%">
            <template #label>{{ selected ? `${selected.partner_name}（${targetText(selected)}）` : '' }}</template>
            <ElOptionGroup v-for="[id, g] in groups" :key="id" :label="g.name">
              <ElOption v-for="t in g.items" :key="t.target" :value="t.target" :label="`${t.partner_name}（${targetText(t)}）`">{{ targetText(t) }}</ElOption>
            </ElOptionGroup>
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="遇到了什么问题" required>
          <ElSelect v-model="form.type" placeholder="选一个最接近的" style="width: 100%">
            <ElOption v-for="(v, k) in TYPE_TEXT" :key="k" :label="v" :value="k" />
          </ElSelect>
        </ElFormItem>
        <ElAlert v-if="openNo" type="warning" :closable="false" show-icon title="这个问题已经投诉过，正在处理中。有新情况请到那张单子里补充。" class="mb-12px">
          <ElButton link type="primary" @click="goView(openNo)">去看进度</ElButton>
        </ElAlert>
        <template v-else>
          <ElFormItem label="事情经过" required>
            <ElInput
              v-model="form.content"
              type="textarea"
              :rows="5"
              maxlength="2000"
              show-word-limit
              placeholder="什么时候、发生了什么、你希望怎么解决"
            />
          </ElFormItem>
          <ElFormItem label="附件（选填，有截图或合同更容易核实）">
            <EvidenceUpload v-model="form.files" @busy="uploading = $event" />
          </ElFormItem>
          <p class="notice">提交后平台在 2 个工作日内决定是否受理。受理后，服务商能看到你写的内容和附件，请不要写密码等敏感信息。</p>
        </template>
      </ElForm>
    </div>
    <template #footer>
      <ElButton @click="emit('update:modelValue', false)">{{ targets.length ? '取消' : '关闭' }}</ElButton>
      <ElButton v-if="targets.length" type="primary" :loading="saving" :disabled="Boolean(openNo) || uploading" @click="submit">提交投诉</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.complaint-dialog {
  min-height: 120px;
}
.notice {
  margin: 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}
</style>
