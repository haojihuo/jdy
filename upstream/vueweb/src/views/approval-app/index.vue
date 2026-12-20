<script setup lang="ts">
import { onMounted } from 'vue';
import { useRouter } from 'vue-router';

defineOptions({ name: 'ApprovalAppIndex' });

const router = useRouter();
onMounted(() => {
  router.replace('/approval-app/todo');
});
</script>

<template>
  <div />
</template>
