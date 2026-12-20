<script setup lang="ts">
import { type ApprovalTimelineItem, approvalTimelineItemType } from '../utils/timeline';
import SignatureImage from './signature-image.vue';

defineOptions({ name: 'ApprovalTimeline' });

defineProps<{ items: ApprovalTimelineItem[] }>();
</script>

<template>
  <ElTimeline>
    <ElTimelineItem
      v-for="(item, idx) in items"
      :key="idx"
      :type="approvalTimelineItemType(item.tone)"
      :icon="item.icon"
      size="large"
      :timestamp="item.time || ''"
      placement="top"
    >
      <div>{{ item.text }}</div>
      <div v-if="item.comment" class="approval-timeline__comment">{{ item.comment }}</div>
      <SignatureImage
        v-if="item.signatureFileId"
        class="approval-timeline__signature"
        :file-id="item.signatureFileId"
      />
    </ElTimelineItem>
  </ElTimeline>
</template>

<style scoped lang="scss">
.approval-timeline {
  &__comment {
    margin-top: 6px;
    padding: 6px 8px;
    font-size: 12px;
    line-height: 1.6;
    color: var(--el-text-color-regular);
    white-space: pre-wrap;
    word-break: break-word;
    border-radius: 4px;
    background: var(--el-fill-color-light);
  }

  &__signature {
    margin-top: 6px;
  }
}
</style>
