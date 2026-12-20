<script setup lang="ts">
import { ElIcon } from 'element-plus';
import { WarningFilled } from '@element-plus/icons-vue';
import AttachmentChip from './attachment-chip.vue';
import type { UserItem } from './thread';

/** 我说的一句话，靠右；带的附件在气泡下面；没发出去的就地给「重新发送」。 */
defineOptions({ name: 'AiStudioUserMessage' });

defineProps<{ item: UserItem; busy: boolean }>();
const emit = defineEmits<{ resend: []; edit: []; discard: [] }>();
</script>

<template>
  <div class="mine" :class="`is-${item.state}`">
    <div v-if="item.selection" class="mine__scope">针对选中的{{ item.selection }}</div>
    <div v-if="item.text" class="mine__bubble">{{ item.text }}</div>
    <div v-if="item.attachments.length" class="mine__files">
      <AttachmentChip v-for="a in item.attachments" :key="a.id" :attachment="a" />
    </div>
    <div v-if="item.state === 'failed'" class="mine__failed" role="alert">
      <ElIcon :size="14"><WarningFilled /></ElIcon>
      <span class="mine__reason">{{ item.error || '没有发出去' }}</span>
      <button type="button" class="mine__act is-main" :disabled="busy" @click="emit('resend')">重新发送</button>
      <button type="button" class="mine__act" @click="emit('edit')">改一改</button>
      <button type="button" class="mine__act" @click="emit('discard')">删除</button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.mine {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 6px;
  padding-left: 40px;
}

.mine__scope {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.mine__bubble {
  max-width: 100%;
  padding: 9px 13px;
  border-radius: 14px 14px 4px;
  background: var(--el-color-primary-light-9);
  color: var(--el-text-color-primary);
  font-size: 14px;
  line-height: 1.65;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.mine__files {
  display: flex;
  max-width: 100%;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
}

.mine__failed {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 2px 8px;
  font-size: 13px;
  color: var(--el-color-danger);
}

.mine__reason {
  margin-left: -2px;
  overflow-wrap: anywhere;
}

.mine__act {
  padding: 0;
  border: 0;
  background: none;
  color: var(--el-text-color-secondary);
  font: inherit;
  cursor: pointer;

  &:hover {
    color: var(--el-text-color-primary);
  }

  &.is-main {
    color: var(--el-color-primary);
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.5;
  }
}
</style>
