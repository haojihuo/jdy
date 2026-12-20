<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（需求 4 向下发起）：「发起人的下属」「指定部门」两种来源的配置。
 * 解析在 workflow-service App\Jdy2\DownwardApprovers，口径见 product/47 第 3.2 节。
 */
import { computed, watch } from 'vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { SourceConfig } from '../types';
import ConditionDeptSelect from './condition-dept-select.vue';

const props = defineProps<{ config: SourceConfig; targetLabel: string }>();
const ctx = useFlowDesigner();

/** 通过 computed 别名读写，避免直接改 prop */
const cfg = computed(() => props.config);

// 切到这两种来源时补齐默认值，面板才绑得上
watch(
  () => props.config.mode,
  () => {
    const c = cfg.value;
    c.subordinateScope ??= 'childLeaders';
    c.deptPick ??= 'members';
    c.includeChildDepts ??= false;
    c.depts ??= [];
  },
  { immediate: true },
);
</script>

<template>
  <div v-if="cfg.mode === 'subordinates'" class="form-item" data-ai="approval.downward.subordinates">
    <label>发给哪些下属</label>
    <ElRadioGroup v-model="cfg.subordinateScope" class="col-radio" :disabled="ctx.readonly.value">
      <ElRadio value="childLeaders">下级部门的负责人（如各门店店长）</ElRadio>
      <ElRadio value="members">所负责部门的全部成员</ElRadio>
    </ElRadioGroup>
    <ElCheckbox v-model="cfg.includeChildDepts" :disabled="ctx.readonly.value">
      {{ cfg.subordinateScope === 'childLeaders' ? '所有下级部门（不只直属）' : '含下级部门的成员' }}
    </ElCheckbox>
    <p class="form-hint">
      按发起人在「组织权限 / 内部组织」里担任负责人的部门来找，不含发起人自己、不含离职人员。
      发起人不是任何部门的负责人时找不到人，按「高级设置 → {{ targetLabel }}为空时」处理。
    </p>
  </div>

  <div v-else-if="cfg.mode === 'deptMembers'" class="form-item" data-ai="approval.downward.depts">
    <label>选择部门</label>
    <ConditionDeptSelect
      :model-value="cfg.depts || []"
      placeholder="未选择部门"
      @update:model-value="(v) => (cfg.depts = v)"
    />
    <ElRadioGroup v-model="cfg.deptPick" :disabled="ctx.readonly.value">
      <ElRadio value="members">全部成员</ElRadio>
      <ElRadio value="leaders">只发给负责人</ElRadio>
    </ElRadioGroup>
    <ElCheckbox v-model="cfg.includeChildDepts" :disabled="ctx.readonly.value">含下级部门</ElCheckbox>
    <p class="form-hint">按提交时的组织架构取人，不含发起人自己、不含离职人员。</p>
  </div>
</template>

<style scoped lang="scss">
.form-item {
  display: flex;
  flex-direction: column;
  gap: 8px;

  > label {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.col-radio {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
}

.form-hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}
</style>
