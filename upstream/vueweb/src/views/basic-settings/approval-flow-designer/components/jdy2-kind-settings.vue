<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（需求 4 流转设置）：告知确认 / 下发办理节点的「确认设置 / 办理设置」页签。
 * 意见必填、限时、超时怎么办。签字在「按钮属性」里的手写签名，和审批节点同一处。
 */
import { computed, watch } from 'vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { ApprovalNode } from '../types';
import { ensureKindDefaults, kindOf, kindText } from '../utils/node-kind';
import MemberSelect from './member-select.vue';

const props = defineProps<{ node: ApprovalNode }>();
const ctx = useFlowDesigner();

const nodeRef = computed(() => props.node);
watch(nodeRef, (n) => ensureKindDefaults(n), { immediate: true });
const cfg = computed(() => nodeRef.value.notify!);
const text = computed(() => kindText(props.node));
const isNotify = computed(() => kindOf(props.node) === 'notify');
const limited = computed({
  get: () => cfg.value.deadlineHours > 0,
  set: (on: boolean) => {
    cfg.value.deadlineHours = on ? cfg.value.deadlineHours || 24 : 0;
  },
});
</script>

<template>
  <div class="kind-settings">
    <div class="form-item">
      <label>{{ isNotify ? '确认时' : '提交时' }}</label>
      <ElCheckbox v-model="cfg.commentRequired" :disabled="ctx.readonly.value">
        {{ isNotify ? '必须填一句意见（如「已阅，周五前整改」）' : '必须填写办理情况' }}
      </ElCheckbox>
      <p class="form-tip">
        需要签字时，在「按钮属性」里打开手写签名。
        {{ isNotify ? '确认人只能确认收到，不能驳回；' : '办理人可以退回给发起人，默认不能拒绝；' }}谁在什么时候{{ isNotify ? '确认' : '办完' }}、写了什么都会留在流转记录里。
      </p>
    </div>

    <div class="form-item">
      <label>限时</label>
      <ElSwitch v-model="limited" :disabled="ctx.readonly.value" />
      <div v-if="limited" class="kind-settings__row">
        <ElInputNumber
          v-model="cfg.deadlineHours"
          :min="1"
          :max="8760"
          :precision="0"
          :step="1"
          :disabled="ctx.readonly.value"
          controls-position="right"
        />
        <span>小时内{{ isNotify ? '确认' : '办完' }}</span>
      </div>
    </div>

    <div v-if="limited" class="form-item">
      <label>超时还没{{ isNotify ? '确认' : '办完' }}</label>
      <ElRadioGroup v-model="cfg.onTimeout" class="col-radio" :disabled="ctx.readonly.value">
        <ElRadio value="remind">提醒他们（待办里标「已催办」）</ElRadio>
        <ElRadio value="autoPass">自动{{ isNotify ? '确认' : '通过' }}，流转继续</ElRadio>
        <ElRadio value="escalate">升级给指定的人处理</ElRadio>
      </ElRadioGroup>
      <div v-if="cfg.onTimeout === 'escalate'" class="kind-settings__sub">
        <MemberSelect v-model="cfg.escalateMembers" placeholder="选择升级给谁" />
        <p class="form-tip">没{{ isNotify ? '确认' : '办完' }}的{{ text.people }}的待办会转给这些人，只升级一次。</p>
      </div>
      <p class="form-tip">
        按节点开始的时间算，每 5 分钟检查一次。发起人也可以在「我发起的」里随时点「提醒未处理的人」。
      </p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.kind-settings {
  display: flex;
  flex-direction: column;
  gap: 18px;
  padding: 12px 0 20px;
}

.form-item {
  display: flex;
  flex-direction: column;
  gap: 8px;

  > label {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  > .el-switch {
    align-self: flex-start;
  }
}

.kind-settings__row {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}

.kind-settings__sub {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-left: 24px;
}

.col-radio {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
}

.form-tip {
  margin: 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}
</style>
