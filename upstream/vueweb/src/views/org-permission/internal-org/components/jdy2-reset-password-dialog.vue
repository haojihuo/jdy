<script setup lang="ts">
import { ref } from 'vue';
import { ElAlert, ElButton, ElDialog, ElInput, ElMessage } from 'element-plus';
import { resetMemberPassword } from '@/service/api/jdy2-account';

/**
 * FD8 修复 F2（E01 P1-2 / E02 F-14 / E07 P2-14 / E10 P2-12）：成员行「重置密码」。
 * G3 2026-12-19 按用户定的规矩改：重置 = 把密码恢复成平台初始密码（123456，和新员工开户一样），对方下次登录必须先改密；
 * 他原来的登录会话全部失效。不依赖短信。初始密码由后端返回（DEFAULT_PROVISION_PASSWORD），这里不写死。
 * 后端拒绝的情况（账号还属于别的企业、级别不低于自己、创建人、本人）直接显示后端的中文原因。
 */
defineOptions({ name: 'Jdy2ResetPasswordDialog' });

const emit = defineEmits<{ done: [] }>();

const visible = ref(false);
const step = ref<'confirm' | 'result'>('confirm');
const target = ref<{ id: number; name: string } | null>(null);
const busy = ref(false);
const error = ref('');
const password = ref('');

function open(row: { id: number | string; name?: string }) {
  target.value = { id: Number(row.id), name: row.name || '该成员' };
  step.value = 'confirm';
  error.value = '';
  password.value = '';
  visible.value = true;
}

async function confirm() {
  if (!target.value) return;
  busy.value = true;
  error.value = '';
  try {
    const r = await resetMemberPassword(target.value.id);
    password.value = r.initial_password;
    step.value = 'result';
    emit('done');
  } catch (e) {
    error.value = e instanceof Error && e.message ? e.message : '重置失败，请稍后重试';
  } finally {
    busy.value = false;
  }
}

async function copy() {
  try {
    await navigator.clipboard.writeText(password.value);
    ElMessage.success('已复制初始密码');
  } catch {
    ElMessage.warning('复制失败，请手动选中复制');
  }
}

function close() {
  visible.value = false;
  password.value = '';
}

defineExpose({ open });
</script>

<template>
  <ElDialog
    v-model="visible"
    :title="step === 'confirm' ? '重置密码' : '已重置为初始密码'"
    width="480px"
    append-to-body
    :close-on-click-modal="false"
    @closed="password = ''"
  >
    <template v-if="step === 'confirm'">
      <p class="mb-8px">
        确定把「{{ target?.name }}」的密码重置为初始密码吗？
      </p>
      <ul class="jdy2-reset-tips">
        <li>他原来的密码会失效，已登录的设备会被踢下线；</li>
        <li>用手机号 + 初始密码登录后，必须先修改密码才能继续使用；</li>
        <li>请尽快通知他本人登录改密：改密之前，知道手机号和初始密码的人都能登录这个账号。</li>
      </ul>
      <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mt-8px" />
    </template>
    <template v-else>
      <ElAlert type="success" :closable="false" class="mb-12px">
        <template #title>已重置。请通知「{{ target?.name }}」本人用手机号和下面的初始密码登录，并马上设置新密码。</template>
      </ElAlert>
      <div class="flex items-center gap-8px">
        <ElInput :model-value="password" readonly class="jdy2-reset-pwd" data-testid="jdy2-temp-password" />
        <ElButton type="primary" @click="copy">复制</ElButton>
      </div>
      <p class="mt-8px text-12px text-[var(--el-text-color-secondary)]">登录方式：登录页输入他的手机号和初始密码，按提示设置新密码。</p>
    </template>
    <template #footer>
      <template v-if="step === 'confirm'">
        <ElButton @click="close">取消</ElButton>
        <ElButton type="primary" :loading="busy" @click="confirm">重置为初始密码</ElButton>
      </template>
      <ElButton v-else type="primary" @click="close">我会通知他，关闭</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.jdy2-reset-tips {
  padding-left: 18px;
  list-style: disc;
  color: var(--el-text-color-regular);
  font-size: 13px;
  line-height: 22px;
}

.jdy2-reset-pwd :deep(input) {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 16px;
  letter-spacing: 1px;
}
</style>
