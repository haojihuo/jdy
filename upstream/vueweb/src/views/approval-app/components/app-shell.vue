<script setup lang="ts">
import { useRouter } from 'vue-router';

defineOptions({ name: 'ApprovalAppShell' });

withDefaults(
  defineProps<{
    title: string;
    showBackHome?: boolean;
  }>(),
  { showBackHome: true },
);

const router = useRouter();

function goHome(): void {
  router.push('/home');
}
</script>

<template>
  <div class="h-full min-h-0">
    <ElCard class="h-full min-h-0 flex flex-col card-wrapper" shadow="never">
      <template #header>
        <div class="flex items-center justify-between gap-12px lt-sm:flex-col lt-sm:items-stretch">
          <p class="text-16px text-[var(--el-text-color-primary)] font-600">{{ title }}</p>
          <div class="flex flex-wrap items-center justify-end gap-12px">
            <slot name="actions" />
            <ElButton v-if="showBackHome" class="shrink-0" @click="goHome">返回主页</ElButton>
          </div>
        </div>
      </template>
      <div class="min-h-0 flex flex-col flex-1 px-20px pb-20px pt-20px">
        <slot />
      </div>
    </ElCard>
  </div>
</template>
