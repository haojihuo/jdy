<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（PR2 包，服务商推广）：注册面板顶部的「由 XX 邀请」+ 注册开放状态提示。
 * 由 83-referral-capture-fe.mjs 挂到 views/login/modules/register.vue 的标题下面。
 *   - 进来时 captureRefTicket()：地址栏 ?t= 存进 localStorage，后面注册、建企业请求都会带上（ref_ticket 字段）；
 *   - 有票据：调落地页信息接口拿服务商名字（partner-service 公开口，失败就不显示）；
 *   - 注册模式：closed → 「自助注册即将开放」；invite_only 且没有票据 → 「目前仅支持通过服务商邀请链接注册」。
 *   - 短信通道没开（channel_ready=false，例如开发服 SMS_DRIVER=log）→ 「短信验证码暂未开通…请联系服务商」（G4）。
 */
import { computed, onMounted, ref } from 'vue';
import { captureRefTicket } from '@/utils/jdy2-ref-ticket';
import {
  type Jdy2RegisterMode,
  fetchJdy2ReferralLanding,
  fetchJdy2RegisterOptions,
} from '@/service/api/jdy2-register';

defineOptions({ name: 'Jdy2ReferralBanner' });

const partnerName = ref('');
const mode = ref<Jdy2RegisterMode | ''>('');
const hasTicket = ref(false);
const smsRegister = ref(true);
const channelReady = ref(true);

const notice = computed(() => {
  if (mode.value === 'closed' || (mode.value && !smsRegister.value)) return '自助注册即将开放，敬请期待';
  if (mode.value === 'invite_only' && !hasTicket.value) return '目前仅支持通过服务商邀请链接注册';
  // G4：短信通道没开（发不出验证码）时提前说清楚，别让人填完卡在「获取验证码」
  if (mode.value && !channelReady.value) {
    return partnerName.value
      ? `短信验证码暂未开通，暂时不能自助注册。请联系 ${partnerName.value} 为您开通账号；已有账号可直接登录。`
      : '短信验证码暂未开通，暂时不能自助注册。请联系邀请您的服务商或平台开通账号；已有账号可直接登录。';
  }
  return '';
});

onMounted(async () => {
  const ticket = captureRefTicket();
  hasTicket.value = Boolean(ticket);
  const [opts, landing] = await Promise.all([fetchJdy2RegisterOptions(), fetchJdy2ReferralLanding(ticket)]);
  mode.value = opts.register_mode;
  smsRegister.value = opts.sms_register;
  channelReady.value = opts.channel_ready;
  const name = landing?.state === 'ok' ? landing.partner?.display_name : '';
  partnerName.value = typeof name === 'string' ? name.slice(0, 40) : '';
});
</script>

<template>
  <div v-if="partnerName || notice" class="jdy2-referral-banner">
    <p v-if="partnerName" class="jdy2-referral-banner__invite">
      由 <strong>{{ partnerName }}</strong> 邀请
    </p>
    <p v-if="partnerName" class="jdy2-referral-banner__hint">
      通过本页注册并创建的企业，将由 {{ partnerName }} 为您提供服务
    </p>
    <p v-if="notice" class="jdy2-referral-banner__notice">{{ notice }}</p>
  </div>
</template>

<style scoped>
.jdy2-referral-banner {
  margin: 4px 0 12px;
  padding: 10px 12px;
  border-radius: 8px;
  background: #f0f6ff;
  font-size: 13px;
  line-height: 1.6;
  color: #3a4a63;
}
.jdy2-referral-banner p {
  margin: 0;
}
.jdy2-referral-banner__invite strong {
  color: #1677ff;
}
.jdy2-referral-banner__hint {
  color: #6b7a90;
  font-size: 12px;
}
.jdy2-referral-banner__notice {
  color: #ad6800;
}
</style>
