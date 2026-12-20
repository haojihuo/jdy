<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue';
import { formatBeijingNow } from './send-time';

defineOptions({ name: 'SendTimeHint' });

const nowLabel = ref(formatBeijingNow('YYYY-MM-DD HH:mm'));
let timer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
  timer = setInterval(() => {
    nowLabel.value = formatBeijingNow('YYYY-MM-DD HH:mm');
  }, 30_000);
});

onUnmounted(() => {
  if (timer) clearInterval(timer);
});
</script>

<template>
  <p class="message-push-send-time-hint">
    北京时间
    {{
      nowLabel
    }}，可选当前分钟或之后。未来时间：创建后到列表启用才会发；当前分钟：立刻发出，成功后显示「已发送」
  </p>
</template>

<style scoped lang="scss">
.message-push-send-time-hint {
  margin: 4px 0 0;
  color: #909399;
  font-size: 12px;
  line-height: 18px;
}
</style>
