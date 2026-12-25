<script setup lang="ts">
import { ref } from 'vue';
import { ElButton, ElDialog, ElMessage, ElSwitch } from 'element-plus';
import { contextErrorMessage, fetchContextSettings, saveContextSettings } from '@/service/api/ai-context';
import { extName } from '@/utils/ext-name';

/**
 * AI 系统设置 → 「附件与联网」（AI 生成增强 · AIK）：企业明确关闭 studio 的附件分析与联网调研。
 * 默认都开；关掉后 studio 的附件 / 联网按钮置灰并写明原因。只有 AI 管理员（企业超管天然是）能改，接口 PUT context/settings。
 * 另外，企业在「AI 小工具 → 外部 AI 授权」里明确关闭外部 AI 时，附件与联网也一并不可用。
 * 授权说明（总控定，XA · RA P2-12）：生成主链路一直使用第三方大模型（原为 DeepSeek，现可为 Kimi），不受外部 AI 授权约束，这里写明。
 */
defineOptions({ name: 'AiSystemContextSettingsDialog' });

const visible = ref(false);
const loading = ref(false);
const saving = ref(false);
const attachments = ref(true);
const webSearch = ref(true);

async function open() {
  visible.value = true;
  loading.value = true;
  try {
    const s = await fetchContextSettings();
    attachments.value = s.attachments_enabled;
    webSearch.value = s.web_search_enabled;
  } catch (err) {
    ElMessage.error(contextErrorMessage(err, '读取设置失败'));
  } finally {
    loading.value = false;
  }
}

async function save() {
  saving.value = true;
  try {
    await saveContextSettings({ attachments_enabled: attachments.value, web_search_enabled: webSearch.value });
    ElMessage.success('已保存');
    visible.value = false;
  } catch (err) {
    ElMessage.error(contextErrorMessage(err, '保存失败'));
  } finally {
    saving.value = false;
  }
}

defineExpose({ open });
</script>

<template>
  <ElDialog v-model="visible" title="附件与联网" width="460px" append-to-body>
    <div v-loading="loading" class="flex flex-col gap-4">
      <div class="flex items-start justify-between gap-3">
        <div>
          <div class="font-medium">附件分析</div>
          <div class="text-12px text-[var(--el-text-color-secondary)]">
            AI 生成工作台里上传图片 / 文档，附件会发送给第三方大模型（如 Kimi）分析。
          </div>
        </div>
        <ElSwitch v-model="attachments" />
      </div>
      <div class="flex items-start justify-between gap-3">
        <div>
          <div class="font-medium">联网调研</div>
          <div class="text-12px text-[var(--el-text-color-secondary)]">
            AI 判断需要时联网搜索行业知识，检索词会发送给第三方大模型（如 Kimi）的搜索服务。
          </div>
        </div>
        <ElSwitch v-model="webSearch" />
      </div>
      <div class="text-12px text-[var(--el-text-color-placeholder)]">
        默认开启。企业在「{{ extName.center }} → 外部 AI 授权」里明确关闭外部 AI 时，这两项也不可用。
      </div>
      <div class="rounded bg-[var(--el-fill-color-light)] p-2 text-12px leading-18px text-[var(--el-text-color-secondary)]">
        授权说明：AI 生成的主链路（需求澄清、目录、字段、能力匹配、需求书、演示数据等）一直使用第三方大模型（DeepSeek、Kimi 等），
        企业的需求描述与表单结构会发送给这些模型处理；这部分不受上面两个开关和「外部 AI 授权」约束，外部 AI 授权只约束附件分析与联网调研。
      </div>
    </div>
    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :loading="saving" :disabled="loading" @click="save">保存</ElButton>
    </template>
  </ElDialog>
</template>
