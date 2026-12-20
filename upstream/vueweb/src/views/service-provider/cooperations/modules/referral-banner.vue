<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElMessage, ElTag } from 'element-plus';
import { handlePartnerError } from '@/components/partner';
import type { CompanyReferral } from '@/service/api/partner-referral';
import { fetchCompanyReferral, fmtTime, requestReferralChange } from '@/service/api/partner-referral';

/**
 * 「我的服务商」顶部：推荐服务商（PR 包，方案 18 §3.4 / 契约 19 D4）。
 *   有推荐归属时显示「推荐服务商：XX」；超管可「申请更换」——进平台双人审核，企业不能自己解除。
 *   没有归属或接口不可用（推广未上线）时整块不显示。
 */
defineOptions({ name: 'ReferralBanner' });

const info = ref<CompanyReferral | null>(null);
const open = ref(false);
const reason = ref('');
const saving = ref(false);

async function load() {
  try {
    info.value = await fetchCompanyReferral();
  } catch {
    info.value = null;
  }
}

async function submit() {
  if (reason.value.trim().length < 4) {
    ElMessage.warning('请写明更换原因（至少 4 个字）');
    return;
  }
  saving.value = true;
  try {
    await requestReferralChange(reason.value.trim());
    ElMessage.success('已提交，平台审核后会通知你');
    open.value = false;
    reason.value = '';
    load();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div v-if="info?.binding" class="rb">
    <span>
      推荐服务商：<strong>{{ info.binding.partner_name }}</strong>
      <span class="rb__sub">（{{ fmtTime(info.binding.bound_at) }} 通过服务商推广链接注册）</span>
    </span>
    <ElTag v-if="info.pending_request" type="warning" size="small">更换申请审核中</ElTag>
    <ElTag v-else-if="info.last_request?.status === 'REJECTED'" type="info" size="small">上次更换申请未通过{{ info.last_request.note ? `：${info.last_request.note}` : '' }}</ElTag>
    <ElButton v-if="info.can_request" link type="primary" size="small" @click="open = true">申请更换</ElButton>

    <ElDialog v-model="open" title="申请更换推荐服务商" width="480px" append-to-body>
      <ElAlert title="提交后由平台审核（两位管理员确认）后处理，期间原服务商关系保持不变。" type="info" :closable="false" class="rb__tip" />
      <ElInput v-model="reason" type="textarea" :rows="4" maxlength="500" show-word-limit placeholder="请说明更换原因，例如：服务响应慢、业务范围不匹配" />
      <template #footer>
        <ElButton @click="open = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">提交申请</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.rb {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 6px;
  font-size: 13px;
}
.rb__sub {
  color: var(--el-text-color-secondary);
}
.rb__tip {
  margin-bottom: 10px;
}
</style>
