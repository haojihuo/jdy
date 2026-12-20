<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useFlowDesigner } from '../use-flow-designer';
import type { ApprovalNode, ConditionBranch } from '../types';
import EditableText from './editable-text.vue';
import SourceConfig from './source-config.vue';
import MemberSelect from './member-select.vue';
import FieldSettings from './field-settings.vue';
import ConditionSettings from './condition-settings.vue';
import Jdy2KindSettings from './jdy2-kind-settings.vue'; // jdy2-r4: panel import
import {
  kindOf as jdy2KindOf,
  kindText as jdy2KindText,
  visibleButtons as jdy2VisibleButtons,
} from '../utils/node-kind';

const emit = defineEmits<{ (e: 'openFlowSettings'): void }>();

const ctx = useFlowDesigner();

const activeTab = ref('approver');

const target = computed(() => ctx.selected.value);
const isApproval = computed(
  () => target.value?.kind === 'node' && target.value.data.type === 'approval',
);
const isBranch = computed(() => target.value?.kind === 'branch');

const approvalNode = computed(() =>
  isApproval.value ? (target.value!.data as ApprovalNode) : null,
);
const branch = computed(() => (isBranch.value ? (target.value!.data as ConditionBranch) : null));

/** 审批人确定只有一人时（指定单人 / 成员单选字段 / 发起人本人）隐藏多人审批策略 */
const showStrategy = computed(() => {
  const a = approvalNode.value?.approver;
  if (!a) return false;
  if (a.mode === 'initiator') return false;
  if (a.mode === 'member') return a.members.length >= 2;
  if (a.mode === 'memberField') return a.memberFieldMulti;
  return true; // 部门负责人 / 其它：可能多人，显示
});

/**
 * 加签方式不单独配，由本节点的多人审批策略决定。
 *
 * 或签下加个平级审批人没有意义（谁批都能过），所以要给方向；
 * 会签下所有人本来就都要批，方向反而没有意义，只能新增负责人。
 */
const addSignModeTip = computed(() => {
  const a = approvalNode.value?.approver;
  // 只有一个审批人时三种策略跑起来一样，此时按更有用的方向语义走
  if (showStrategy.value && a?.strategy === 'all') {
    return '会签节点为「新增负责人」，加签人和原审批人一样都要通过，没有先后之分。';
  }
  if (showStrategy.value && a?.strategy === 'order') {
    return '依次审批下可选前加签或后加签，加签处理完才轮到队列里的下一位。';
  }
  return '审批人加签时可选前加签（加签人先审，再回到自己）或后加签（自己审完再交给加签人）。';
});

/** 依次审批的排队顺序由审批人来源决定，各来源的说法不一样 */
const orderTip = computed(() => {
  switch (approvalNode.value?.approver?.mode) {
    case 'memberField':
      return '按成员字段里选人的先后顺序逐个审批。';
    case 'deptLeader':
      return '一个部门有多个负责人时，按组织里的成员顺序逐个审批。';
    default:
      return '按上面审批人的排列顺序逐个审批。';
  }
});

// 选中节点时，重置到首个页签
watch(target, (t) => {
  if (!t || t.kind === 'branch') return;
  activeTab.value = 'approver';
});
</script>

<template>
  <div class="settings-panel">
    <!-- 空态 -->
    <div v-if="!target" class="settings-panel__empty">
      <p>请选择画布中的节点或条件分支进行配置</p>
      <ElLink type="primary" :underline="false" @click="emit('openFlowSettings')">
        或配置流程设置
      </ElLink>
    </div>

    <!-- 条件分支设置 -->
    <template v-else-if="isBranch && branch">
      <div class="settings-panel__title" data-ai="approval.panel-title">
        <EditableText
          :model-value="branch.name"
          @update:model-value="(v) => branch && (branch.name = v)"
        />
      </div>
      <div class="settings-panel__body settings-panel__body--scroll">
        <ElAlert
          v-if="branch.isDefault"
          type="info"
          :closable="false"
          title="上面的条件都不符合时，单据走这里。不用设条件，往下加审批节点就能决定交给谁审；不加就直接往下走。"
        />
        <ConditionSettings v-else :branch="branch" />
      </div>
    </template>

    <!-- 节点设置 -->
    <template v-else>
      <div class="settings-panel__title" data-ai="approval.panel-title">
        <EditableText
          v-if="approvalNode"
          :model-value="approvalNode.name"
          placeholder="审核节点"
          @update:model-value="(v) => approvalNode && (approvalNode.name = v)"
        />
      </div>
      <ElTabs v-model="activeTab" class="settings-panel__tabs">
        <!-- 审批人 -->
        <ElTabPane v-if="isApproval && approvalNode" :label="jdy2KindText(approvalNode).people" name="approver" data-jdy2="jdy2-r4: people label">
          <div class="settings-panel__body">
            <SourceConfig :config="approvalNode.approver" :target-label="jdy2KindText(approvalNode).people" />
            <div v-if="showStrategy" class="form-item" data-ai="approval.strategy">
              <label>{{ jdy2KindText(approvalNode).strategyLabel }}<!-- jdy2-r4: strategy label --></label>
              <ElSelect v-model="approvalNode.approver.strategy" class="w-full">
                <!-- jdy2-r4: strategy options -->
                <ElOption :label="jdy2KindText(approvalNode).all" value="all" />
                <ElOption :label="jdy2KindText(approvalNode).any" value="any" />
                <ElOption :label="jdy2KindText(approvalNode).order" value="order" />
              </ElSelect>
              <p v-if="approvalNode.approver.strategy === 'order'" class="form-tip">
                {{ orderTip }}待办只发给当前这一位，前一位同意后才轮到下一位。
              </p>
            </div>
          </div>
        </ElTabPane>

        <!-- jdy2-r4: kind tab —— 告知确认 / 下发办理的设置 -->
        <ElTabPane
          v-if="isApproval && approvalNode && jdy2KindOf(approvalNode) !== 'approve'"
          :label="jdy2KindOf(approvalNode) === 'notify' ? '确认设置' : '办理设置'"
          name="jdy2kind"
        >
          <Jdy2KindSettings :node="approvalNode" />
        </ElTabPane>

        <!-- 抄送人（来源选项与审批人一致，无多人策略） -->
        <ElTabPane v-if="isApproval && approvalNode" label="抄送人" name="cc">
          <div class="settings-panel__body">
            <SourceConfig :config="approvalNode.cc" target-label="抄送人" />
          </div>
        </ElTabPane>

        <!-- 字段属性 -->
        <ElTabPane v-if="isApproval && approvalNode" label="字段属性" name="field">
          <div class="settings-panel__body">
            <FieldSettings :node="approvalNode" />
          </div>
        </ElTabPane>

        <!-- 按钮属性（仅审批节点） -->
        <ElTabPane v-if="isApproval && approvalNode" label="按钮属性" name="button">
          <div class="settings-panel__body">
            <div class="btn-matrix">
              <div class="btn-matrix__head">
                <span class="btn-matrix__col btn-matrix__col--name">操作按钮</span>
                <span class="btn-matrix__col">显示名称</span>
                <span class="btn-matrix__col btn-matrix__col--enable">启用</span>
              </div>
              <template v-for="btn in jdy2VisibleButtons(approvalNode)" :key="btn.key"><!-- jdy2-r4: visible buttons -->
                <div class="btn-matrix__row">
                  <span class="btn-matrix__name">{{ btn.name }}</span>
                  <ElInput
                    v-model="btn.label"
                    class="btn-matrix__input"
                    :placeholder="btn.name"
                    :disabled="ctx.readonly.value || !btn.enabled"
                  />
                  <div class="btn-matrix__enable">
                    <ElSwitch v-model="btn.enabled" :disabled="ctx.readonly.value" />
                  </div>
                </div>

                <div v-if="btn.key === 'transfer' && btn.enabled" class="rollback-cfg">
                  <div class="form-item">
                    <label>转交候选人</label>
                    <MemberSelect
                      :model-value="btn.candidates || []"
                      placeholder="未选择候选人"
                      @update:model-value="(v) => (btn.candidates = v)"
                    />
                    <p class="form-tip">
                      审批人只能转交给这里列出的人。受让人会完整继承本节点的字段权限，
                      所以范围要按「这些人可以看到本节点的数据」来圈。
                    </p>
                    <p class="form-tip">不选人时该节点的转交按钮不会出现。</p>
                  </div>
                </div>

                <div v-if="btn.key === 'addSign' && btn.enabled" class="rollback-cfg">
                  <div class="form-item">
                    <label>加签候选人</label>
                    <MemberSelect
                      :model-value="btn.candidates || []"
                      placeholder="未选择候选人"
                      @update:model-value="(v) => (btn.candidates = v)"
                    />
                    <p class="form-tip">
                      审批人只能把这里列出的人加进来。加签人会完整继承本节点的字段权限，
                      所以范围要按「这些人可以看到本节点的数据」来圈。
                    </p>
                    <p class="form-tip">不选人时该节点的加签按钮不会出现。</p>
                  </div>

                  <div class="form-item">
                    <label>加签方式</label>
                    <p class="form-tip">{{ addSignModeTip }}</p>
                    <p class="form-tip">
                      加签期间本节点不会推进，加签人处理完才继续。加签人不能再次加签。
                    </p>
                  </div>
                </div>

                <div v-if="btn.key === 'rollback' && btn.enabled" class="rollback-cfg">
                  <div class="form-item">
                    <label>退回意见</label>
                    <ElCheckbox v-model="btn.commentRequired" :disabled="ctx.readonly.value">
                      必填
                    </ElCheckbox>
                  </div>

                  <div class="form-item">
                    <label>退回范围配置</label>
                    <ElSelect v-model="btn.scope" :disabled="ctx.readonly.value" class="w-full">
                      <ElOption label="之前所有节点" value="all_before" />
                      <ElOption label="仅上一节点" value="prev" />
                    </ElSelect>
                    <p class="form-tip">可选目标只包含这张单子实际跑过并已通过的节点。</p>
                  </div>

                  <div class="form-item">
                    <label>退回节点=发起时，发起人重新提交后的审批逻辑</label>
                    <ElRadioGroup
                      v-model="btn.resumeMode"
                      class="col-radio"
                      :disabled="ctx.readonly.value"
                    >
                      <ElRadio value="restart">重新依次审批</ElRadio>
                      <ElRadio value="current">从当前节点审批</ElRadio>
                      <ElRadio value="actor">由退回操作人选择</ElRadio>
                    </ElRadioGroup>
                  </div>
                </div>
              </template>
            </div>

            <div class="form-item signature-cfg">
              <label>手写签名</label>
              <ElSwitch v-model="approvalNode.signature.enabled" :disabled="ctx.readonly.value" />
              <div v-if="approvalNode.signature.enabled">
                <ElCheckbox
                  v-model="approvalNode.signature.required"
                  :disabled="ctx.readonly.value"
                >
                  必填
                </ElCheckbox>
              </div>
              <p class="form-tip">
                开启后，审批人在本节点做任何操作（同意、拒绝、退回、转交、加签）时都能手写签名，签名会显示在流程动态里。
              </p>
            </div>
          </div>
        </ElTabPane>

        <!-- 高级设置（仅审批节点） -->
        <ElTabPane v-if="isApproval && approvalNode" label="高级设置" name="advanced">
          <div class="settings-panel__body">
            <div class="form-item">
              <label>自动审批</label>
              <ElCheckboxGroup v-model="approvalNode.advanced.autoApprove" class="col-radio">
                <ElCheckbox value="initiator">发起人自动审批（当前节点人员为发起人时）</ElCheckbox>
                <ElCheckbox value="adjacent">相邻节点自动审批（与上一节点人员相同时）</ElCheckbox>
              </ElCheckboxGroup>
              <p class="form-tip">
                按人生效：命中的人自动记同意，同节点其他人照常审批。相邻节点比的是上一节点的实际处理人（转交后算受让人）。
              </p>
              <p class="form-tip">流程被退回后重新进入本节点时不自动通过，退回就是要人再看一遍。</p>
            </div>
            <div class="form-item">
              <label>审批人为空时</label>
              <ElRadioGroup v-model="approvalNode.advanced.emptyPolicy" class="empty-policy">
                <div class="empty-policy__item">
                  <ElRadio value="skip">自动跳过该节点</ElRadio>
                </div>
                <div class="empty-policy__item">
                  <ElRadio value="toMember">转交给指定成员</ElRadio>
                  <div
                    v-if="approvalNode.advanced.emptyPolicy === 'toMember'"
                    class="empty-policy__sub"
                  >
                    <MemberSelect
                      v-model="approvalNode.advanced.emptyPolicyMembers"
                      placeholder="请指定审批人为空时自动转交的成员"
                    />
                    <p class="form-hint">
                      这些人也解析不出来时（如已离职）流程暂停，不会静默跳过。
                    </p>
                  </div>
                </div>
                <div class="empty-policy__item">
                  <ElRadio value="pause" data-ai="approval.empty.pause">流程暂停（即不允许为空）</ElRadio>
                </div>
              </ElRadioGroup>
              <p class="form-tip">
                部门负责人那一级没设人、成员字段没填、指定的人已离职，都会走到这里。
              </p>
              <p class="form-tip">
                暂停后单子停在本节点、无人可处理，发起人可在「我发起的」里撤回，改完重新提交。
              </p>
            </div>
          </div>
        </ElTabPane>
      </ElTabs>
    </template>

    <div v-if="target" class="settings-panel__footer">
      <span class="settings-panel__footer-tip">配置即时生效，点右上角「保存」写入流程</span>
    </div>
  </div>
</template>

<style scoped lang="scss">
.settings-panel {
  display: flex;
  flex-direction: column;
  height: 100%;
  background: #fff;
}

.settings-panel__empty {
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 8px;
  align-items: center;
  justify-content: center;
  color: var(--el-text-color-secondary);
  font-size: 14px;

  p {
    margin: 0;
  }
}

.settings-panel__title {
  padding: 16px 20px;
  font-size: 16px;
  font-weight: 600;
  border-bottom: 1px solid var(--el-border-color-lighter);
}

.settings-panel__tabs {
  flex: 1;
  min-height: 0;
  display: flex;
  flex-direction: column;
  padding: 0 20px;

  // tab 头固定，内容区独立滚动（覆盖 el-tabs__content 默认 overflow:hidden）
  :deep(.el-tabs__content) {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
  }

  :deep(.el-tab-pane) {
    height: 100%;
  }
}

.settings-panel__body {
  display: flex;
  flex-direction: column;
  gap: 18px;
  padding: 12px 0 20px;
}

// 条件分支（无 tabs）内容区滚动，需补左右内边距（节点侧由 tabs 提供）
.settings-panel__body--scroll {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
  padding: 12px 20px 20px;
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
}

// 退回的展开配置：跟在退回那一行下面，缩进以示从属
.rollback-cfg {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 16px 12px;
  margin: 0 0 4px 12px;
  border-left: 2px solid var(--el-border-color);
  background: var(--el-fill-color-lighter);
}

.signature-cfg {
  margin-top: 8px;
  padding-top: 16px;
  border-top: 1px solid var(--el-border-color-lighter);

  > .el-switch {
    align-self: flex-start;
  }
}

.form-tip {
  margin: 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.col-radio {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 8px;
}

.empty-policy {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 12px;
  width: 100%;

  &__item {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 10px;
    width: 100%;

    :deep(.el-radio) {
      height: auto;
      margin-right: 0;
    }
  }

  &__sub {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding-left: 24px;
  }
}

.member-tags {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
}

.member-empty {
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.form-hint {
  margin: 0;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
}

.btn-matrix {
  display: flex;
  flex-direction: column;

  &__head {
    display: flex;
    align-items: center;
    padding-bottom: 10px;
  }

  &__col {
    flex: 1;
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-secondary);

    &--name {
      width: 96px;
      flex: 0 0 96px;
    }

    &--enable {
      width: 64px;
      flex: 0 0 64px;
      text-align: center;
    }
  }

  &__row {
    display: flex;
    align-items: center;
    padding: 14px 0;
    border-top: 1px solid var(--el-border-color-lighter);
  }

  &__name {
    width: 96px;
    flex: 0 0 96px;
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__input {
    flex: 1;
    min-width: 0;
    margin-right: 12px;
  }

  &__enable {
    width: 64px;
    flex: 0 0 64px;
    display: flex;
    justify-content: center;
  }
}

.w-full {
  width: 100%;
}

.settings-panel__footer {
  padding: 12px 20px;
  border-top: 1px solid var(--el-border-color-lighter);
  text-align: right;
}

.settings-panel__footer-tip {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
