<script setup lang="ts">
import StandardDialog from '@/components/common/standard-dialog.vue';
import ApprovalFormView from '@/views/approval-app/components/approval-form-view.vue';
import type { RecordTarget } from './record-access';

/**
 * 只读查看一条表单记录：自定义页面里点一行（sdk.open({ source, record })）打开的就是它。
 * 表单结构和内容都走平台自己的接口取；看不看得到在打开之前已经用访问者的身份问过了（record-access.ts）。
 */
defineOptions({ name: 'CustomPageRecordDialog' });

defineProps<{ target: RecordTarget }>();

const visible = defineModel<boolean>('visible', { required: true });
</script>

<template>
  <StandardDialog v-model="visible" :title="target.title" width="1040px" top="7vh" class="custom-page-record">
    <div class="cube-form-preview-shell custom-page-record__form">
      <ApprovalFormView
        :key="`${target.columnId}-${target.recordId}`"
        :schema="target.schema"
        :form-instance-id="target.recordId"
        :system-id="target.systemId"
        :column-id="target.columnId"
        :form-definition-id="target.definitionId"
      />
    </div>
  </StandardDialog>
</template>

<style lang="scss">
.custom-page-record {
  .el-dialog__body {
    max-height: 76vh;
    padding: 0;
    overflow: auto;
  }
}

.custom-page-record__form {
  padding: 16px 20px 20px;
}
</style>
