<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { ElMessage } from 'element-plus';
import {
  WEIXIN_DOMAIN_VERIFY_FILENAME_PATTERN,
  type WeixinDomainVerifyBizType,
  type WeixinDomainVerifyDto,
  deleteWeixinDomainVerify,
  extractWeixinErrorMessage,
  fetchWeixinDomainVerifyList,
  saveWeixinDomainVerify,
} from '@/service/api/weixin';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { useWechatEditAccess } from '../use-wechat-access';

const canEdit = useWechatEditAccess();

defineOptions({ name: 'WechatDomainVerify' });

/** UI copy (unicode escapes keep Windows Write encoding stable) */
const t = {
  tip: '\u5728\u5FAE\u4FE1\u516C\u4F17\u5E73\u53F0\u4E0B\u8F7D\u6821\u9A8C\u6587\u4EF6\uFF0C\u9009\u62E9\u6216\u7C98\u8D34\u5185\u5BB9\u540E\u4FDD\u5B58\uFF1B\u5FAE\u4FE1\u5C06\u8BBF\u95EE\u4E0B\u65B9\u6821\u9A8C\u5730\u5740\u5B8C\u6210\u57DF\u540D\u9A8C\u8BC1\u3002',
  filename: '\u6587\u4EF6\u540D',
  content: '\u6587\u4EF6\u5185\u5BB9',
  bizType: '\u7528\u9014',
  selectFile: '\u9009\u62E9\u6587\u4EF6',
  save: '\u4FDD\u5B58',
  remove: '\u5220\u9664',
  copy: '\u590D\u5236',
  open: '\u6253\u5F00',
  verifyUrl: '\u6821\u9A8C\u5730\u5740',
  actions: '\u64CD\u4F5C',
  empty: '\u6682\u65E0\u6821\u9A8C\u6587\u4EF6',
  bizGeneral: '\u901A\u7528',
  bizJsSafe: 'JS \u5B89\u5168\u57DF\u540D',
  bizOauth: '\u7F51\u9875\u6388\u6743\u57DF\u540D',
  filenameInvalid:
    '\u6587\u4EF6\u540D\u683C\u5F0F\u4E0D\u6B63\u786E\uFF0C\u5E94\u5F62\u5982 MP_verify_xxx.txt',
  contentRequired: '\u8BF7\u586B\u5199\u6587\u4EF6\u5185\u5BB9',
  readFileFailed: '\u8BFB\u53D6\u6587\u4EF6\u5931\u8D25',
  loadFailed: '\u52A0\u8F7D\u6821\u9A8C\u6587\u4EF6\u5931\u8D25',
  saveOk: '\u4FDD\u5B58\u6210\u529F',
  saveFailed: '\u4FDD\u5B58\u5931\u8D25',
  deleteConfirm: '\u786E\u8BA4\u5220\u9664\u8BE5\u6821\u9A8C\u6587\u4EF6\uFF1F',
  deleteOk: '\u5DF2\u5220\u9664',
  deleteFailed: '\u5220\u9664\u5931\u8D25',
  copied: '\u5DF2\u590D\u5236',
  copyFailed: '\u590D\u5236\u5931\u8D25',
};

const BIZ_OPTIONS: Array<{ value: WeixinDomainVerifyBizType; label: string }> = [
  { value: 'js_safe', label: t.bizJsSafe },
  { value: 'oauth', label: t.bizOauth },
  { value: 'general', label: t.bizGeneral },
];

const loading = ref(false);
const saving = ref(false);
const items = ref<WeixinDomainVerifyDto[]>([]);
const fileInputRef = ref<HTMLInputElement | null>(null);

const form = reactive<{
  filename: string;
  content: string;
  bizType: WeixinDomainVerifyBizType;
}>({
  filename: '',
  content: '',
  bizType: 'js_safe',
});

function bizLabel(value: string) {
  return BIZ_OPTIONS.find((item) => item.value === value)?.label ?? t.bizGeneral;
}

async function loadList() {
  loading.value = true;
  try {
    items.value = await fetchWeixinDomainVerifyList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, t.loadFailed));
  } finally {
    loading.value = false;
  }
}

function triggerFilePick() {
  if (!canEdit.value) return;
  fileInputRef.value?.click();
}

async function handleFileChange(event: Event) {
  if (!canEdit.value) return;
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;

  try {
    form.filename = file.name.trim();
    form.content = (await file.text()).trim();
  } catch {
    ElMessage.error(t.readFileFailed);
  }
}

async function handleSave() {
  if (!canEdit.value) return;
  const filename = form.filename.trim();
  const content = form.content.trim();

  if (!WEIXIN_DOMAIN_VERIFY_FILENAME_PATTERN.test(filename)) {
    ElMessage.warning(t.filenameInvalid);
    return;
  }
  if (!content) {
    ElMessage.warning(t.contentRequired);
    return;
  }

  saving.value = true;
  try {
    await saveWeixinDomainVerify({ filename, content, biz_type: form.bizType });
    ElMessage.success(t.saveOk);
    form.filename = '';
    form.content = '';
    await loadList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, t.saveFailed));
  } finally {
    saving.value = false;
  }
}

async function handleDelete(row: WeixinDomainVerifyDto) {
  if (!canEdit.value) return;
  const accepted = await confirmDelete({
    title: t.remove,
    message: t.deleteConfirm,
  });
  if (!accepted) return;

  try {
    await deleteWeixinDomainVerify(row.id);
    ElMessage.success(t.deleteOk);
    await loadList();
  } catch (error) {
    ElMessage.error(extractWeixinErrorMessage(error, t.deleteFailed));
  }
}

async function copyUrl(url: string) {
  try {
    await navigator.clipboard.writeText(url);
    ElMessage.success(t.copied);
  } catch {
    ElMessage.error(t.copyFailed);
  }
}

onMounted(() => {
  loadList();
});
</script>

<template>
  <div v-loading="loading" class="wechat-domain-verify">
    <p class="wechat-domain-verify__tip">{{ t.tip }}</p>

    <div class="wechat-domain-verify__form">
      <ElSelect
        v-model="form.bizType"
        :disabled="!canEdit"
        class="wechat-domain-verify__biz"
        :placeholder="t.bizType"
      >
        <ElOption
          v-for="option in BIZ_OPTIONS"
          :key="option.value"
          :value="option.value"
          :label="option.label"
        />
      </ElSelect>
      <ElInput v-model="form.filename" :disabled="!canEdit" :placeholder="t.filename" />
      <ElInput v-model="form.content" :disabled="!canEdit" :placeholder="t.content" />
      <ElButton :disabled="!canEdit || saving" @click="triggerFilePick">
        {{ t.selectFile }}
      </ElButton>
      <ElButton :disabled="!canEdit" type="primary" :loading="saving" @click="handleSave">
        {{ t.save }}
      </ElButton>
      <input
        ref="fileInputRef"
        :disabled="!canEdit"
        class="wechat-domain-verify__file"
        type="file"
        accept=".txt,text/plain"
        @change="handleFileChange"
      />
    </div>

    <ElTable :data="items" size="small" border>
      <ElTableColumn :label="t.bizType" width="130">
        <template #default="{ row }">{{ bizLabel(row.biz_type) }}</template>
      </ElTableColumn>
      <ElTableColumn prop="filename" :label="t.filename" min-width="220" />
      <ElTableColumn :label="t.verifyUrl" min-width="300">
        <template #default="{ row }">
          <span class="wechat-domain-verify__url">{{ row.public_url }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn :label="t.actions" width="180" align="center">
        <template #default="{ row }">
          <ElButton type="primary" link @click="copyUrl(row.public_url)">{{ t.copy }}</ElButton>
          <ElButton
            type="primary"
            link
            :href="row.public_url"
            tag="a"
            target="_blank"
            rel="noopener noreferrer"
          >
            {{ t.open }}
          </ElButton>
          <ElButton :disabled="!canEdit" type="danger" link @click="handleDelete(row)">
            {{ t.remove }}
          </ElButton>
        </template>
      </ElTableColumn>
      <template #empty>{{ t.empty }}</template>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
.wechat-domain-verify {
  max-width: 1100px;
}

.wechat-domain-verify__tip {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.6;
}

.wechat-domain-verify__form {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 12px;
}

.wechat-domain-verify__form :deep(.el-input) {
  flex: 1;
  min-width: 200px;
}

.wechat-domain-verify__biz {
  width: 150px;
  flex-shrink: 0;
}

.wechat-domain-verify__file {
  display: none;
}

.wechat-domain-verify__url {
  color: var(--el-color-success);
  word-break: break-all;
}
</style>
