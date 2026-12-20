<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElAlert, ElButton, ElDialog, ElForm, ElFormItem, ElInput, ElMessage } from 'element-plus';
import { type LaunchItem, launchErrorInfo, saveLaunchItem } from '@/service/api/launch';
import { CARD_META, checkForm, fieldPlaceholder, initialForm } from './launch-cards';

/**
 * 填写一项资料。密钥类只能写不能读：打开时是空的，留空 = 不改；关掉对话框立即清空内存里的内容。
 * 「保存」只放进「待测试」，客户看到的不变；测试通过才切换。
 */
defineOptions({ name: 'LaunchForm' });

const props = defineProps<{ item: LaunchItem | null }>();
const emit = defineEmits<{ close: []; saved: [item: LaunchItem]; stale: [] }>();

const visible = computed({ get: () => props.item !== null, set: (v) => !v && emit('close') });
const meta = computed(() => (props.item ? CARD_META[props.item.item] : null));
const form = ref<Record<string, string>>({});
const errors = ref<Record<string, string>>({});
const notice = ref('');
const saving = ref(false);
const hasSecret = computed(() => (meta.value?.fields ?? []).some((f) => f.kind !== 'text'));

/** 表单比屏幕长时，把第一处错误滚到看得见的地方 */
async function showProblem() {
  await nextTick();
  document.querySelector('.lf-dialog .el-form-item.is-error, .lf-dialog .el-alert')?.scrollIntoView({ block: 'center' });
}

watch(
  () => props.item,
  (now, old) => {
    if (!now) {
      form.value = {};
      errors.value = {};
      notice.value = '';
      return;
    }
    // 同一项刷新了版本（别人刚改过）：保留已经输入的
    if (old?.item !== now.item) {
      form.value = initialForm(CARD_META[now.item], now.fields);
      errors.value = {};
      notice.value = '';
    }
  },
);

function readFile(key: string, e: Event) {
  const input = e.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  if (file.size > 16 * 1024) {
    errors.value = { ...errors.value, [key]: '这个文件太大，不像是密钥文件' };
    return;
  }
  const reader = new FileReader();
  reader.onload = () => {
    form.value = { ...form.value, [key]: String(reader.result ?? '') };
    errors.value = { ...errors.value, [key]: '' };
  };
  reader.onerror = () => ElMessage.error('文件读取失败，请改用粘贴');
  reader.readAsText(file);
}

async function submit() {
  const it = props.item;
  if (!it || !meta.value || saving.value) return;
  errors.value = checkForm(it.item, meta.value, form.value, it.fields);
  if (Object.keys(errors.value).length) {
    void showProblem();
    return;
  }
  saving.value = true;
  notice.value = '';
  try {
    const next = await saveLaunchItem(it.item, it.version, { ...form.value });
    emit('saved', next);
  } catch (e) {
    const info = launchErrorInfo(e);
    if (info.cancelled) return;
    errors.value = info.fields;
    notice.value = info.code === 'LAUNCH_INVALID' ? '还没保存：标红的内容需要修改' : info.message;
    if (info.code === 'LAUNCH_CONFLICT') {
      notice.value = '刚才有别人改过这一项，你的内容没有保存。请先和对方确认，再点一次「保存」会覆盖对方填的。';
      emit('stale');
    }
    void showProblem();
  } finally {
    saving.value = false;
  }
}
</script>

<template>
  <ElDialog v-model="visible" :title="meta ? `填写：${meta.title}` : ''" width="560px" class="lf-dialog" align-center destroy-on-close :close-on-click-modal="false">
    <ElForm v-if="item && meta" label-position="top" autocomplete="off" :data-test="`launch-form-${item.item}`" @submit.prevent="submit">
      <ElAlert v-if="notice" :title="notice" type="error" show-icon :closable="false" class="mb-12px" />
      <p class="lf-where">去哪里拿：{{ meta.where }}</p>
      <ElFormItem v-for="f in meta.fields" :key="f.key" :error="errors[f.key]" :required="!f.optional">
        <template #label>{{ f.label }}<span v-if="f.optional" class="lf-muted">（可以不填）</span></template>
        <ElInput
          v-model="form[f.key]"
          :type="f.kind === 'pem' ? 'textarea' : f.kind === 'secret' ? 'password' : 'text'"
          :rows="4"
          :placeholder="fieldPlaceholder(f, item.fields[f.key])"
          :name="`launch-${f.key}`"
          :autocomplete="f.kind === 'secret' ? 'new-password' : 'off'"
          spellcheck="false"
          :class="{ 'lf-pem': f.kind === 'pem' }"
          @paste="f.key === 'payee_account_confirm' ? $event.preventDefault() : undefined"
        />
        <div class="lf-hint">
          <label v-if="f.kind === 'pem'" class="lf-file">
            或者选择文件
            <input type="file" accept=".pem,.txt,.key" @change="readFile(f.key, $event)" />
          </label>
          <span v-if="f.hint">{{ f.hint }}</span>
        </div>
      </ElFormItem>
      <p class="lf-muted">保存后客户看到的不会马上变，{{ item.item === 'BANK_TRANSFER' ? '核对' : '测试' }}通过才会启用。<template v-if="hasSecret">密钥加密保存，以后谁都看不到原文，包括你自己。</template></p>
    </ElForm>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" data-test="launch-save" @click="submit">
        {{ item?.item === 'BANK_TRANSFER' ? '保存，下一步核对' : '保存并测试' }}
      </ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.lf-where {
  margin: 0 0 14px;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-fill-color-light);
  line-height: 1.6;
}

.lf-muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.lf-hint {
  display: flex;
  gap: 12px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.lf-file {
  color: var(--el-color-primary);
  cursor: pointer;

  input {
    position: absolute;
    width: 1px;
    height: 1px;
    opacity: 0;
  }
}

/* 私钥粘贴后不直接露在屏幕上 */
.lf-pem :deep(textarea) {
  font-family: ui-monospace, monospace;
  font-size: 12px;
  -webkit-text-security: disc;
}
</style>

<style lang="scss">
/* 微信支付要填的多：内容自己滚动，「保存」一直看得见。对话框挂在 body 上，所以不能写在 scoped 里 */
.lf-dialog .el-dialog__body {
  max-height: calc(100vh - 170px);
  overflow-y: auto;
}
</style>
