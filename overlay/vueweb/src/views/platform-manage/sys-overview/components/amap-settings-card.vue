<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import { ElAlert, ElButton, ElCard, ElForm, ElFormItem, ElInput, ElMessage, ElMessageBox, ElTag } from 'element-plus';
import { type AmapSettingsView, amapErrorMessage, clearAmapSettings, fetchAmapSettings, saveAmapSettings, testAmapSettings } from '@/service/api/amap';

/**
 * 平台管理 → 系统设置 → 功能开关与接入状态 →「高德地图」。
 * 保存后只显示后 4 位；安全密钥加密存在服务器上，不会出现在网页里。
 */
defineOptions({ name: 'AmapSettingsCard' });

const view = ref<AmapSettingsView | null>(null);
const loadError = ref('');
const busy = ref<'' | 'load' | 'save' | 'test' | 'clear'>('');
const result = ref<{ passed: boolean; message: string } | null>(null);
const form = reactive({ key: '', code: '' });
const host = window.location.hostname;

const keyHint = computed(() => (view.value?.key_set ? `已保存，后 4 位是 ${view.value.key_tail}，不改就留空` : '高德后台里的 Key'));
const codeHint = computed(() =>
  view.value?.security_set ? `已保存，后 4 位是 ${view.value.security_tail}，不改就留空` : '高德后台里和这个 Key 同一行的「安全密钥」',
);

async function run(kind: 'load' | 'save' | 'test' | 'clear', fallback: string, job: () => Promise<void>) {
  if (busy.value) return;
  busy.value = kind;
  try {
    await job();
  } catch (e) {
    const text = amapErrorMessage(e, fallback);
    if (kind === 'load') loadError.value = text;
    else ElMessage.error(text);
  } finally {
    busy.value = '';
  }
}

function load() {
  loadError.value = '';
  return run('load', '高德地图的配置没读出来，请刷新再试', async () => {
    view.value = await fetchAmapSettings();
  });
}

function save() {
  return run('save', '保存失败，请再试一次', async () => {
    const key = form.key.trim();
    const code = form.code.trim();
    view.value = await saveAmapSettings({ ...(key ? { key } : {}), ...(code ? { security_code: code } : {}) });
    form.key = '';
    form.code = '';
    result.value = null;
    ElMessage.success('已保存，点「试一下」看看能不能用');
  });
}

function test() {
  return run('test', '没试成，请稍后再试', async () => {
    result.value = await testAmapSettings();
  });
}

async function clear() {
  try {
    await ElMessageBox.confirm('清空后，选地址的地图会停用，地址和坐标仍然可以手动填。确定清空吗？', '清空高德配置', {
      type: 'warning',
      confirmButtonText: '清空',
      cancelButtonText: '不清空',
    });
  } catch {
    return;
  }
  await run('clear', '清空失败，请再试一次', async () => {
    view.value = await clearAmapSettings();
    result.value = null;
    ElMessage.success('已清空');
  });
}

onMounted(load);
</script>

<template>
  <ElCard shadow="never" class="mb-3" data-jdy2="amap-settings">
    <div class="mb-2 flex flex-wrap items-center gap-2">
      <span class="font-600">高德地图</span>
      <ElTag v-if="view" size="small" :type="view.configured ? 'success' : 'info'">{{ view.configured ? '已配置' : '未配置' }}</ElTag>
      <span class="text-12px text-[var(--el-text-color-secondary)]">
        「微信配置」里选地址用。全平台共用一份，安全密钥只存在服务器上，网页里看不到。
      </span>
    </div>
    <ElAlert v-if="loadError" type="error" :title="loadError" :closable="false" class="mb-3">
      <ElButton link type="primary" @click="load">重新读取</ElButton>
    </ElAlert>
    <ElAlert v-if="view?.security_broken" type="warning" title="存着的安全密钥读不出来了，请重新填一次 Key 和安全密钥" :closable="false" class="mb-3" />
    <ElForm v-if="view" label-width="90px" class="max-w-640px" autocomplete="off" @submit.prevent="save">
      <ElFormItem label="Key">
        <ElInput v-model="form.key" :placeholder="keyHint" name="amap-web-key" autocomplete="off" maxlength="80" />
      </ElFormItem>
      <ElFormItem label="安全密钥">
        <ElInput v-model="form.code" type="password" show-password :placeholder="codeHint" name="amap-security" autocomplete="new-password" maxlength="80" />
      </ElFormItem>
      <ElFormItem label=" ">
        <ElButton type="primary" native-type="submit" :loading="busy === 'save'" :disabled="!form.key.trim() && !form.code.trim()">保存</ElButton>
        <ElButton :loading="busy === 'test'" :disabled="!view.configured" @click="test">试一下</ElButton>
        <ElButton v-if="view.key_set || view.security_set || view.security_broken" :loading="busy === 'clear'" @click="clear">清空</ElButton>
      </ElFormItem>
    </ElForm>
    <ElAlert v-if="result" :type="result.passed ? 'success' : 'error'" :title="result.message" :closable="false" class="mb-3">
      <template v-if="result.passed">
        还差一步：这里只试了 Key、安全密钥和查地址，没有试地图画面。请再到「微信服务号 → 高级设置」选地址的地方实际看一次，地图能显示、输入地址能自动填坐标，才算全好了。
      </template>
    </ElAlert>
    <div class="text-12px leading-20px text-[var(--el-text-color-secondary)]">
      怎么拿：打开高德开放平台（lbs.amap.com）→ 控制台 → 应用管理 → 添加 Key，服务平台选「Web端(JS API)」，域名白名单填
      <b>{{ host }}</b>。建好后把 Key 和安全密钥复制到这里，两个是一对，换的时候要一起换。
    </div>
  </ElCard>
</template>
