<script setup lang="ts">
import { ElDrawer } from 'element-plus';
import { AdminReviewPanel, type ReviewApi } from '@/components/admin-review';

/** 重要改动要第二个人审核：在这里看改前改后，通过或拒绝。自己提交的只能撤回 */
defineProps<{ api: ReviewApi }>();
const emit = defineEmits<{ changed: [] }>();
const open = defineModel<boolean>({ required: true });
</script>

<template>
  <ElDrawer v-model="open" title="等第二个人审核的改动" size="640px" append-to-body destroy-on-close>
    <p class="reviews__lead">
      这些改动还没有生效。别人提交的由你来审核，看清改前改后再决定；自己提交的要请另一位平台管理员审核。
    </p>
    <AdminReviewPanel
      :api="api"
      title="待审核"
      empty-text="现在没有要审核的改动"
      @changed="emit('changed')"
    />
  </ElDrawer>
</template>

<style scoped lang="scss">
.reviews__lead {
  margin: 0 0 14px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
  line-height: 1.7;
}
</style>
