<script setup lang="ts">
/** @deprecated 请改从 `@/views/message-service/shared/tip-circle.vue` 引入 */
import TipCircle from '../../shared/tip-circle.vue';

defineOptions({ inheritAttrs: false });
</script>

<template>
  <TipCircle v-bind="$attrs" />
</template>
