<script setup lang="ts">
// jdy2-g5: share link backend —— 原前端演示版（分享信息存本机浏览器）作废，改为后端分享链接，见 jdy2-share-link-dialog.vue
import Jdy2ShareLinkDialog from './jdy2-share-link-dialog.vue';

defineOptions({ name: 'SystemManageShareLinkDialog' });

const visible = defineModel<boolean>('visible', { required: true });

withDefaults(
  defineProps<{
    systemAppId?: number;
    columnId?: number;
    definitionId?: number;
    formTitle?: string;
  }>(),
  { systemAppId: undefined, columnId: undefined, definitionId: undefined, formTitle: '' },
);
</script>

<template>
  <Jdy2ShareLinkDialog
    v-model:visible="visible"
    :system-app-id="systemAppId"
    :column-id="columnId"
    :form-title="formTitle"
  />
</template>
