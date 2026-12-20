<script setup lang="ts">
import { computed } from 'vue';
import { ElEmpty, ElTag } from 'element-plus';
import type { AiField } from '@/service/api/ai-generator';
import type {
  ApprovalNode,
  ConditionBranch,
  ConditionNode,
  SelectedTarget,
  SourceConfig,
} from '@/views/basic-settings/approval-flow-designer/types';
import {
  CONDITION_OP_LABEL,
  formatConditionExpect,
} from '@/views/basic-settings/approval-flow-designer/utils/condition-ops';

defineOptions({ name: 'AiStudioFlowInspector' });

const props = defineProps<{
  target: SelectedTarget | null;
  /** 这张表单的字段，用来把字段权限、条件里的 fieldId 说成字段名 */
  fields: AiField[];
  revokeRule: string;
}>();

interface Row {
  label: string;
  value: string;
}

const STRATEGY_LABELS: Record<string, string> = {
  all: '会签（需全部同意）',
  any: '或签（任意一人同意）',
  order: '依次审批',
};

const VISIBILITY_LABELS: Record<string, string> = {
  editable: '能填',
  readonly: '只能看',
  hidden: '看不到',
};

const AUTO_APPROVE_LABELS: Record<string, string> = {
  initiator: '发起人自动审批',
  adjacent: '相邻节点相同人自动审批',
};

const EMPTY_POLICY_LABELS: Record<string, string> = {
  skip: '自动跳过该节点',
  toMember: '转交给指定成员',
  pause: '流程暂停',
};

const ROLLBACK_SCOPE_LABELS: Record<string, string> = {
  all_before: '可退回前面任意一步',
  prev: '退回上一步',
};

const RESUME_MODE_LABELS: Record<string, string> = {
  restart: '重新依次审批',
  current: '从当前节点审批',
  actor: '由退回操作人选择',
};

const REVOKE_LABELS: Record<string, string> = {
  any: '随时可撤回',
  none: '不可撤回',
  before_approve: '首个节点审批前可撤回',
};

const fieldLabelById = computed(() => new Map(props.fields.map((f) => [f.id, f.label])));

function fieldLabel(id: string, fallback = ''): string {
  return fieldLabelById.value.get(id) ?? fallback ?? id;
}

const node = computed<ApprovalNode | null>(() =>
  props.target?.kind === 'node' && props.target.data.type === 'approval' ? props.target.data : null,
);

const condition = computed<ConditionNode | null>(() =>
  props.target?.kind === 'node' && props.target.data.type === 'condition'
    ? props.target.data
    : null,
);

const branch = computed<ConditionBranch | null>(() =>
  props.target?.kind === 'branch' ? props.target.data : null,
);

/** 审批人 / 抄送人是谁，说成一句人话 */
function describeSource(cfg: SourceConfig | undefined): string {
  if (!cfg) return '未设置';
  switch (cfg.mode) {
    case 'initiator':
      return '发起人本人';
    case 'deptLeader':
      return cfg.deptLeaderLevel > 1
        ? `发起人向上第 ${cfg.deptLeaderLevel} 级部门负责人`
        : '发起人所在部门负责人';
    case 'memberField':
      return cfg.memberFieldLabel
        ? `表单里的「${cfg.memberFieldLabel}」${cfg.memberFieldMulti ? '（可多人）' : ''}`
        : '表单成员字段（未指定）';
    case 'role':
      return cfg.roles.length
        ? `角色：${cfg.roles.map((r) => r.name).join('、')}`
        : '角色（未选择）';
    case 'member':
    default:
      return cfg.members.length
        ? `指定成员：${cfg.members.map((m) => m.name).join('、')}`
        : '指定成员（发布后再选人）';
  }
}

const approverRows = computed<Row[]>(() => {
  const n = node.value;
  if (!n) return [];

  const rows: Row[] = [{ label: '审批人', value: describeSource(n.approver) }];

  // 没有策略是因为这一节点只会算出一个人。说明白比留空好 —— 留空时用户会以为
  // 是漏配了会签还是或签
  rows.push({
    label: '多人策略',
    value: STRATEGY_LABELS[n.approver?.strategy ?? ''] ?? '单人审批，无需策略',
  });

  rows.push({
    label: '抄送人',
    value: n.cc && (n.cc.mode !== 'member' || n.cc.members.length) ? describeSource(n.cc) : '无',
  });

  return rows;
});

/** 只列非默认的字段权限；没配的字段默认只读，全列出来会淹掉真正改过的 */
const fieldPerms = computed(() =>
  (node.value?.fields ?? [])
    .filter((perm) => perm.visibility !== 'readonly')
    .map((perm) => ({
      id: perm.fieldId,
      label: fieldLabel(perm.fieldId, perm.label),
      visibility: VISIBILITY_LABELS[perm.visibility] ?? perm.visibility,
      type: perm.visibility === 'hidden' ? 'info' : 'success',
    })),
);

const buttons = computed(() =>
  (node.value?.buttons ?? []).map((btn) => {
    const extra: string[] = [];
    if (btn.enabled && btn.key === 'rollback') {
      extra.push(ROLLBACK_SCOPE_LABELS[btn.scope ?? ''] ?? '');
      extra.push(RESUME_MODE_LABELS[btn.resumeMode ?? ''] ?? '');
      if (btn.commentRequired) extra.push('意见必填');
    }
    if (btn.enabled && (btn.key === 'transfer' || btn.key === 'addSign')) {
      extra.push(
        btn.candidates?.length
          ? `候选人：${btn.candidates.map((m) => m.name).join('、')}`
          : '候选人发布后再选',
      );
    }
    return {
      key: btn.key,
      name: btn.name,
      label: btn.label && btn.label !== btn.name ? btn.label : '',
      enabled: btn.enabled,
      extra: extra.filter(Boolean).join(' · '),
    };
  }),
);

const advancedRows = computed<Row[]>(() => {
  const n = node.value;
  if (!n) return [];
  const rows: Row[] = [];
  const auto = (n.advanced?.autoApprove ?? []).map((k) => AUTO_APPROVE_LABELS[k] ?? k);
  rows.push({ label: '自动审批', value: auto.length ? auto.join('；') : '不自动通过' });
  const policy = n.advanced?.emptyPolicy ?? 'skip';
  let policyText = EMPTY_POLICY_LABELS[policy] ?? policy;
  if (policy === 'toMember' && n.advanced?.emptyPolicyMembers?.length) {
    policyText += `：${n.advanced.emptyPolicyMembers.map((m) => m.name).join('、')}`;
  }
  rows.push({ label: '审批人为空', value: policyText });
  let signature = '关闭';
  if (n.signature?.enabled) signature = n.signature.required ? '开启，必填' : '开启，可选';
  rows.push({ label: '手写签名', value: signature });
  return rows;
});

const branchRules = computed(() => {
  const b = branch.value;
  if (!b || b.isDefault) return [];
  return (b.condition?.rules ?? [])
    .filter((rule) => rule.fieldId)
    .map((rule) => {
      const op = CONDITION_OP_LABEL[rule.operator] ?? rule.operator;
      const expect = formatConditionExpect(rule);
      return `${fieldLabel(rule.fieldId, rule.fieldLabel)} ${op}${expect ? ` ${expect}` : ''}`;
    });
});

const branchLogic = computed(() =>
  branch.value?.condition?.logic === 'any' ? '满足任一条件' : '满足全部条件',
);
</script>

<template>
  <div class="ai-inspector h-full flex flex-col overflow-hidden">
    <div class="ai-inspector__head shrink-0 px-3 py-2.5 text-13px font-600">节点配置</div>

    <div class="min-h-0 flex-1 overflow-y-auto p-3 text-13px">
      <template v-if="!target">
        <ElEmpty :image-size="60" description="点击画布上的节点或分支查看配置" />
        <dl class="ai-inspector__list m-0">
          <dt>撤回规则</dt>
          <dd>{{ REVOKE_LABELS[revokeRule] ?? '首个节点审批前可撤回' }}</dd>
        </dl>
      </template>

      <!-- 审批节点 -->
      <template v-else-if="node">
        <div class="ai-inspector__title mb-3">
          <span class="truncate text-14px font-600">{{ node.name || '审核节点' }}</span>
          <ElTag size="small" effect="plain" round>审批节点</ElTag>
        </div>

        <div class="ai-inspector__section is-first">谁来审</div>
        <dl class="ai-inspector__list m-0">
          <template v-for="row in approverRows" :key="row.label">
            <dt>{{ row.label }}</dt>
            <dd>{{ row.value }}</dd>
          </template>
        </dl>

        <div class="ai-inspector__section">这一步能填 / 能看哪些</div>
        <p v-if="!fieldPerms.length" class="m-0 text-[var(--el-text-color-secondary)]">
          所有项都只能看（默认）
        </p>
        <div v-else class="flex flex-col gap-1">
          <div
            v-for="perm in fieldPerms"
            :key="perm.id"
            class="flex items-center gap-2 rd-4px bg-[var(--el-fill-color-light)] px-2 py-1"
          >
            <span class="min-w-0 flex-1 truncate">{{ perm.label }}</span>
            <ElTag size="small" effect="plain" :type="perm.type === 'info' ? 'info' : 'success'">
              {{ perm.visibility }}
            </ElTag>
          </div>
          <p class="m-0 mt-1 text-12px text-[var(--el-text-color-secondary)]">
            没列出的项，这一步只能看
          </p>
        </div>

        <div class="ai-inspector__section">操作按钮</div>
        <div class="flex flex-col gap-1">
          <div
            v-for="btn in buttons"
            :key="btn.key"
            class="rd-4px px-2 py-1"
            :class="btn.enabled ? 'bg-[var(--el-fill-color-light)]' : 'ai-inspector__muted'"
          >
            <div class="flex items-center gap-2">
              <span class="min-w-0 flex-1 truncate">
                {{ btn.name }}
                <span v-if="btn.label" class="text-[var(--el-text-color-secondary)]">
                  （显示为「{{ btn.label }}」）
                </span>
              </span>
              <ElTag size="small" effect="plain" :type="btn.enabled ? 'success' : 'info'">
                {{ btn.enabled ? '启用' : '关闭' }}
              </ElTag>
            </div>
            <div v-if="btn.extra" class="mt-0.5 text-12px text-[var(--el-text-color-secondary)]">
              {{ btn.extra }}
            </div>
          </div>
        </div>

        <div class="ai-inspector__section">高级设置</div>
        <dl class="ai-inspector__list m-0">
          <template v-for="row in advancedRows" :key="row.label">
            <dt>{{ row.label }}</dt>
            <dd>{{ row.value }}</dd>
          </template>
        </dl>
      </template>

      <!-- 条件节点本体：只是个容器，配置都在分支上 -->
      <template v-else-if="condition">
        <div class="mb-3 text-14px font-600">{{ condition.name || '条件分支' }}</div>
        <p class="m-0 text-[var(--el-text-color-regular)] leading-relaxed">
          共 {{ condition.branches.length }} 条分支，按优先级从左到右匹配，先满足哪条走哪条。
          点分支头可以看每条的条件。
        </p>
      </template>

      <!-- 分支 -->
      <template v-else-if="branch">
        <div class="mb-1 flex items-center gap-2">
          <span class="text-14px font-600">{{ branch.name }}</span>
          <ElTag size="small" effect="plain" :type="branch.isDefault ? 'info' : 'warning'">
            {{ branch.isDefault ? '兜底' : `优先级 ${branch.priority}` }}
          </ElTag>
        </div>

        <p v-if="branch.isDefault" class="m-0 mt-2 text-[var(--el-text-color-regular)]">
          以上分支都不满足时走这一条，不需要配置条件。
        </p>

        <template v-else>
          <div class="ai-inspector__section">进入条件（{{ branchLogic }}）</div>
          <p v-if="!branchRules.length" class="m-0 text-[var(--el-text-color-secondary)]">
            还没有条件，发布后需要补上，否则这条分支永远不会被走到
          </p>
          <ul v-else class="m-0 flex flex-col gap-1 pl-0">
            <li
              v-for="(rule, index) in branchRules"
              :key="index"
              class="rd-4px bg-[var(--el-fill-color-light)] px-2 py-1"
            >
              {{ rule }}
            </li>
          </ul>
        </template>

        <div class="ai-inspector__section">分支内节点</div>
        <p class="m-0 text-[var(--el-text-color-regular)]">
          {{ branch.children.length ? `${branch.children.length} 个节点` : '直接汇合，无审批' }}
        </p>
      </template>

      <p
        v-if="target"
        class="ai-inspector__foot mb-0 mt-4 rd-6px px-2 py-1.5 text-12px leading-relaxed"
      >
        这里只能看。要换审批人、加节点或改分支条件，直接在左侧对话里说，AI 会替你改。
      </p>
    </div>
  </div>
</template>

<style scoped lang="scss">
.ai-inspector {
  background: var(--el-bg-color);
}

.ai-inspector__head {
  border-bottom: 1px solid var(--ai-line);
  background: var(--el-bg-color);
}

.ai-inspector__title {
  display: flex;
  min-width: 0;
  align-items: center;
  gap: 6px;
}

.ai-inspector__list {
  display: grid;
  grid-template-columns: 68px minmax(0, 1fr);
  gap: 7px 10px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    margin: 0;
    min-width: 0;
    overflow-wrap: anywhere;
    color: var(--el-text-color-primary);
  }
}

/* 和字段检视保持同一套层级：小标题带一道竖线 */
.ai-inspector__section {
  position: relative;
  margin: 16px 0 8px;
  padding-left: 8px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  &::before {
    position: absolute;
    top: 3px;
    bottom: 3px;
    left: 0;
    width: 2px;
    border-radius: 1px;
    background: var(--el-color-primary);
    content: '';
  }

  &.is-first {
    margin-top: 0;
  }
}

.ai-inspector__muted {
  color: var(--el-text-color-placeholder);
}

.ai-inspector__foot {
  background: var(--el-fill-color-lighter);
  color: var(--el-text-color-secondary);
}
</style>
