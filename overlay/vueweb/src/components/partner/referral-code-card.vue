<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import QRCode from 'qrcode';
import { ElAlert, ElButton, ElInput, ElMessage, ElMessageBox, ElSkeleton, ElTag } from 'element-plus';
import type { ReferralCode } from '@/service/api/partner-referral';
import { fetchReferralCode, fmtTime, rotateReferralCode, withChannel } from '@/service/api/partner-referral';
import { handlePartnerError } from './use-partner-error';

/**
 * 我的推广邀请码（PR 包；PV「推广中心」页直接挂：<ReferralCodeCard />）。
 *   短链（可加渠道 s=xxx）、二维码（下载 PNG）、复制、换码（伙伴管理员 / 合作经理；旧码立即失效，已扫码的人不受影响）。
 *   不是有效会员时后端返回 eligible=false，卡片只显示原因。
 */
defineOptions({ name: 'ReferralCodeCard' });

const props = withDefaults(defineProps<{ allowRotate?: boolean; showChannel?: boolean }>(), {
  allowRotate: true,
  showChannel: true,
});
const emit = defineEmits<{ (e: 'loaded', v: ReferralCode): void; (e: 'rotated', v: ReferralCode): void }>();

const loading = ref(true);
const rotating = ref(false);
const info = ref<ReferralCode | null>(null);
const channel = ref('');
const qr = ref('');

const link = computed(() => {
  const u = info.value?.url;
  if (!u) return '';
  return withChannel(u, channel.value);
});
const channelInvalid = computed(() => channel.value.trim() !== '' && !/^[a-z0-9]{1,16}$/i.test(channel.value.trim()));

async function load() {
  loading.value = true;
  try {
    info.value = await fetchReferralCode();
    emit('loaded', info.value);
  } catch (e) {
    handlePartnerError(e, '邀请码加载失败');
  } finally {
    loading.value = false;
  }
}

async function drawQr() {
  if (!link.value) {
    qr.value = '';
    return;
  }
  try {
    qr.value = await QRCode.toDataURL(link.value, { width: 360, margin: 2, errorCorrectionLevel: 'M' });
  } catch {
    qr.value = '';
  }
}

watch(link, drawQr);

async function copy() {
  if (!link.value) return;
  try {
    await navigator.clipboard.writeText(link.value);
    ElMessage.success('已复制推广链接');
  } catch {
    ElMessage.warning('浏览器不允许自动复制，请手动选中链接复制');
  }
}

function download() {
  if (!qr.value || !info.value?.code) return;
  const a = document.createElement('a');
  a.href = qr.value;
  a.download = `invite-${info.value.code}${channel.value ? `-${channel.value.trim().toLowerCase()}` : ''}.png`;
  document.body.appendChild(a);
  a.click();
  document.body.removeChild(a);
}

async function rotate() {
  try {
    await ElMessageBox.confirm('换码后旧链接和旧二维码立即失效（已经扫过码、还在注册中的客户不受影响）。确定换一个新邀请码？', '更换邀请码', {
      type: 'warning',
      confirmButtonText: '确定更换',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  rotating.value = true;
  try {
    info.value = await rotateReferralCode();
    emit('rotated', info.value);
    ElMessage.success('已更换邀请码，请重新分发新的链接或二维码');
  } catch (e) {
    handlePartnerError(e, '更换失败');
  } finally {
    rotating.value = false;
  }
}

onMounted(load);
defineExpose({ reload: load });
</script>

<template>
  <div class="rc-card">
    <div class="rc-card__head">
      <span class="rc-card__title">我的推广邀请码</span>
      <ElTag v-if="info && !info.enabled" type="info" size="small">推广功能即将开放</ElTag>
      <ElTag v-else-if="info?.eligible" type="success" size="small">可用</ElTag>
      <ElTag v-else-if="info" type="danger" size="small">已停用</ElTag>
    </div>
    <ElSkeleton v-if="loading" :rows="3" animated />
    <template v-else-if="info">
      <ElAlert v-if="!info.eligible" :title="info.message || '邀请码不可用'" type="warning" :closable="false" show-icon />
      <template v-else>
        <ElAlert
          v-if="!info.enabled"
          title="平台尚未开放推广注册：链接可以先分发，开放前客户扫码会看到「即将开放」。"
          type="info"
          :closable="false"
          class="rc-card__tip"
        />
        <ElAlert
          v-if="!info.public_base_configured"
          title="平台还没有配置推广短链域名，暂时生成不了链接和二维码，请联系平台运营。"
          type="warning"
          :closable="false"
          class="rc-card__tip"
        />
        <div class="rc-card__body">
          <div class="rc-card__qr">
            <img v-if="qr" :src="qr" alt="推广二维码" />
            <div v-else class="rc-card__qr--empty">二维码生成中</div>
          </div>
          <div class="rc-card__info">
            <div class="rc-card__row">
              <span class="rc-card__label">邀请码</span>
              <strong class="rc-card__code">{{ info.code }}</strong>
            </div>
            <div v-if="props.showChannel" class="rc-card__row">
              <span class="rc-card__label">渠道标记</span>
              <ElInput v-model="channel" size="small" maxlength="16" placeholder="选填，如 wechat、poster1（字母数字）" class="rc-card__channel" />
            </div>
            <div v-if="channelInvalid" class="rc-card__err">渠道只能是 1–16 位字母或数字，否则不带渠道</div>
            <div class="rc-card__row">
              <span class="rc-card__label">推广链接</span>
              <ElInput :model-value="link" size="small" readonly class="rc-card__link" />
            </div>
            <div class="rc-card__actions">
              <ElButton type="primary" size="small" @click="copy">复制链接</ElButton>
              <ElButton size="small" :disabled="!qr" @click="download">下载二维码</ElButton>
              <ElButton v-if="props.allowRotate" size="small" :loading="rotating" @click="rotate">换码</ElButton>
            </div>
            <div class="rc-card__meta">
              {{ info.partner_name }} · 生成于 {{ fmtTime(info.created_at) }}。通过该链接注册并创建的第一家企业会自动归属你，可在「推广漏斗」看效果。
            </div>
          </div>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.rc-card {
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}
.rc-card__head {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
}
.rc-card__title {
  font-weight: 600;
  font-size: 15px;
}
.rc-card__tip {
  margin-bottom: 10px;
}
.rc-card__body {
  display: flex;
  gap: 20px;
  flex-wrap: wrap;
}
.rc-card__qr img,
.rc-card__qr--empty {
  width: 160px;
  height: 160px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
}
.rc-card__qr--empty {
  display: flex;
  align-items: center;
  justify-content: center;
  color: var(--el-text-color-placeholder);
  font-size: 12px;
}
.rc-card__info {
  flex: 1;
  min-width: 260px;
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.rc-card__row {
  display: flex;
  align-items: center;
  gap: 8px;
}
.rc-card__label {
  width: 64px;
  flex-shrink: 0;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.rc-card__code {
  font-family: monospace;
  font-size: 18px;
  letter-spacing: 2px;
}
.rc-card__channel {
  max-width: 260px;
}
.rc-card__link {
  flex: 1;
}
.rc-card__err {
  color: var(--el-color-warning);
  font-size: 12px;
  padding-left: 72px;
}
.rc-card__actions {
  display: flex;
  gap: 8px;
  padding-left: 72px;
}
.rc-card__meta {
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}
</style>
