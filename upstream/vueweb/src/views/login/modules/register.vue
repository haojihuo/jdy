<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Iphone, Lock, User } from '@element-plus/icons-vue';
import { fetchJdy2Register as fetchAuthRegister } from '@/service/api/jdy2-register'; // jdy2-pr2: register api
import Jdy2ReferralBanner from './jdy2-referral-banner.vue';
import { useForm, useFormRules } from '@/hooks/common/form';
import { useJdy2RegisterCaptcha as useCaptcha } from '@/hooks/business/jdy2-register-captcha'; // jdy2-pr2: register captcha

defineOptions({ name: 'Register' });

interface Props {
  /** 注册面板是否处于展示状态 */
  active?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  active: true,
});

const emit = defineEmits<{
  back: [];
  success: [payload: { mobile: string; password: string }];
}>();

const { formRef, validate } = useForm();
const { label, isCounting, loading, getCaptcha } = useCaptcha();

interface FormModel {
  userName: string;
  phone: string;
  code: string;
  password: string;
  confirmPassword: string;
  agree: boolean;
}

const model = ref<FormModel>({
  userName: '',
  phone: '',
  code: '',
  password: '',
  confirmPassword: '',
  agree: false,
});

const userAgreementText = `
《津点云平台用户协议》

请您在注册和使用津点云平台前，认真阅读并充分理解本协议内容。您点击同意、完成注册或实际使用本平台服务，即表示您已阅读、理解并同意接受本协议的全部条款。

第一条 服务说明

1.1 津点云平台是面向企业及组织提供数字化管理能力的平台，服务内容包括但不限于表单设计、流程协同、数据管理、系统配置、权限管理及相关辅助功能。

1.2 平台将根据业务发展和产品迭代，对服务内容、功能模块、页面展示及操作方式进行调整或优化。

第二条 账号注册与使用

2.1 用户应当提供真实、准确、完整的注册信息，并在信息发生变化时及时更新。

2.2 用户应妥善保管账号、密码及相关登录凭证。凡使用该账号进行的操作，均视为账号使用人本人行为。

2.3 因用户保管不善、主动泄露或授权他人使用账号导致的损失，由用户自行承担。

第三条 用户行为规范

3.1 用户在使用平台服务时，应遵守国家法律法规、社会公德及平台相关规则。

3.2 用户不得利用平台从事违法违规活动，不得上传、发布、传播违法、有害、虚假、侵权或影响平台正常运行的内容。

3.3 用户不得以任何方式破坏、干扰平台系统安全，不得进行恶意注册、非法访问、数据抓取、攻击测试或其他影响平台稳定性的行为。

第四条 数据与隐私保护

4.1 平台将依法保护用户信息及业务数据安全，并采取合理的技术和管理措施保障数据安全。

4.2 用户在平台中录入、上传或生成的业务数据，除法律法规规定或用户授权外，平台不会擅自向无关第三方披露。

4.3 用户应确保其上传、录入的数据来源合法，不侵犯任何第三方合法权益。

第五条 平台服务变更

5.1 平台有权根据运营需要、技术升级或法律法规要求，对服务内容进行调整、暂停或终止。

5.2 平台将尽合理努力保障服务连续性，但不承诺服务永不中断或完全无错误。

第六条 知识产权

6.1 津点云平台相关的软件、界面设计、文字、图形、标识、功能架构及技术成果，依法归平台或相关权利人所有。

6.2 未经书面许可，用户不得复制、修改、传播、出售、出租或以其他方式使用平台相关知识产权内容。

第七条 免责声明

7.1 因不可抗力、网络故障、第三方服务异常、用户操作不当或其他非平台可控原因导致的服务中断、数据异常或损失，平台不承担超出法律规定范围的责任。

7.2 用户应自行判断并承担使用平台服务所产生的业务风险。

第八条 法律适用与争议解决

8.1 本协议的订立、执行、解释及争议解决均适用中华人民共和国法律。

8.2 因本协议或平台服务产生争议的，双方应友好协商解决；协商不成的，可向平台运营方所在地有管辖权的人民法院提起诉讼。

第九条 其他条款

9.1 平台有权根据法律法规变化或业务需要更新本协议。更新后的协议将在平台页面公布。

9.2 用户继续使用平台服务，即视为接受更新后的协议内容。

9.3 本协议自用户勾选同意并完成注册或实际使用平台服务之日起生效。
`;

const agreementVisible = ref(false);
const agreementReadEnabled = ref(false);
const agreementBodyRef = ref<HTMLElement | null>(null);
const submitting = ref(false);

function extractApiErrorMessage(err: unknown): string {
  const e = err as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = e?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return e?.message || '请求失败';
}

const rules = computed(() => {
  const { formRules, createConfirmPwdRule } = useFormRules();

  return {
    userName: formRules.userName,
    phone: formRules.phone,
    code: formRules.code,
    password: formRules.pwd,
    confirmPassword: createConfirmPwdRule(computed(() => model.value.password)),
    agree: [
      {
        validator: (_rule, value, callback) => {
          if (value) {
            callback();
            return;
          }
          callback(new Error('请阅读并同意用户协议'));
        },
        trigger: 'change',
      },
    ],
  };
});

function clearFormValidate() {
  nextTick(() => {
    formRef.value?.clearValidate();
  });
}

watch(
  () => props.active,
  (active) => {
    if (active) {
      clearFormValidate();
    }
  },
);

watch(
  () => model.value.password,
  () => {
    if (model.value.confirmPassword) {
      formRef.value?.validateField('confirmPassword').catch(() => undefined);
    }
  },
);

function updateAgreementReadState(el?: HTMLElement | null) {
  const target = el ?? agreementBodyRef.value;
  if (!target) return;

  const reachedBottom = target.scrollTop + target.clientHeight >= target.scrollHeight - 4;
  agreementReadEnabled.value = reachedBottom;
}

async function openAgreement() {
  agreementVisible.value = true;
  agreementReadEnabled.value = false;
  await nextTick();
  updateAgreementReadState();
}

function handleAgreementCheckboxClick() {
  if (model.value.agree) {
    model.value.agree = false;
    return;
  }
  openAgreement();
}

function handleAgreementScroll(event: Event) {
  updateAgreementReadState(event.target as HTMLElement);
}

async function handleAgreementDialogOpened() {
  agreementReadEnabled.value = false;
  await nextTick();
  updateAgreementReadState();
}

function confirmAgreementRead() {
  model.value.agree = true;
  agreementVisible.value = false;
  formRef.value?.validateField('agree');
}

async function handleSubmit() {
  await validate();
  submitting.value = true;
  try {
    await fetchAuthRegister({
      username: model.value.userName,
      mobile: model.value.phone,
      code: model.value.code,
      password: model.value.password,
    });
    emit('success', {
      mobile: model.value.phone.trim(),
      password: model.value.password,
    });
  } catch (error) {
    ElMessage.error(extractApiErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

function handleLoginLink() {
  emit('back');
}
</script>

<template>
  <div class="register-panel">
    <h2 class="register-panel__title">注册</h2>
    <!-- jdy2-pr2: banner -->
    <Jdy2ReferralBanner />
    <p class="register-panel__subtitle">
      已有账号，
      <button type="button" class="register-panel__link" @click="handleLoginLink">立即登录</button>
    </p>

    <ElForm
      ref="formRef"
      class="login-module-form register-panel__form"
      :model="model"
      :rules="rules"
      size="large"
      :show-label="false"
      @keyup.enter="handleSubmit"
    >
      <ElFormItem prop="userName">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><User /></ElIcon>
          </span>
          <ElInput v-model="model.userName" placeholder="请输入用户名" />
        </div>
      </ElFormItem>

      <ElFormItem prop="phone">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><Iphone /></ElIcon>
          </span>
          <ElInput v-model="model.phone" placeholder="请输入手机号" />
        </div>
      </ElFormItem>

      <ElFormItem prop="code">
        <div class="login-field register-panel__field register-panel__code-field">
          <span class="login-field-icon">
            <svg
              class="register-panel__shield-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M12 3.5l7 3v5.5c0 4.2-2.8 7.9-7 9.5-4.2-1.6-7-5.3-7-9.5V6.5l7-3z"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linejoin="round"
              />
              <path
                d="M9.2 12.2l1.8 1.8 3.8-3.8"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </span>
          <ElInput v-model="model.code" placeholder="请输入验证码" />
          <button
            type="button"
            class="register-panel__code-btn"
            :disabled="isCounting || loading"
            @click="getCaptcha(model.phone, 'register')"
          >
            {{ label }}
          </button>
        </div>
      </ElFormItem>

      <ElFormItem prop="password">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><Lock /></ElIcon>
          </span>
          <ElInput
            v-model="model.password"
            type="password"
            show-password
            placeholder="请输入密码"
          />
        </div>
      </ElFormItem>

      <ElFormItem prop="confirmPassword">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><Lock /></ElIcon>
          </span>
          <ElInput
            v-model="model.confirmPassword"
            type="password"
            show-password
            placeholder="请再次输入密码"
          />
        </div>
      </ElFormItem>

      <ElFormItem prop="agree" class="register-panel__agreement-item">
        <ElCheckbox :model-value="model.agree" @click.prevent="handleAgreementCheckboxClick">
          <span class="register-panel__agreement-text">
            我已阅读并同意
            <button type="button" class="register-panel__link" @click.stop="openAgreement">
              用户协议
            </button>
          </span>
        </ElCheckbox>
      </ElFormItem>

      <button
        type="button"
        class="register-panel__submit-btn"
        :disabled="submitting"
        @click="handleSubmit"
      >
        立即注册
      </button>
    </ElForm>

    <ElDialog
      v-model="agreementVisible"
      class="register-agreement-dialog"
      title="《津点云平台用户协议》"
      width="760px"
      align-center
      destroy-on-close
      @opened="handleAgreementDialogOpened"
    >
      <div
        ref="agreementBodyRef"
        class="register-agreement-dialog__body"
        @scroll="handleAgreementScroll"
      >
        {{ userAgreementText.trim() }}
      </div>
      <template #footer>
        <ElButton type="primary" :disabled="!agreementReadEnabled" @click="confirmAgreementRead">
          已阅读
        </ElButton>
      </template>
    </ElDialog>
  </div>
</template>
