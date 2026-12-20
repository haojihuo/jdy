<script setup lang="ts">
import type { JoinTypeKey } from './joinExamples';
import JoinFieldMapper, {
  type JoinConditionRow,
  type JoinFieldOption,
} from './JoinFieldMapper.vue';
import JoinTypeTabs from './JoinTypeTabs.vue';

/**
 * 关联节点配置区左侧：关联类型 + 连接字段映射。
 * 数据流仍由父组件（FlowDesignerPage）持有，此处仅展示与派发事件，不改变保存语义。
 */
defineProps<{
  joinType: JoinTypeKey;
  rows: JoinConditionRow[];
  leftFieldOptions: JoinFieldOption[];
  rightFieldOptions: JoinFieldOption[];
  leftSourceName: string;
  rightSourceName: string;
}>();

defineEmits<{
  'update:joinType': [value: JoinTypeKey];
  patchRow: [payload: { id: string; leftField?: string; rightField?: string }];
  add: [];
  remove: [id: string];
}>();
</script>

<template>
  <div class="jcp">
    <section class="jcp__section">
      <h3 class="jcp__heading">关联类型</h3>
      <JoinTypeTabs
        :model-value="joinType"
        @update:model-value="$emit('update:joinType', $event)"
      />
    </section>
    <JoinFieldMapper
      :rows="rows"
      :left-field-options="leftFieldOptions"
      :right-field-options="rightFieldOptions"
      :left-source-name="leftSourceName"
      :right-source-name="rightSourceName"
      @patch-row="$emit('patchRow', $event)"
      @add="$emit('add')"
      @remove="$emit('remove', $event)"
    />
  </div>
</template>

<style scoped>
.jcp {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}
.jcp__section {
  display: flex;
  flex-direction: column;
  gap: 10px;
}
.jcp__heading {
  margin: 0;
  font-size: 13px;
  font-weight: 600;
  color: var(--df-text-primary, #0f172a);
}
</style>
