<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'; // jdy2-wxbind: vue import
import type { FormInstance, FormRules } from 'element-plus';
import { ElMessage } from 'element-plus';
import {
  type WeixinConfigDto,
  extractWeixinErrorMessage,
  fetchWeixinConfig,
  formatCoordinates,
  parseCoordinates,
  saveWeixinConfig,
} from '@/service/api/weixin';
import { useWechatEditAccess } from '../use-wechat-access';
import { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';
import WechatConfigDialog from './dialog.vue';
import AmapAddressPicker from './amap-address-picker.vue';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatConfig' });

interface WechatConfigForm {
  companyName: string;
  callbackUrl: string;
  token: string;
  appId: string;
  appSecret: string;
  messageTemplateId: string;
  enableVisitor: boolean;
  enableCube: boolean;
  address: string;
  coordinates: string;
}

/** UI copy (unicode escapes keep Windows Write encoding stable) */
const t = {
  companyName: '\u4F01\u4E1A\u540D\u79F0',
  registerQr: '\u6CE8\u518C\u4E8C\u7EF4\u7801',
  callbackUrl: '\u56DE\u8C03\u5730\u5740',
  copy: '\u590D\u5236',
  templateId: '\u6D88\u606F\u6A21\u677FID',
  templateTip:
    '\u8BF7\u5728\u5FAE\u4FE1\u516C\u4F17\u53F7\u540E\u53F0\u7533\u8BF7\u6D88\u606F\u6A21\u677F\u3002\u7528\u6237\u6210\u4E3A\u6D3B\u8DC3\u7528\u6237\u540E\u53EF\u63A5\u6536\u6A21\u677F\u901A\u77E5\u3002',
  services: '\u5F00\u542F\u670D\u52A1',
  visitor: '\u8BBF\u5BA2',
  cube: '\u9B54\u65B9',
  address: '\u5730\u5740',
  save: '\u4FDD\u5B58',
  reset: '\u91CD\u7F6E',
  loadFailed: '\u52A0\u8F7D\u5FAE\u4FE1\u914D\u7F6E\u5931\u8D25',
  saveOk: '\u4FDD\u5B58\u6210\u529F',
  saveFailed: '\u4FDD\u5B58\u5931\u8D25',
  coordsInvalid: '\u5750\u6807\u683C\u5F0F\u65E0\u6548',
  callbackEmpty: '\u56DE\u8C03\u5730\u5740\u4E3A\u7A7A',
  copied: '\u5DF2\u590D\u5236',
  copyFailed: '\u590D\u5236\u5931\u8D25',
  // jdy2-wxbind: copy cleanup —— 令牌、消息模板改为选填，原来的必填提示不用了
};

const loading = ref(false);
const saving = ref(false);
const qrDialogVisible = ref(false);
const formRef = ref<FormInstance>();

const snapshot = ref<WeixinConfigDto | null>(null);

const form = reactive<WechatConfigForm>({
  companyName: '',
  callbackUrl: '',
  token: '',
  appId: '',
  appSecret: '',
  messageTemplateId: '',
  enableVisitor: false,
  enableCube: false,
  address: '',
  coordinates: '',
});

/** jdy2-wxbind: secret keep —— 密码已经存过、AppID 也没换时，留空就是不变 */
const keepSecret = computed(
  () =>
    Boolean(snapshot.value?.appsecret_set) &&
    form.appId.trim() === (snapshot.value?.appid ?? ''),
);

const formRules: FormRules<WechatConfigForm> = {
  appId: [{ required: true, message: '请填写 AppID', trigger: 'blur' }],
  appSecret: [
    {
      validator: (_rule, value, callback) => {
        if (String(value ?? '').trim() || keepSecret.value) callback();
        else if (snapshot.value?.appsecret_set) {
          callback(new Error('换了 AppID，AppSecret 也要重新填'));
        } else callback(new Error('请填写 AppSecret'));
      },
      trigger: 'blur',
    },
  ],
};

function applyConfig(dto: WeixinConfigDto) {
  snapshot.value = dto;
  form.companyName = dto.company_name ?? '';
  form.callbackUrl = dto.callback_url ?? '';
  form.token = dto.token ?? '';
  form.appId = dto.appid ?? '';
  form.appSecret = ''; // jdy2-wxbind: secret blank 后台不回传，存过也显示为空
  form.messageTemplateId = dto.msg_template_id ?? '';
  form.enableVisitor = Boolean(dto.enable_visitor);
  form.enableCube = Boolean(dto.enable_cube);
  form.address = dto.address ?? '';
  form.coordinates = formatCoordinates(dto.lng, dto.lat);
}

async function loadConfig() {
  loading.value = true;
  try {
    const dto = await fetchWeixinConfig();
    applyConfig(dto);
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, t.loadFailed));
  } finally {
    loading.value = false;
  }
}

async function validateForm() {
  if (!formRef.value) return false;
  try {
    await formRef.value.validate();
    return true;
  } catch {
    return false;
  }
}

async function handleSave() {
  if (!canEdit.value) return;
  const valid = await validateForm();
  if (!valid) return;

  let lng: number | null = null;
  let lat: number | null = null;
  try {
    ({ lng, lat } = parseCoordinates(form.coordinates));
  } catch (error) {
    ElMessage.error(error instanceof Error ? error.message : t.coordsInvalid);
    return;
  }

  saving.value = true;
  try {
    const dto = await saveWeixinConfig({
      // jdy2-wxbind: token omit 后台没给令牌、用户也没填时不传，免得把存着的清掉
      ...(form.token.trim() || snapshot.value?.token ? { token: form.token.trim() } : {}),
      appid: form.appId.trim(),
      // jdy2-wxbind: secret omit 留空就不传这个字段
      ...(form.appSecret.trim() ? { appsecret: form.appSecret.trim() } : {}),
      // 隐藏时不传，后台存着的模板 ID 原样保留
      ...(WECHAT_TEMPLATE_MESSAGE_VISIBLE ? { msg_template_id: form.messageTemplateId.trim() || null } : {}),
      enable_visitor: form.enableVisitor,
      enable_cube: form.enableCube,
      address: form.address.trim() || null,
      lng,
      lat,
    });
    // jdy2-wxbind: recheck tip
    const credentialsChanged =
      Boolean(form.appSecret.trim()) || form.appId.trim() !== (snapshot.value?.appid ?? '');
    applyConfig(dto);
    if (credentialsChanged) {
      ElMessage.warning({
        message: '已保存。AppID 或 AppSecret 变了，请到「手机端入口」接着绑定，重新检查一遍',
        duration: 8000,
      });
    } else ElMessage.success(t.saveOk);
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, t.saveFailed));
  } finally {
    saving.value = false;
  }
}

function handleReset() {
  if (snapshot.value) {
    applyConfig(snapshot.value);
    formRef.value?.clearValidate();
    return;
  }
  loadConfig();
}

function openRegisterQrDialog() {
  qrDialogVisible.value = true;
}

async function copyCallbackUrl() {
  const url = form.callbackUrl.trim();
  if (!url) {
    ElMessage.warning(t.callbackEmpty);
    return;
  }
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success(t.copied);
  } catch {
    ElMessage.error(t.copyFailed);
  }
}

onMounted(() => {
  loadConfig();
});
</script>

<template>
  <div v-loading="loading">
    <ElForm
      ref="formRef"
      :disabled="!canEdit"
      class="wechat-config-form"
      :model="form"
      :rules="formRules"
      data-jdy2="jdy2-wxbind: label width"
      label-width="170px"
      label-position="right"
    >
      <ElFormItem :label="t.companyName">
        <div class="wechat-config-form__inline wechat-config-form__inline--company">
          <ElInput v-model="form.companyName" :placeholder="t.companyName" disabled />
          <ElButton type="primary" plain @click="openRegisterQrDialog">{{ t.registerQr }}</ElButton>
        </div>
      </ElFormItem>

      <ElFormItem :label="t.callbackUrl">
        <div class="wechat-config-form__copy-box">
          <span class="wechat-config-form__copy-text">{{ form.callbackUrl || '-' }}</span>
          <ElButton
            class="wechat-config-form__copy-btn"
            type="primary"
            link
            @click="copyCallbackUrl"
          >
            {{ t.copy }}
          </ElButton>
        </div>
      </ElFormItem>

      <!-- jdy2-wxbind: config fields 叫法和微信开发者平台一致；只有 AppID 和 AppSecret 必填 -->
      <ElFormItem label="令牌(Token)" prop="token">
        <ElInput v-model="form.token" placeholder="选填，接收公众号消息时才用" />
      </ElFormItem>

      <ElFormItem label="AppID" prop="appId" required>
        <ElInput v-model="form.appId" placeholder="wx 开头的 18 位" />
      </ElFormItem>

      <ElFormItem label="AppSecret" prop="appSecret" :required="!keepSecret">
        <ElInput
          v-model="form.appSecret"
          :placeholder="keepSecret ? '已经保存过，不改就留空' : '32 位字母和数字'"
          autocomplete="new-password"
          show-password
        />
      </ElFormItem>

      <!-- jdy2-wxbind: where tip 去哪里拿 -->
      <ElFormItem label=" ">
        <ElAlert
          type="info"
          :closable="false"
          show-icon
          title="AppID 和 AppSecret 在微信开发者平台（developers.weixin.qq.com）的「我的业务 → 服务号 → 基础信息」里。第一次弄的话，建议回到「手机端入口」点「开始绑定公众号」，有图一步一步带着做。"
        />
      </ElFormItem>

      <ElFormItem v-if="WECHAT_TEMPLATE_MESSAGE_VISIBLE" :label="t.templateId" prop="messageTemplateId">
        <ElInput v-model="form.messageTemplateId" placeholder="选填，要发模板消息时才用" />
      </ElFormItem>

      <ElFormItem v-if="WECHAT_TEMPLATE_MESSAGE_VISIBLE" label=" ">
        <ElAlert type="info" :closable="false" show-icon :title="t.templateTip" />
      </ElFormItem>

      <ElFormItem :label="t.services">
        <ElCheckbox v-model="form.enableVisitor" :label="t.visitor" />
        <ElCheckbox v-model="form.enableCube" :label="t.cube" />
      </ElFormItem>

      <ElFormItem :label="t.address">
        <AmapAddressPicker
          v-model:address="form.address"
          v-model:coordinates="form.coordinates"
          :disabled="!canEdit || saving"
        />
      </ElFormItem>

      <ElFormItem label=" ">
        <div class="wechat-config-form__actions">
          <ElButton :disabled="!canEdit" type="primary" :loading="saving" @click="handleSave">
            {{ t.save }}
          </ElButton>
          <ElButton :disabled="saving" @click="handleReset">{{ t.reset }}</ElButton>
        </div>
      </ElFormItem>
    </ElForm>

    <WechatConfigDialog v-model="qrDialogVisible" :company-id="snapshot?.company_id ?? 0" />
  </div>
</template>

<style scoped lang="scss">
.wechat-config-form {
  --wechat-config-form-row-width: 630px;
  padding-bottom: 8px;

  :deep(.el-form-item) {
    margin-bottom: 18px;
  }

  :deep(.el-form-item__label) {
    align-items: center;
    height: 32px;
    padding-right: 12px;
    color: var(--el-text-color-primary);
    font-size: var(--el-font-size-base);
    line-height: 32px;
  }

  :deep(.el-form-item__content) {
    width: var(--wechat-config-form-row-width);
    max-width: 100%;
    color: var(--el-text-color-regular);
    font-size: var(--el-font-size-base);
    line-height: 32px;
  }

  :deep(.el-input) {
    width: 100%;
  }

  :deep(.el-checkbox) {
    margin-right: 24px;
  }

  :deep(.el-checkbox__label) {
    color: var(--el-text-color-regular);
    font-size: var(--el-font-size-base);
  }

  :deep(.el-alert) {
    width: 100%;
  }

  :deep(.el-alert__title) {
    font-size: var(--el-font-size-base);
    line-height: 1.6;
  }

  :deep(.el-button) {
    min-width: 80px;
  }
}

.wechat-config-form__inline {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
}

.wechat-config-form__inline--company {
  :deep(.el-input) {
    flex: 1;
    width: auto;
    min-width: 0;
  }

  :deep(.el-button) {
    flex-shrink: 0;
  }
}

.wechat-config-form__copy-box {
  display: flex;
  align-items: center;
  width: 100%;
  min-height: 32px;
  padding: 0 0 0 12px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: var(--el-border-radius-base);
  background: var(--el-fill-color-light);
}

.wechat-config-form__copy-text {
  flex: 1;
  min-width: 0;
  padding: 6px 0;
  color: var(--el-color-success);
  font-size: var(--el-font-size-base);
  line-height: 1.5;
  word-break: break-all;
}

.wechat-config-form__copy-btn {
  flex-shrink: 0;
  min-width: 56px;
  padding: 0 12px;
  border-left: 1px solid var(--el-border-color-lighter);
}

.wechat-config-form__actions {
  display: flex;
  align-items: center;
  gap: 8px;
  padding-top: 4px;
  padding-bottom: 4px;
}
</style>
