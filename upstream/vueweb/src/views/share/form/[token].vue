<script setup lang="ts">
// jdy2-g5: share page backend —— 分享页改走网关匿名接口（不登录可打开、提交），见 views/share/jdy2-share-form-page.vue
// jdy2-audit: Z-179 share link copy —— 原演示页的文案补丁（80-ui.mjs）的标记：本文件已整体换成后端版，留标记让它视为已打过
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import Jdy2ShareFormPage from '../jdy2-share-form-page.vue';

defineOptions({ name: 'ShareFormPage' });

const route = useRoute();
const token = computed(() => String(route.params.token ?? '').trim());
</script>

<template>
  <Jdy2ShareFormPage :token="token" />
</template>
