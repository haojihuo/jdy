<script setup lang="ts">
import {
  SHUT_TEXT,
  type SystemShutKind,
} from '@/views/basic-settings/cube-system/system-config/close/system-close-model';

defineOptions({ name: 'SystemShutNotice' });

defineProps<{ kind: SystemShutKind }>();
</script>

<template>
  <div class="h-full w-full flex flex-1 items-center justify-center bg-[var(--el-bg-color)] p-24px" role="status">
    <ElEmpty :image-size="96" :description="SHUT_TEXT[kind]">
      <ElButton type="primary" @click="$router.push({ path: '/' })">回到首页</ElButton>
    </ElEmpty>
  </div>
</template>
