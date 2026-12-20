<script setup lang="ts">
import { ElDrawer, ElOption, ElSelect } from 'element-plus';
import { useFlowDesigner } from '../use-flow-designer';
import type { RevokeRule } from '../types';

/**
 * 流程设置：主体是发起人、或作用于整条实例的配置。
 *
 * 和右侧节点面板刻意分开——那块是属性检查器，内容跟着选中的节点走；
 * 这里的东西不属于任何节点，混进去会让人分不清自己正在改的是哪一层。
 */
defineOptions({ name: 'ApprovalFlowSettingsDrawer' });

const visible = defineModel<boolean>({ required: true });

const ctx = useFlowDesigner();

const REVOKE_RULES: { value: RevokeRule; label: string; hint: string }[] = [
  {
    value: 'none',
    label: '不允许撤回',
    hint: '单子提交后发起人不能收回，只能等审批人处理或退回。',
  },
  {
    value: 'before_approve',
    label: '仅未有人处理时可撤回',
    hint: '还没有任何审批人做过处理时可撤回，撤回不影响任何人的已办记录。',
  },
  {
    value: 'any',
    label: '审批中均可撤回',
    hint: '流程未结束就都能撤回，已产生的审批记录保留，在办的待办会被作废。',
  },
];

const currentHint = (): string =>
  REVOKE_RULES.find((r) => r.value === ctx.flow.settings.revokeRule)?.hint ?? '';
</script>

<template>
  <ElDrawer v-model="visible" title="流程设置" size="420px" :append-to-body="true">
    <div class="flow-settings">
      <div class="flow-settings__group">
        <div class="flow-settings__group-title">发起人操作</div>

        <div class="form-item">
          <label>撤回规则</label>
          <ElSelect
            v-model="ctx.flow.settings.revokeRule"
            class="w-full"
            :disabled="ctx.readonly.value"
          >
            <ElOption
              v-for="rule in REVOKE_RULES"
              :key="rule.value"
              :label="rule.label"
              :value="rule.value"
            />
          </ElSelect>
          <p class="form-hint">{{ currentHint() }}</p>
          <p class="form-hint">
            撤回由发起人在「我发起的」里操作，撤回后单子作废，改完重新提交会另起一条审批。
          </p>
        </div>
      </div>
    </div>
  </ElDrawer>
</template>

<style scoped lang="scss">
.flow-settings {
  display: flex;
  flex-direction: column;
  gap: 24px;
}

.flow-settings__group-title {
  margin-bottom: 12px;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.form-item {
  display: flex;
  flex-direction: column;
  gap: 8px;

  label {
    font-size: 13px;
    color: var(--el-text-color-regular);
  }
}

.form-hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}
</style>
