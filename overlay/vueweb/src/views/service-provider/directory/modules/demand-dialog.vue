<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSwitch,
  ElTag,
  ElUpload,
} from 'element-plus';
import type { UploadRequestOptions } from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import { uploadOssFile } from '@/service/api/oss';
import type { Dicts, PartnerCard } from '@/service/api/partner-coop';
import { createDemand } from '@/service/api/partner-coop';

/**
 * 发起合作 = 填需求单（P3 §2.1）。定向发给 1–3 家服务商（各自 48 小时内答复，周末不计），或公开发布到公海池让服务商来领。
 * 每家企业同时待答复的申请不超过 10 个；被拒 30 天内不能再向同一家发起——这些都由后端判，前端只显示后端返回的原因。
 * 联系方式默认「合作成立后才给服务商看」，可以关掉（关掉后服务商只能通过平台对话联系）。
 */
defineOptions({ name: 'CoopDemandDialog' });

const props = defineProps<{ modelValue: boolean; partners: PartnerCard[]; dicts: Dicts | null }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'created', coopIds: number[]): void }>();

const form = reactive({
  type_code: '',
  title: '',
  budget_band: '',
  period: [] as string[],
  description: '',
  contact_name: '',
  contact_mobile: '',
  contact_email: '',
  share_contact_on_accept: true,
  visibility: 'directed' as 'directed' | 'public',
  files: [] as { id: string; name: string }[],
});
const saving = ref(false);

const targets = computed(() => props.partners.slice(0, 3));

watch(
  () => props.modelValue,
  v => {
    if (v) form.visibility = props.partners.length ? 'directed' : 'public';
  },
);

async function upload(opts: UploadRequestOptions) {
  if (form.files.length >= 5) {
    ElMessage.warning('附件最多 5 个');
    return;
  }
  try {
    const rec = await uploadOssFile(opts.file, 'partner-demand', { visibility: 'private' });
    form.files.push({ id: String(rec.id), name: opts.file.name });
  } catch (e) {
    handlePartnerError(e, '上传失败');
  }
}

async function submit() {
  if (!form.type_code || !form.budget_band) {
    ElMessage.warning('请选择需求类型和预算区间');
    return;
  }
  if (form.description.trim().length < 20) {
    ElMessage.warning('需求描述至少 20 字');
    return;
  }
  saving.value = true;
  try {
    const r = await createDemand({
      type_code: form.type_code,
      title: form.title || undefined,
      budget_band: form.budget_band,
      expect_start: form.period[0] || null,
      expect_end: form.period[1] || null,
      description: form.description.trim(),
      attachment_file_ids: form.files.map(f => f.id),
      contact_name: form.contact_name || undefined,
      contact_mobile: form.contact_mobile || undefined,
      contact_email: form.contact_email || undefined,
      share_contact_on_accept: form.share_contact_on_accept,
      visibility: form.visibility,
      partner_subject_ids: form.visibility === 'directed' ? targets.value.map(p => p.subject_id) : [],
    });
    if (r.contact_hint) ElMessage.info('提示：需求描述里含联系方式，服务商在合作建立前看不到这些内容的原文');
    ElMessage.success(form.visibility === 'public' ? '已公开发布到服务商公海池' : `已发给 ${r.cooperations.length} 家服务商，等待答复`);
    emit('created', r.cooperations.map(c => c.cooperation_id));
    emit('update:modelValue', false);
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog :model-value="modelValue" title="发起合作" width="640px" @update:model-value="v => emit('update:modelValue', v)">
    <ElForm label-width="110px">
      <ElFormItem label="发送方式">
        <ElRadioGroup v-model="form.visibility">
          <ElRadioButton value="directed" :disabled="!partners.length">定向发给所选服务商</ElRadioButton>
          <ElRadioButton value="public">公开发布（进公海池）</ElRadioButton>
        </ElRadioGroup>
      </ElFormItem>
      <ElFormItem v-if="form.visibility === 'directed'" label="服务商">
        <ElTag v-for="p in targets" :key="p.subject_id" class="dd-tag">{{ p.name }}</ElTag>
        <span v-if="partners.length > 3" class="pp-muted">一次最多发给 3 家，已取前 3 家</span>
      </ElFormItem>
      <ElFormItem label="需求类型" required>
        <ElSelect v-model="form.type_code" placeholder="请选择">
          <ElOption v-for="d in dicts?.demand_type ?? []" :key="d.code" :label="d.name" :value="d.code" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="标题">
        <ElInput v-model="form.title" maxlength="100" placeholder="可选，例如：车间设备巡检系统" />
      </ElFormItem>
      <ElFormItem label="预算区间" required>
        <ElSelect v-model="form.budget_band" placeholder="请选择">
          <ElOption v-for="d in dicts?.price_band ?? []" :key="d.code" :label="d.name" :value="d.code" />
        </ElSelect>
      </ElFormItem>
      <ElFormItem label="期望周期">
        <ElDatePicker v-model="form.period" type="daterange" value-format="YYYY-MM-DD" start-placeholder="开始" end-placeholder="结束" />
      </ElFormItem>
      <ElFormItem label="需求描述" required>
        <ElInput v-model="form.description" type="textarea" :rows="5" maxlength="2000" show-word-limit placeholder="20–2000 字：现状、目标、范围、时间要求" />
      </ElFormItem>
      <ElFormItem label="附件">
        <ElUpload :show-file-list="false" :http-request="upload">
          <ElButton size="small">上传附件（≤5 个）</ElButton>
        </ElUpload>
        <div class="dd-files">
          <ElTag v-for="(f, i) in form.files" :key="f.id" closable @close="form.files.splice(i, 1)">{{ f.name }}</ElTag>
        </div>
      </ElFormItem>
      <ElFormItem label="对接人">
        <ElInput v-model="form.contact_name" maxlength="64" placeholder="姓名" class="dd-half" />
        <ElInput v-model="form.contact_mobile" maxlength="32" placeholder="手机" class="dd-half" />
      </ElFormItem>
      <ElFormItem label="合作邮箱">
        <ElInput v-model="form.contact_email" maxlength="128" placeholder="可选，用于接收合作进展邮件" />
      </ElFormItem>
      <ElFormItem label="成立后公开">
        <ElSwitch v-model="form.share_contact_on_accept" />
        <span class="pp-muted dd-hint">合作成立后才把对接人手机、邮箱给服务商；成立前一律打码</span>
      </ElFormItem>
    </ElForm>
    <ElAlert v-if="form.visibility === 'directed'" type="info" :closable="false" title="每家服务商需在 48 小时内答复（周末不计）；超时未答复会自动关闭，你可以再找别家。" />
    <template #footer>
      <ElButton @click="emit('update:modelValue', false)">取消</ElButton>
      <ElButton type="primary" :loading="saving" @click="submit">提交</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.dd-tag {
  margin-right: 6px;
}

.dd-files {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-left: 8px;
}

.dd-half {
  width: 48%;
  margin-right: 2%;
}

.dd-hint {
  margin-left: 8px;
  font-size: 12px;
}
</style>
