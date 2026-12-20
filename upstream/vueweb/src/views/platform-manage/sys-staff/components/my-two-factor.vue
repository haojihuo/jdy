<script setup lang="ts">
import { ref } from 'vue';
import QRCode from 'qrcode';
import { ElAlert, ElButton, ElCard, ElDescriptions, ElDescriptionsItem, ElInput, ElMessage, ElTag } from 'element-plus';
import { type OpsMe, type TotpSetup, clearOpsVerify, disableTotp, enableTotp, opsErrorMessage, setupTotp } from '@/service/api/ops';
import { isTotpCode, scopeText } from './staff-view';

/**
 * 平台后台 Y1（F4）：我的二次验证（TOTP，RFC 6238，30 秒 6 位）。
 * 开启：setup 拿密钥与 otpauth 链接 → 扫码 → 输入一次动态码 enable。关闭要当前动态码。密钥只在开启前展示这一次。
 */
const props = defineProps<{ me: OpsMe | null }>();
const emit = defineEmits<{ changed: [] }>();

const setup = ref<TotpSetup | null>(null);
const qr = ref('');
const code = ref('');
const busy = ref(false);

async function start() {
  busy.value = true;
  try {
    setup.value = await setupTotp();
    qr.value = await QRCode.toDataURL(setup.value.otpauth_uri, { width: 220, margin: 1, errorCorrectionLevel: 'M' });
    code.value = '';
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, '获取密钥失败'));
  } finally {
    busy.value = false;
  }
}

async function enable() {
  if (!isTotpCode(code.value)) return;
  busy.value = true;
  try {
    await enableTotp(code.value.trim());
    ElMessage.success('二次验证已开启');
    setup.value = null;
    qr.value = '';
    emit('changed');
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, '开启失败'));
  } finally {
    busy.value = false;
  }
}

async function disable() {
  if (!isTotpCode(code.value)) return;
  busy.value = true;
  try {
    await disableTotp(code.value.trim());
    clearOpsVerify();
    ElMessage.success('二次验证已关闭');
    code.value = '';
    emit('changed');
  } catch (e) {
    ElMessage.error(opsErrorMessage(e, '关闭失败'));
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div>
    <ElAlert v-if="props.me && !props.me.is_staff" type="warning" :closable="false" class="mb-3" title="你还不是平台员工，请联系超级管理员在「员工」里添加你。" />
    <ElCard v-if="props.me?.is_staff" shadow="never" class="mb-3">
      <template #header><span class="font-600">我的员工信息</span></template>
      <ElDescriptions :column="2" size="small" border>
        <ElDescriptionsItem label="姓名">{{ props.me.staff?.name }}</ElDescriptionsItem>
        <ElDescriptionsItem label="员工号">{{ props.me.staff?.id }}</ElDescriptionsItem>
        <ElDescriptionsItem label="角色">
          <ElTag v-if="props.me.is_super" size="small" type="danger" class="mr-1">超级管理员</ElTag>
          <ElTag v-for="r in props.me.roles.filter(x => x.code !== 'super_admin')" :key="r.id" size="small" class="mr-1">{{ r.name }}</ElTag>
        </ElDescriptionsItem>
        <ElDescriptionsItem label="权限点">{{ props.me.is_super ? '全部' : `${props.me.perms.length} 个` }}</ElDescriptionsItem>
        <ElDescriptionsItem label="数据范围" :span="2">{{ scopeText(props.me.scopes) }}</ElDescriptionsItem>
      </ElDescriptions>
    </ElCard>

    <ElCard v-if="props.me?.is_staff" shadow="never">
      <template #header>
        <span class="font-600">二次验证（身份验证器 App）</span>
        <ElTag size="small" :type="props.me.totp_enabled ? 'success' : 'info'" class="ml-2">{{ props.me.totp_enabled ? '已开启' : '未开启' }}</ElTag>
      </template>
      <p class="mb-3 text-13px text-gray-500">
        授角色、复核、改收款资料这类重要操作前，要输入手机上显示的 6 位动态码，5 分钟内不用重复输入。先在手机上装一个身份验证器，例如 Google Authenticator、Microsoft Authenticator、腾讯身份验证器。
      </p>

      <template v-if="!props.me.totp_enabled">
        <ElButton v-if="!setup" type="primary" :loading="busy" @click="start">开启二次验证</ElButton>
        <div v-else class="flex flex-wrap gap-6">
          <img v-if="qr" :src="qr" alt="扫码绑定" width="220" height="220" class="border border-gray-200 rounded" />
          <div class="max-w-420px">
            <p class="mb-2 text-13px">1. 用身份验证器扫左侧二维码；扫不了就手动输入密钥：</p>
            <code class="mb-3 block break-all rounded bg-gray-100 px-2 py-1 text-13px">{{ setup.secret }}</code>
            <p class="mb-2 text-13px">2. 输入 App 上显示的 6 位动态码完成绑定：</p>
            <div class="flex gap-2">
              <ElInput v-model="code" maxlength="6" placeholder="6 位动态码" class="w-160px" @keyup.enter="enable" />
              <ElButton type="primary" :loading="busy" :disabled="!isTotpCode(code)" @click="enable">确认开启</ElButton>
              <ElButton @click="setup = null">取消</ElButton>
            </div>
          </div>
        </div>
      </template>
      <div v-else class="flex gap-2">
        <ElInput v-model="code" maxlength="6" placeholder="当前 6 位动态码" class="w-160px" />
        <ElButton type="danger" plain :loading="busy" :disabled="!isTotpCode(code)" @click="disable">关闭二次验证</ElButton>
      </div>
    </ElCard>
  </div>
</template>
