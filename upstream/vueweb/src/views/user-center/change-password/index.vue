<script setup lang="ts">
import { computed } from 'vue';
import { Key, Lock, Phone } from '@element-plus/icons-vue';
import ChangePasswordHeader from './components/ChangePasswordHeader.vue';
import SecurityTipsCard from './components/SecurityTipsCard.vue';
import { useChangePassword } from './composables/useChangePassword';
import Jdy2LogoutAll from '@/views/user-center/my-login/jdy2-logout-all-card.vue'; // jdy2-g3: logout all import

defineOptions({ name: 'UserCenterChangePassword' });

const {
  formRef,
  model,
  rules,
  maskedPhone,
  passwordStrength,
  codeSent,
  codeButtonLabel,
  codeCountdownLabel,
  isCounting,
  sendingCode,
  submitting,
  isForcedMode,
  jdy2UseCurrent, // jdy2-g3: page refs
  jdy2NoSms,
  handleSendCode,
  handleSubmit,
  handleCancel,
} = useChangePassword();

const strengthMeta = {
  none: { label: '', width: '0%', className: '' },
  weak: { label: '弱', width: '33%', className: 'is-weak' },
  medium: { label: '中', width: '66%', className: 'is-medium' },
  strong: { label: '强', width: '100%', className: 'is-strong' },
} as const;

const currentStrength = computed(() => strengthMeta[passwordStrength.value]);
</script>

<template>
  <div class="change-password-page h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden">
    <section
      class="change-password-page__card change-password-page__card--form min-h-0 flex flex-col flex-1 overflow-hidden"
    >
      <ChangePasswordHeader />

      <ElAlert
        v-if="isForcedMode"
        class="mb-16px"
        type="warning"
        :closable="false"
        title="您的账号使用初始密码登录，请先修改密码后再使用系统。"
      />

      <ElAlert
        v-if="jdy2NoSms && !isForcedMode"
        data-jdy2="jdy2-g3: no sms hint"
        class="mb-16px"
        type="info"
        :closable="false"
        title="短信验证暂未开通，请输入当前密码来修改。忘记当前密码的，请联系企业管理员重置为初始密码。"
      />

      <div class="change-password-page__content min-h-0 flex flex-col flex-1 overflow-y-auto">
        <div class="change-password-page__form-zone">
          <div class="change-password-page__main">
            <ElForm
              ref="formRef"
              class="change-password-page__form"
              :model="model"
              :rules="rules"
              label-position="right"
              label-width="100px"
              @keyup.enter="handleSubmit"
            >
              <ElFormItem v-if="jdy2UseCurrent" label="当前密码" prop="currentPassword" data-jdy2="jdy2-g3: current field">
                <ElInput
                  v-model="model.currentPassword"
                  type="password"
                  maxlength="20"
                  :placeholder="isForcedMode ? '请输入当前密码（初始密码）' : '请输入当前密码'" data-jdy2="jdy2-g3: current placeholder"
                  show-password
                  :prefix-icon="Lock"
                />
              </ElFormItem>

              <ElFormItem label="手机号码" prop="phone">
                <div class="change-password-page__phone-row">
                  <ElInput
                    :model-value="maskedPhone"
                    readonly
                    placeholder="手机号"
                    :prefix-icon="Phone"
                    class="change-password-page__phone-input"
                  />
                  <ElButton
                    v-if="!jdy2UseCurrent"
                    data-jdy2="jdy2-g3: code button"
                    type="primary"
                    :loading="sendingCode"
                    :disabled="isCounting || !model.phone"
                    @click="handleSendCode"
                  >
                    {{ codeButtonLabel }}
                  </ElButton>
                </div>
              </ElFormItem>

              <ElFormItem v-if="!jdy2UseCurrent" label="验证码" prop="code" data-jdy2="jdy2-g3: code field">
                <ElInput
                  v-model="model.code"
                  maxlength="6"
                  placeholder="请输入验证码"
                  :prefix-icon="Key"
                  class="change-password-page__code-input"
                >
                  <template v-if="isCounting" #append>
                    <span class="change-password-page__countdown">{{ codeCountdownLabel }}</span>
                  </template>
                </ElInput>
                <p v-if="codeSent" class="change-password-page__field-tip">
                  验证码已发送至 {{ maskedPhone }}
                </p>
              </ElFormItem>

              <ElFormItem label="新密码" prop="password">
                <ElInput
                  v-model="model.password"
                  type="password"
                  maxlength="20"
                  placeholder="请输入新密码"
                  show-password
                  :prefix-icon="Lock"
                />
                <div v-if="passwordStrength !== 'none'" class="change-password-page__strength">
                  <div class="change-password-page__strength-bar">
                    <i
                      class="change-password-page__strength-fill"
                      :class="currentStrength.className"
                      :style="{ width: currentStrength.width }"
                    />
                  </div>
                  <span
                    class="change-password-page__strength-label"
                    :class="currentStrength.className"
                  >
                    {{ currentStrength.label }}
                  </span>
                </div>
                <p class="change-password-page__field-tip">6-18 位，字母、数字和下划线组合</p>
              </ElFormItem>

              <ElFormItem label="确认密码" prop="confirmPassword">
                <ElInput
                  v-model="model.confirmPassword"
                  type="password"
                  maxlength="20"
                  placeholder="请再次输入新密码"
                  show-password
                  :prefix-icon="Lock"
                />
                <p class="change-password-page__field-tip">两次输入的密码必须一致</p>
              </ElFormItem>
            </ElForm>
          </div>

          <div class="change-password-page__actions">
            <ElButton type="primary" :loading="submitting" @click="handleSubmit">确认修改</ElButton>
            <ElButton v-if="!isForcedMode" @click="handleCancel">取消</ElButton>
          </div>
        </div>
      </div>
    </section>

    <SecurityTipsCard />
    <Jdy2LogoutAll v-if="!isForcedMode" data-jdy2="jdy2-g3: logout all card" />
  </div>
</template>

<style scoped lang="scss">
.change-password-page {
  --cp-form-width: 50%;
  --cp-form-min-width: 480px;
  --cp-form-max-width: 640px;

  gap: 12px;
  background: #f5f7fa;
}

.change-password-page__card {
  width: 100%;
  padding: 24px 32px;
  background: #fff;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
}

.change-password-page__content {
  flex: 1;
  min-height: 0;
}

.change-password-page__form-zone {
  display: flex;
  flex-direction: column;
  width: var(--cp-form-width);
  min-width: var(--cp-form-min-width);
  max-width: var(--cp-form-max-width);
  min-height: 100%;
  margin: 0 auto;
}

.change-password-page__main {
  width: 100%;
}

.change-password-page__form {
  :deep(.el-form-item) {
    margin-bottom: 22px;
  }

  :deep(.el-form-item__label) {
    height: 38px;
    font-size: 14px;
    font-weight: 400;
    line-height: 38px;
    color: var(--el-text-color-regular);
  }

  :deep(.el-input__wrapper) {
    min-height: 38px;
    border-radius: var(--cube-form-control-radius);
    box-shadow: var(--cube-form-control-inset-shadow);
  }

  :deep(.el-input__wrapper:hover) {
    box-shadow: var(--cube-form-control-inset-shadow-hover);
  }

  :deep(.el-input__wrapper.is-focus) {
    box-shadow: 0 0 0 1px var(--cube-form-accent, var(--el-color-primary)) inset;
  }

  :deep(.change-password-page__code-input.el-input-group--append > .el-input__wrapper) {
    border-top-right-radius: 0;
    border-bottom-right-radius: 0;
  }

  :deep(.change-password-page__code-input .el-input-group__append) {
    min-height: 38px;
    padding: 0;
    margin-left: -1px;
    background: var(--el-fill-color-blank);
    box-shadow: var(--cube-form-control-inset-shadow);
    border-radius: 0 var(--cube-form-control-radius) var(--cube-form-control-radius) 0;
  }

  :deep(.change-password-page__code-input:hover .el-input-group__append) {
    box-shadow: var(--cube-form-control-inset-shadow-hover);
  }

  :deep(
    .change-password-page__code-input:has(.el-input__wrapper.is-focus) .el-input-group__append
  ) {
    box-shadow: 0 0 0 1px var(--cube-form-accent, var(--el-color-primary)) inset;
  }
}

.change-password-page__phone-row {
  display: flex;
  align-items: stretch;
  width: 100%;

  .change-password-page__phone-input {
    flex: 1;
    min-width: 0;

    :deep(.el-input__wrapper) {
      border-top-right-radius: 0;
      border-bottom-right-radius: 0;
    }
  }

  > .el-button {
    flex-shrink: 0;
    min-height: 38px;
    margin-left: -1px;
    border-top-left-radius: 0;
    border-bottom-left-radius: 0;
  }
}

.change-password-page__code-input {
  width: 100%;
}

.change-password-page__countdown {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 56px;
  height: 100%;
  padding: 0 14px;
  font-size: 13px;
  color: var(--el-text-color-placeholder);
  user-select: none;
}

.change-password-page__field-tip {
  margin: 6px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.change-password-page__strength {
  display: flex;
  gap: 8px;
  align-items: center;
  width: 100%;
  margin-top: 8px;
}

.change-password-page__strength-bar {
  flex: 1;
  height: 4px;
  overflow: hidden;
  background: var(--el-fill-color-light);
  border-radius: 999px;
}

.change-password-page__strength-fill {
  display: block;
  height: 100%;
  border-radius: 999px;
  transition:
    width 0.25s ease,
    background-color 0.25s ease;

  &.is-weak {
    background: var(--el-color-danger);
  }

  &.is-medium {
    background: var(--el-color-warning);
  }

  &.is-strong {
    background: var(--el-color-success);
  }
}

.change-password-page__strength-label {
  flex-shrink: 0;
  font-size: 12px;
  line-height: 1;

  &.is-weak {
    color: var(--el-color-danger);
  }

  &.is-medium {
    color: var(--el-color-warning);
  }

  &.is-strong {
    color: var(--el-color-success);
  }
}

.change-password-page__actions {
  display: flex;
  gap: 12px;
  justify-content: flex-end;
  width: 100%;
  padding-top: 8px;
  margin-top: auto;
}

@media (max-width: 960px) {
  .change-password-page {
    --cp-form-width: 100%;
    --cp-form-min-width: 0;
  }

  .change-password-page__card {
    padding: 20px 16px;
  }

  .change-password-page__form {
    :deep(.el-form-item) {
      flex-direction: column;
    }

    :deep(.el-form-item__label) {
      justify-content: flex-start;
      width: 100% !important;
      height: auto;
      line-height: 1.4;
    }
  }
}
</style>
