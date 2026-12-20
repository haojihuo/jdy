<script setup lang="ts">
defineOptions({ name: 'MessagePushTipCircle' });

withDefaults(
  defineProps<{
    content: string;
    width?: number | string;
  }>(),
  {
    width: 280,
  },
);
</script>

<template>
  <ElPopover :width="width" placement="top" trigger="click" :teleported="true">
    <p class="message-push-tip-circle__body">{{ content }}</p>
    <template #reference>
      <button type="button" class="message-push-tip-circle" aria-label="查看说明" @click.stop>
        ?
      </button>
    </template>
  </ElPopover>
</template>

<style scoped lang="scss">
.message-push-tip-circle {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
  margin-left: 6px;
  padding: 0;
  border: 1px solid #c0c4cc;
  border-radius: 50%;
  background: #fff;
  color: #909399;
  font-size: 11px;
  line-height: 1;
  vertical-align: middle;
  cursor: pointer;

  &:hover {
    border-color: #409eff;
    color: #409eff;
  }
}

.message-push-tip-circle__body {
  margin: 0;
  color: #606266;
  font-size: 13px;
  line-height: 1.5;
  white-space: pre-wrap;
}
</style>
