<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElInput } from 'element-plus';
import { type SiteDomain, addDomain, domainErrorMessage } from '@/service/api/website-domain';
import { domainError, icpFormatError, tidyDomain } from './domain-view';

/** 第 1 步：填域名和备案号 */
defineOptions({ name: 'SiteDomainAdd' });

const props = defineProps<{ icp: string; icpRequired: boolean; cancelable: boolean }>();
const emit = defineEmits<{ (e: 'added', d: SiteDomain): void; (e: 'cancel'): void }>();

const form = reactive({ domain: '', icp: props.icp, declared: false });
const touched = reactive({ domain: false, icp: false });
const saving = ref(false);
const failed = ref('');

const domainErr = computed(() => domainError(form.domain));
const icpErr = computed(() => (props.icpRequired || form.icp.trim() ? icpFormatError(form.icp) : ''));
/** a.cn / a.com.cn 这类没有前缀的，提示推荐 www；准确判断在后端（公共后缀表） */
const looksApex = computed(() => {
  const p = tidyDomain(form.domain).split('.');
  return !domainErr.value && (p.length === 2 || (p.length === 3 && /^(com|net|org|gov|edu|ac)$/.test(p[1]) && p[2] === 'cn'));
});

function tidy(): void {
  touched.domain = true;
  form.domain = tidyDomain(form.domain);
}

async function submit(): Promise<void> {
  Object.assign(touched, { domain: true, icp: true });
  failed.value = '';
  if (domainErr.value || icpErr.value || !form.declared) return;
  saving.value = true;
  try {
    emit('added', await addDomain({ domain: tidyDomain(form.domain), icp: form.icp.replace(/\s+/g, ''), icp_declared: true }));
  } catch (e) {
    failed.value = domainErrorMessage(e, '没有添加成功，请稍后再试');
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <form class="ad" @submit.prevent="submit">
    <label class="ad-f">
      <span>你的域名</span>
      <ElInput v-model="form.domain" placeholder="例如 www.example.com" inputmode="url" autocapitalize="off" maxlength="260" @blur="tidy" />
    </label>
    <p v-if="touched.domain && domainErr" class="ad-err">{{ domainErr }}</p>
    <p v-else-if="looksApex" class="ad-tip">
      你填的是不带 www 的域名。很多域名服务商不让它加后面要用的 CNAME 解析，建议改成
      <ElButton link type="primary" @click="form.domain = `www.${tidyDomain(form.domain)}`">www.{{ tidyDomain(form.domain) }}</ElButton>
    </p>
    <p v-else class="ad-tip">填你自己买的域名，不用带 http。还没有域名，要先到阿里云、腾讯云等网站买一个。</p>
    <label class="ad-f">
      <span>这个域名的备案号</span>
      <ElInput v-model="form.icp" placeholder="例如 京ICP备12345678号-1" maxlength="60" @blur="touched.icp = true" />
    </label>
    <p v-if="touched.icp && icpErr" class="ad-err">{{ icpErr }}</p>
    <p v-else class="ad-tip">没备案的域名不能用。不知道备案号，可以到 beian.miit.gov.cn 按域名查。</p>
    <ElCheckbox v-model="form.declared" class="ad-check">我确认：这个域名是我们公司的，备案号真实，并且已经在接入商那里办好接入备案</ElCheckbox>
    <p class="ad-tip">不清楚「接入备案」是什么，请先问平台客服，再勾选。</p>
    <ElAlert v-if="failed" type="error" :title="failed" :closable="false" show-icon class="mt-2" />
    <div class="ad-btn">
      <ElButton type="primary" native-type="submit" :loading="saving" :disabled="!form.declared || !form.domain.trim()">下一步</ElButton>
      <ElButton v-if="props.cancelable" @click="emit('cancel')">取消</ElButton>
    </div>
  </form>
</template>

<style scoped lang="scss">
.ad {
  max-width: 560px;
}
.ad-f {
  display: flex;
  flex-direction: column;
  gap: 6px;
  margin-top: 14px;
  font-size: 14px;
}
.ad-tip,
.ad-err {
  margin-top: 4px;
  font-size: 12px;
  line-height: 1.8;
  color: var(--el-text-color-secondary);
  word-break: break-word;
}
.ad-err {
  color: var(--el-color-danger);
}
.ad-check {
  height: auto;
  margin-top: 14px;
  white-space: normal;
  :deep(.el-checkbox__label) {
    line-height: 1.7;
    white-space: normal;
  }
}
.ad-btn {
  margin-top: 18px;
}
</style>
