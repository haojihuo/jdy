/**
 * 分文件补丁 · 需求 4 流转设置：告知确认 / 下发办理节点 + 向下发起（product/47，交接单 studio-handoff/R4-流转设置.md）。
 * 幂等；排在 99y、99z-zz 之后，锚点取干净上游原文或 99y 插入的那一行。
 *
 *   newcube/backend
 *     bootstrap/providers.php                          +1 行：Jdy2FlowRemindServiceProvider（提醒入口）
 *   newcube/services/workflow-service
 *     bootstrap/providers.php                          +1 行：Jdy2FlowKindsServiceProvider
 *     ApproverResolver.php                             不认识的来源交给 DownwardApprovers（发起人的下属 / 指定部门的人）
 *     ApprovalFlowService.php                          启用检查认两种新来源；告知确认节点的配置检查
 *     Runtime/ApprovalRuntimeService.php               trait FlowKindRuntime；处理动作前按节点类型校验
 *     Runtime/ApprovalRuntimeEngine.php                trait FlowKindEngine（限时、提醒）
 *   vueweb/src（见函数后半段）
 */
export default function r4Flow({ newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }) {
  const swap = (file, marker, search, replacement) =>
    patchReplaceAll({ file, marker, search, replacement, expect: 1 });

  if (newcube) {
    patch({
      file: path.join(newcube, 'backend/bootstrap/providers.php'),
      marker: 'Jdy2FlowRemindServiceProvider::class',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2FlowRemindServiceProvider::class, // jdy2-r4: flow remind',
    });

    const wfRoot = path.join(newcube, 'services/workflow-service');
    patch({
      file: path.join(wfRoot, 'bootstrap/providers.php'),
      marker: 'Jdy2FlowKindsServiceProvider::class',
      anchor: 'App\\Providers\\Jdy2WorkflowGuardServiceProvider::class, // jdy2-audit: C workflow guard',
      insert: '\n    App\\Providers\\Jdy2FlowKindsServiceProvider::class, // jdy2-r4: flow kinds',
    });

    const wf = (p) => path.join(wfRoot, 'app/Domain/Workflow', p);
    swap(
      wf('Runtime/ApproverResolver.php'),
      'jdy2-r4: downward',
      `            // 未实现：role → 空，交给 emptyPolicy
            default => [],`,
      `            // 发起人的下属 / 指定部门的人；其余（含 role）照旧为空，交给 emptyPolicy
            default => \\App\\Jdy2\\DownwardApprovers::resolveMode($mode, $sourceConfig, $initiatorId, $conn), // jdy2-r4: downward`,
    );

    patch({
      file: wf('ApprovalFlowService.php'),
      marker: 'jdy2-r4: downward check',
      anchor: "            'role' => '所选的审批人来源暂不支持",
      before: true,
      insert:
        "            'subordinates', 'deptMembers' => \\App\\Jdy2\\DownwardApprovers::configError($approver), // jdy2-r4: downward check\n",
    });
    patch({
      file: wf('ApprovalFlowService.php'),
      marker: 'jdy2-r4: node kinds check',
      anchor: `            if ($type === 'approval') {
                $reason = $this->approverConfigError($node['approver'] ?? null);
`,
      before: true,
      insert: `            if ($type === 'approval') { // jdy2-r4: node kinds check
                array_push($errors, ...\\App\\Jdy2\\FlowNodeKinds::enableErrors($node));
            }
`,
    });

    const runtime = wf('Runtime/ApprovalRuntimeService.php');
    patch({
      file: runtime,
      marker: 'use \\App\\Jdy2\\FlowKindRuntime;',
      anchor: '    private const LIST_LIMIT = 200;\n',
      insert: '\n    use \\App\\Jdy2\\FlowKindRuntime; // jdy2-r4: flow kinds\n',
    });
    patch({
      file: runtime,
      marker: 'jdy2-r4: node kind action',
      anchor: '                $signature = $this->signaturePolicy->resolve($node, $signatureFileId);\n',
      insert: '                \\App\\Jdy2\\FlowNodeKinds::assertAction($node, $action, $comment); // jdy2-r4: node kind action\n',
    });

    // 复测问题 3：确认 / 审批并发时死锁。先锁单据再锁任务（和超时扫描同一顺序），遇死锁整段重试 3 次
    swap(
      runtime,
      'jdy2-r4: lock instance first',
      `                $task = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->lockForUpdate()
                    ->first();
                if (! $task) {
                    throw new \\InvalidArgumentException('task not found');
                }

                $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->where('id', (int) $task->instance_id)
                    ->lockForUpdate()
                    ->first();
`,
      `                // jdy2-r4: lock instance first —— 同一单据上几个人同时确认，各自先锁自己的任务再等单据，
                // 引擎又要改别人的任务（任一确认时取消其余），会互相等成死锁；统一先锁单据
                $peekTask = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->first(['instance_id']);
                if (! $peekTask) {
                    throw new \\InvalidArgumentException('task not found');
                }
                $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->where('id', (int) $peekTask->instance_id)
                    ->lockForUpdate()
                    ->first();
                $task = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->lockForUpdate()
                    ->first();
                if (! $task || (int) $task->instance_id !== (int) $peekTask->instance_id) {
                    throw new \\InvalidArgumentException('task not found');
                }
`,
    );
    swap(
      runtime,
      'jdy2-r4: deadlock retry',
      `            });
        });
    }

    /**
     * 签名记到两处`,
      `            }, 3); // jdy2-r4: deadlock retry（Laravel 遇死锁会整段重试）
        });
    }

    /**
     * 签名记到两处`,
    );

    // 复测问题 5：接口直写的流转也按格式检查（限时整数且有上限、超时处理枚举、意见必填布尔）
    patch({
      file: wf('ApprovalFlowService.php'),
      marker: 'jdy2-r4: save check',
      anchor: "            $nodeCount = $this->countNodes($flow['nodes'] ?? []);\n",
      before: true,
      insert: `            $jdy2Errors = \\App\\Jdy2\\FlowNodeKinds::treeConfigErrors(is_array($flow['nodes'] ?? null) ? $flow['nodes'] : []); // jdy2-r4: save check
            if ($jdy2Errors !== []) {
                throw new \\InvalidArgumentException('无法保存：'.implode('；', $jdy2Errors));
            }
`,
    });

    // 复测问题 2：表单提交提示里的菜单名
    const fis = path.join(newcube, 'services/forms-service/app/Domain/Forms/FormInstanceService.php');
    for (const [from, to] of [
      ["'表单已保存，但同步到审批流失败，请重试'", "'表单已保存，但同步到流转失败，请重试'"],
      ["'该栏目是流程表单，但当前无法确认审批流配置（'", "'该栏目是流程表单，但当前无法确认流转设置（'"],
      ["'该栏目的审批流还没有任何节点，请先在「基础设置 / 审批流设置」中补全流程节点并启用后再提交'",
        "'该栏目的流转还没有任何节点，请先在「基础设置 / 流转设置」中补全流程节点并启用后再提交'"],
      ["'该栏目是流程表单，请先在「基础设置 / 审批流设置」中配置并启用审批流后再提交'",
        "'该栏目是流程表单，请先在「基础设置 / 流转设置」中配置并启用流转后再提交'"],
    ]) {
      swap(fis, to, from, to);
    }

    patch({
      file: wf('Runtime/ApprovalRuntimeEngine.php'),
      marker: 'use \\App\\Jdy2\\FlowKindEngine;',
      anchor: '    use \\App\\Jdy2\\NoBranchHandling; // jdy2-p4: pause when no branch matches\n',
      insert: '\n    use \\App\\Jdy2\\FlowKindEngine; // jdy2-r4: deadlines and reminders\n',
    });
  }

  if (vueweb) {
    // softSwap 直接写文件，检查模式下不跑它（只检查锚点补丁）
    frontend({ vueweb, path, fs: checkOnly ? { existsSync: () => false } : fs, patch, swap });
  }
}

/**
 * 找到才换、找不到就跳过的替换：给 overlay 自己的文件（AI 工作台、cube-ai 等别的包也在改）做改名用，
 * 别人把这句话改掉了也不让整个补丁失败。
 */
function softSwap(fs, file, search, replacement) {
  if (!fs.existsSync(file)) return;
  const text = fs.readFileSync(file, 'utf8');
  if (!text.includes(search)) return;
  fs.writeFileSync(file, text.split(search).join(replacement), 'utf8');
}

/** PC 前端：设计器、审批应用、改名（「审批流」→「流转」，只改显示，路由名 / 接口不改） */
function frontend({ vueweb, path, fs, patch, swap }) {
  const src = (p) => path.join(vueweb, 'src', p);
  const afd = (p) => src(`views/basic-settings/approval-flow-designer/${p}`);
  const app = (p) => src(`views/approval-app/${p}`);

  // ---------------- 设计器：类型 ----------------
  swap(
    afd('types.ts'),
    'jdy2-r4: node kinds type',
    "export type FlowNodeType = 'approval' | 'condition';",
    "export type FlowNodeType = 'approval' | 'condition' | 'notify' | 'handle'; // jdy2-r4: node kinds type（notify / handle 只是插入时的选项，节点本身仍是 approval + kind）",
  );
  swap(
    afd('types.ts'),
    'jdy2-r4: downward mode',
    "export type ApproverMode = 'member' | 'role' | 'memberField' | 'initiator' | 'deptLeader';",
    "export type ApproverMode = 'member' | 'role' | 'memberField' | 'initiator' | 'deptLeader' | 'subordinates' | 'deptMembers'; // jdy2-r4: downward mode",
  );
  patch({
    file: afd('types.ts'),
    marker: 'jdy2-r4: downward fields',
    anchor: '  /** mode=deptLeader 时，取发起人的第 N 级部门负责人（1-10） */\n  deptLeaderLevel: number;\n',
    insert: `  /** jdy2-r4: downward fields。mode=deptMembers 时选的部门（org_dept.id） */
  depts?: { id: string; name: string }[];
  /** mode=deptMembers：members 全部成员 / leaders 只要负责人 */
  deptPick?: 'members' | 'leaders';
  /** mode=subordinates：childLeaders 下级部门负责人 / members 所负责部门的成员 */
  subordinateScope?: 'childLeaders' | 'members';
  /** 含下级部门 */
  includeChildDepts?: boolean;
`,
  });
  patch({
    file: afd('types.ts'),
    marker: 'jdy2-r4: node kind types',
    anchor: 'export interface ApprovalNode {\n',
    before: true,
    insert: `/** jdy2-r4: node kind types。流转节点类型：审批 / 告知确认 / 下发办理（product/47） */
export type Jdy2NodeKind = 'approve' | 'notify' | 'handle';

/** 告知确认 / 下发办理的附加设置；后端 App\\Jdy2\\FlowNodeKinds 读同一份 */
export interface Jdy2NotifyConfig {
  /** 确认 / 提交时必须填意见 */
  commentRequired: boolean;
  /** 限时（小时），0 = 不限时 */
  deadlineHours: number;
  /** 超时：提醒 / 自动确认 / 升级给指定的人 */
  onTimeout: 'remind' | 'autoPass' | 'escalate';
  escalateMembers: MemberRef[];
}

`,
  });
  patch({
    file: afd('types.ts'),
    marker: 'jdy2-r4: node kind field',
    anchor: '  advanced: AdvancedConfig;\n  signature: SignatureConfig;\n',
    insert: '  /** jdy2-r4: node kind field。缺省为审批 */\n  kind?: Jdy2NodeKind;\n  notify?: Jdy2NotifyConfig;\n',
  });

  // ---------------- 设计器：新建、插入 ----------------
  patch({
    file: afd('use-flow-designer.ts'),
    marker: 'jdy2-r4: node kinds import',
    anchor: "import { OTHERWISE_NAME, insertBeforeOtherwise } from './utils/otherwise'; // jdy2-p4: otherwise import\n",
    insert: "import { isJdy2InsertKind, toBackToInitiatorNode, toKindNode } from './utils/node-kind'; // jdy2-r4: node kinds import\n",
  });
  swap(
    afd('use-flow-designer.ts'),
    'jdy2-r4: create kind node',
    "function createNode(type: FlowNodeType): FlowNode {\n  return type === 'approval' ? createApprovalNode() : createConditionNode();\n}",
    "function createNode(type: FlowNodeType): FlowNode {\n  if (isJdy2InsertKind(type)) return toKindNode(createApprovalNode(), type); // jdy2-r4: create kind node\n  return type === 'approval' ? createApprovalNode() : createConditionNode();\n}",
  );
  patch({
    file: afd('use-flow-designer.ts'),
    marker: 'jdy2-r4: back to initiator',
    anchor: '    const node = createNode(type);\n    chain.splice(index, 0, node);\n',
    insert:
      "    // jdy2-r4: back to initiator —— 下发办理默认带一个「发起人验收」，下属办完回到发起人；不要可以删掉\n    if (type === 'handle') chain.splice(index + 1, 0, toBackToInitiatorNode(createApprovalNode()));\n",
  });

  swap(
    afd('components/add-node-button.vue'),
    'jdy2-r4: node kinds menu',
    "  { type: 'approval', label: '审核节点', cls: 'is-approval' },\n  { type: 'condition', label: '条件分支', cls: 'is-condition' },",
    "  { type: 'approval', label: '审批', cls: 'is-approval' },\n  { type: 'notify', label: '告知确认', cls: 'is-notify' }, // jdy2-r4: node kinds menu\n  { type: 'handle', label: '下发办理（办完回到发起人）', cls: 'is-handle' },\n  { type: 'condition', label: '条件分支', cls: 'is-condition' },",
  );
  patch({
    file: afd('components/add-node-button.vue'),
    marker: 'jdy2-r4: node kinds dot',
    anchor: '.is-condition .add-node__dot {\n  background: #8a6bff;\n}\n',
    insert: '\n// jdy2-r4: node kinds dot\n.is-notify .add-node__dot {\n  background: #13a8a8;\n}\n\n.is-handle .add-node__dot {\n  background: #2f88ff;\n}\n',
  });
  swap(afd('components/add-node-button.vue'), 'jdy2-r4: menu width', ':width="200"', ':width="220" data-jdy2="jdy2-r4: menu width"');

  // ---------------- 设计器：设置面板 ----------------
  const panel = afd('components/settings-panel.vue');
  patch({
    file: panel,
    marker: 'jdy2-r4: panel import',
    anchor: "import ConditionSettings from './condition-settings.vue';\n",
    insert:
      "import Jdy2KindSettings from './jdy2-kind-settings.vue'; // jdy2-r4: panel import\nimport {\n  kindOf as jdy2KindOf,\n  kindText as jdy2KindText,\n  visibleButtons as jdy2VisibleButtons,\n} from '../utils/node-kind';\n",
  });
  swap(
    panel,
    'jdy2-r4: people label',
    '<ElTabPane v-if="isApproval && approvalNode" label="审批人" name="approver">\n          <div class="settings-panel__body">\n            <SourceConfig :config="approvalNode.approver" target-label="审批人" />',
    '<ElTabPane v-if="isApproval && approvalNode" :label="jdy2KindText(approvalNode).people" name="approver" data-jdy2="jdy2-r4: people label">\n          <div class="settings-panel__body">\n            <SourceConfig :config="approvalNode.approver" :target-label="jdy2KindText(approvalNode).people" />',
  );
  swap(
    panel,
    'jdy2-r4: strategy label',
    '              <label>多人审批策略</label>',
    '              <label>{{ jdy2KindText(approvalNode).strategyLabel }}<!-- jdy2-r4: strategy label --></label>',
  );
  swap(
    panel,
    'jdy2-r4: strategy options',
    '                <ElOption label="会签（需全部同意）" value="all" />\n                <ElOption label="或签（任意一人同意）" value="any" />\n                <ElOption label="依次审批" value="order" />',
    '                <!-- jdy2-r4: strategy options -->\n                <ElOption :label="jdy2KindText(approvalNode).all" value="all" />\n                <ElOption :label="jdy2KindText(approvalNode).any" value="any" />\n                <ElOption :label="jdy2KindText(approvalNode).order" value="order" />',
  );
  patch({
    file: panel,
    marker: 'jdy2-r4: kind tab',
    anchor: '        <!-- 抄送人（来源选项与审批人一致，无多人策略） -->\n',
    before: true,
    insert: `        <!-- jdy2-r4: kind tab —— 告知确认 / 下发办理的设置 -->
        <ElTabPane
          v-if="isApproval && approvalNode && jdy2KindOf(approvalNode) !== 'approve'"
          :label="jdy2KindOf(approvalNode) === 'notify' ? '确认设置' : '办理设置'"
          name="jdy2kind"
        >
          <Jdy2KindSettings :node="approvalNode" />
        </ElTabPane>

`,
  });
  swap(
    panel,
    'jdy2-r4: visible buttons',
    '<template v-for="btn in approvalNode.buttons" :key="btn.key">',
    '<template v-for="btn in jdy2VisibleButtons(approvalNode)" :key="btn.key"><!-- jdy2-r4: visible buttons -->',
  );

  // ---------------- 设计器：人员来源 ----------------
  const source = afd('components/source-config.vue');
  patch({
    file: source,
    marker: 'jdy2-r4: downward import',
    anchor: "import MemberSelect from './member-select.vue';\n",
    insert: "import Jdy2DownwardSource from './jdy2-downward-source.vue'; // jdy2-r4: downward import\n",
  });
  swap(
    source,
    'jdy2-r4: downward modes',
    "  { value: 'deptLeader', label: '部门负责人' },\n];",
    "  { value: 'deptLeader', label: '上级部门负责人' },\n  { value: 'subordinates', label: '发起人的下属' }, // jdy2-r4: downward modes\n  { value: 'deptMembers', label: '指定部门' },\n];",
  );
  patch({
    file: source,
    marker: 'jdy2-r4: downward block',
    anchor: '      内部组织」中按部门设置，一个部门可以有多个负责人，多人时按上面的审批方式处理。\n    </p>\n  </div>\n',
    insert:
      "  <!-- jdy2-r4: downward block -->\n  <Jdy2DownwardSource\n    v-else-if=\"cfg.mode === 'subordinates' || cfg.mode === 'deptMembers'\"\n    :config=\"cfg\"\n    :target-label=\"targetLabel\"\n  />\n",
  });

  // ---------------- 设计器：节点卡片 ----------------
  const card = afd('components/flow-node-card.vue');
  patch({
    file: card,
    marker: 'jdy2-r4: card import',
    anchor: "import EditableText from './editable-text.vue';\n",
    insert:
      "import {\n  downwardSummary as jdy2DownwardSummary,\n  kindOf as jdy2KindOf,\n  kindText as jdy2KindText,\n} from '../utils/node-kind'; // jdy2-r4: card import\n",
  });
  patch({
    file: card,
    marker: 'jdy2-r4: card summary',
    anchor: "  return '请选择';\n});\n",
    before: true,
    insert: '  const jdy2Down = jdy2DownwardSummary(cfg); // jdy2-r4: card summary\n  if (jdy2Down) return jdy2Down;\n',
  });
  swap(
    card,
    'jdy2-r4: card kind class',
    `<div class="node-card" :data-ai-node="node.id" :class="{ 'is-selected': selected }" @click="onSelect">`,
    `<div class="node-card" :data-ai-node="node.id" :class="[{ 'is-selected': selected }, \`kind-\${jdy2KindOf(node)}\`]" data-jdy2="jdy2-r4: card kind class" @click="onSelect">`,
  );
  swap(
    card,
    'jdy2-r4: card people',
    '<span class="node-card__summary" data-ai="approval.node-body">{{ summary }}</span>',
    '<span class="node-card__summary" data-ai="approval.node-body">{{ jdy2KindText(node).tag ? `${jdy2KindText(node).tag} · ` : \'\' }}{{ summary }}</span><!-- jdy2-r4: card people -->',
  );
  patch({
    file: card,
    marker: 'jdy2-r4: card colors',
    anchor: '.node-card__icon {\n  font-size: 14px;\n}\n',
    insert:
      '\n// jdy2-r4: card colors —— 告知确认青色、下发办理蓝色，和「+」菜单里的色块一致\n.node-card.kind-notify .node-card__header {\n  background: linear-gradient(90deg, #36cfc9, #13a8a8);\n}\n\n.node-card.kind-handle .node-card__header {\n  background: linear-gradient(90deg, #69b1ff, #2f88ff);\n}\n',
  });

  // ---------------- 设计器页面：归一化 + 改名 ----------------
  const designer = afd('index.vue');
  patch({
    file: designer,
    marker: 'jdy2-r4: designer import',
    anchor: "import { pruneBrokenFlowNodes } from './utils/flow-nodes';\n",
    insert: "import { ensureKindDefaults as jdy2EnsureKindDefaults } from './utils/node-kind'; // jdy2-r4: designer import\n",
  });
  swap(
    designer,
    'jdy2-r4: designer normalize',
    "      normalizeSignature(node);\n    } else if (node.type === 'condition') {\n      normalizeConditionBranches(node);",
    "      normalizeSignature(node);\n      jdy2EnsureKindDefaults(node); // jdy2-r4: designer normalize\n    } else if (node.type === 'condition') {\n      normalizeConditionBranches(node);",
  );
  const rename = (file, pairs) => {
    for (const [from, to] of pairs) swap(file, to, from, to);
  };
  rename(designer, [
    ["ElMessage.error('缺少栏目信息，无法加载审批流');", "ElMessage.error('缺少栏目信息，无法加载流转设置');"],
    ["fail(e, '加载审批流失败');", "fail(e, '加载流转设置失败');"],
    ['title="无法打开审批流设计器"', 'title="无法打开流转设计"'],
    ['请从「基础设置 → 审批流设置」中选择栏目后点「配置流程」进入。', '请从「基础设置 → 流转设置」中选择栏目后点「配置流程」进入。'],
    ['back-text="返回审批流设置"', 'back-text="返回流转设置"'],
    ['<p class="afd__meta">审批流设计</p>', '<p class="afd__meta">流转设计</p>'],
    ['<span class="afd__endpoint-sub">审批流开始</span>', '<span class="afd__endpoint-sub">流转开始</span>'],
  ]);
  rename(src('views/basic-settings/approval-flow/index.vue'), [
    ['font-700">审批流设置</h2>', 'font-700">流转设置</h2>'],
    ['仅流程表单栏目可配置审批流，一个栏目只保留一套配置。', '仅流程表单栏目可配置流转（审批、告知确认、下发办理），一个栏目只保留一套配置。'],
    ['description="请从左侧选择一个流程表单栏目，查看并配置审批流"', 'description="请从左侧选择一个流程表单栏目，查看并配置流转"'],
  ]);
  rename(src('locales/langs/zh-cn.ts'), [
    ["'basic-settings_approval-flow': '审批流设置',", "'basic-settings_approval-flow': '流转设置',"],
    ["'basic-settings_approval-flow-designer': '审批流设计',", "'basic-settings_approval-flow-designer': '流转设计',"],
  ]);
  rename(src('views/org-permission/admin-permission/PermissionContent.vue'), [
    ["description: '管理审批流相关能力',", "description: '管理流转设置（审批、告知确认、下发办理）',"],
    ["description: '编辑审批流配置',", "description: '编辑流转设置',"],
  ]);
  patchReplaceAllSafe(fs, src('views/org-permission/admin-permission/PermissionContent.vue'), "    title: '审批流',", "    title: '流转设置',");
  patchReplaceAllSafe(fs, src('views/org-permission/admin-permission/PermissionContent.vue'), "        title: '审批流',", "        title: '流转设置',");
  rename(src('service/api/approval-flow.ts'), [
    ["404: '审批流版本不存在',", "404: '流转设置的版本不存在',"],
    ["审批流接口不可用',", "流转设置接口不可用',"],
  ]);

  // ---------------- 审批应用 ----------------
  const todoDetail = app('todo-detail/index.vue');
  patch({
    file: todoDetail,
    marker: 'jdy2-r4: todo kind import',
    anchor: "import { buildApprovalTimeline } from '../utils/timeline';\n",
    insert:
      "import { kindView as jdy2KindView, readCommentRequired as jdy2ReadCommentRequired, readNodeKind as jdy2ReadNodeKind, rejectEnabled as jdy2RejectEnabled } from '@/jdy2/approval/node-kind'; // jdy2-r4: todo kind import\nimport Jdy2NotifyProgress from '@/jdy2/approval/notify-progress.vue';\n",
  });
  patch({
    file: todoDetail,
    marker: 'jdy2-r4: todo kind view',
    anchor: "const DECISION_VIEW = {\n",
    before: true,
    insert: `// jdy2-r4: todo kind view —— 告知确认 / 下发办理：按钮叫「确认收到」「办完提交」，不出拒绝，意见可配必填
const jdy2CommentRequired = computed(() => jdy2ReadCommentRequired(instance.value?.flow_snapshot, activeNodeId.value));
const jdy2Kind = computed(() =>
  jdy2KindView(jdy2ReadNodeKind(instance.value?.flow_snapshot, activeNodeId.value), jdy2CommentRequired.value),
);
const jdy2CanReject = computed(() => jdy2RejectEnabled(instance.value?.flow_snapshot, activeNodeId.value));
function jdy2DecisionText(view: { title: string; label: string }, key: 'title' | 'label'): string {
  if (jdy2Kind.value.kind === 'approve' || decisionAction.value !== 'approve') return view[key];
  return key === 'title' ? jdy2Kind.value.commentTitle : jdy2Kind.value.commentLabel;
}

`,
  });
  swap(
    todoDetail,
    'jdy2-r4: kind dialog',
    "  if (!canAct.value) return;\n  if (signatureConfig.value.enabled) {",
    "  if (!canAct.value) return;\n  if (signatureConfig.value.enabled || (jdy2Kind.value.kind !== 'approve' && action === 'approve')) { // jdy2-r4: kind dialog",
  );
  swap(
    todoDetail,
    'jdy2-r4: comment required',
    'async function submitDecision(): Promise<void> {\n  if (signatureMissing(decisionPad.value)) return;',
    "async function submitDecision(): Promise<void> {\n  if (decisionAction.value === 'approve' && jdy2CommentRequired.value && !decisionComment.value.trim()) { // jdy2-r4: comment required\n    ElMessage.warning(`请填写${jdy2Kind.value.kind === 'notify' ? '意见' : '办理情况'}`);\n    return;\n  }\n  if (signatureMissing(decisionPad.value)) return;",
  );
  swap(
    todoDetail,
    'jdy2-r4: done text',
    "ElMessage.success(action === 'reject' ? '已拒绝' : '已同意');",
    "ElMessage.success(action === 'reject' ? '已拒绝' : jdy2Kind.value.doneText); // jdy2-r4: done text",
  );
  swap(
    todoDetail,
    'jdy2-r4: kind buttons',
    `<ElButton type="primary" :loading="acting" @click="onAct('approve')">同意</ElButton>
          <ElButton :loading="acting" @click="onAct('reject')">拒绝</ElButton>`,
    `<ElButton type="primary" :loading="acting" @click="onAct('approve')">{{ jdy2Kind.approveLabel }}</ElButton><!-- jdy2-r4: kind buttons -->
          <ElButton v-if="jdy2Kind.kind === 'approve' || jdy2CanReject" :loading="acting" @click="onAct('reject')">拒绝</ElButton>`,
  );
  swap(
    todoDetail,
    'jdy2-r4: dialog texts',
    `<ElDialog v-model="decisionVisible" :title="DECISION_VIEW[decisionAction].title" width="460px">
      <div class="rollback-form">
        <div class="rollback-form__item">
          <label>{{ DECISION_VIEW[decisionAction].label }}</label>
          <ElInput v-model="decisionComment" type="textarea" :rows="3" placeholder="审批意见" />
        </div>

        <div class="rollback-form__item">`,
    `<ElDialog v-model="decisionVisible" :title="jdy2DecisionText(DECISION_VIEW[decisionAction], 'title')" width="460px"><!-- jdy2-r4: dialog texts -->
      <div class="rollback-form">
        <div class="rollback-form__item">
          <label>{{ jdy2DecisionText(DECISION_VIEW[decisionAction], 'label') }}</label>
          <ElInput v-model="decisionComment" type="textarea" :rows="3" :placeholder="jdy2Kind.kind === 'approve' ? '审批意见' : jdy2Kind.commentPlaceholder" />
        </div>

        <div v-if="signatureConfig.enabled" class="rollback-form__item">`,
  );
  patch({
    file: todoDetail,
    marker: 'jdy2-r4: todo progress',
    anchor: '        <div class="side-block">\n          <div class="side-block__title">历史记录</div>\n',
    before: true,
    insert:
      '        <!-- jdy2-r4: todo progress -->\n        <Jdy2NotifyProgress :instance="instance" :user-name-map="userNameMap" />\n\n',
  });

  const readonly = app('components/readonly-detail.vue');
  patch({
    file: readonly,
    marker: 'jdy2-r4: readonly import',
    anchor: "import { approvalResultLabel, buildApprovalTimeline } from '../utils/timeline';\n",
    insert: "import Jdy2NotifyProgress from '@/jdy2/approval/notify-progress.vue'; // jdy2-r4: readonly import\n",
  });
  patch({
    file: readonly,
    marker: 'jdy2-r4: readonly progress',
    anchor: '        <div class="side-block side-block--last">\n          <div class="side-block__title">审批轨迹</div>\n',
    before: true,
    insert:
      '        <!-- jdy2-r4: readonly progress -->\n        <Jdy2NotifyProgress\n          :instance="instance"\n          :user-name-map="userNameMap"\n          :can-remind="mode === \'initiated\'"\n          :system-id="resolvedSystemId"\n          @reminded="load"\n        />\n\n',
  });
  rename(readonly, [
    ['管理员可以在「审批流设置」里给它选一条路', '管理员可以在「流转设置」里给它选一条路'],
    ['或联系管理员调整审批流配置。', '或联系管理员调整流转设置。'],
  ]);

  const todoList = app('todo/index.vue');
  patch({
    file: todoList,
    marker: 'jdy2-r4: todo label import',
    anchor: "import { TODO_TABS, type TodoTabKey, todoSourceLabel, todoTabOf } from '../utils/todo-tabs';\n",
    insert: "import { todoNodeLabel as jdy2TodoNodeLabel } from '@/jdy2/approval/node-kind'; // jdy2-r4: todo label import\n",
  });
  swap(
    todoList,
    'jdy2-r4: todo label',
    '        nodeName: heading.nodeName,\n',
    '        nodeName: jdy2TodoNodeLabel(t, heading.nodeName), // jdy2-r4: todo label\n',
  );

  const timeline = app('utils/timeline.ts');
  patch({
    file: timeline,
    marker: 'jdy2-r4: timeline import',
    anchor: "import { signLabel } from './sign-mode';\n",
    insert: "import { readNodeKind as jdy2ReadNodeKind } from '@/jdy2/approval/node-kind'; // jdy2-r4: timeline import\n",
  });
  patch({
    file: timeline,
    marker: 'jdy2-r4: timeline labels',
    anchor: "    approve: { label: '审批通过', tone: 'ok', icon: Check },\n",
    insert:
      "    jdy2_confirm: { label: '已确认收到', tone: 'ok', icon: Check }, // jdy2-r4: timeline labels\n    jdy2_handled: { label: '已办完提交', tone: 'ok', icon: Check },\n",
  });
  swap(
    timeline,
    'jdy2-r4: timeline kinds',
    '  const tasks = instance?.tasks || [];\n',
    `  // jdy2-r4: timeline kinds —— 告知确认 / 下发办理节点上的「同意」说成「已确认收到」「已办完提交」
  const tasks = (instance?.tasks || []).map((t) => {
    if (t.action !== 'approve') return t;
    const kind = jdy2ReadNodeKind(instance?.flow_snapshot, t.node_id);
    if (kind === 'notify') return { ...t, action: 'jdy2_confirm' };
    if (kind === 'handle') return { ...t, action: 'jdy2_handled' };
    return t;
  });
`,
  );

  // ---------------- AI 鼠标搭建按菜单文字找入口：新旧两个名字都认 ----------------
  softSwap(
    fs,
    src('jdy2/cube-ai/engine/approval/actions.ts'),
    "(m) => visible(m) && m.textContent?.trim() === '审批流设置',",
    "(m) => visible(m) && ['流转设置', '审批流设置'].includes(m.textContent?.trim() || ''), // jdy2-r4: menu renamed",
  );
  softSwap(fs, src('jdy2/cube-ai/engine/approval/actions.ts'), "'菜单「审批流设置」'", "'菜单「流转设置」'");

  // ---------------- 其余界面文案（overlay 自己的文件，别的包也在改：找到才换） ----------------
  const soft = (file, pairs) => {
    for (const [from, to] of pairs) softSwap(fs, src(file), from, to);
  };
  soft('jdy2/approval/stuck-instances.vue', [['审批流', '流转']]);
  // 复测问题 2：AI 鼠标搭建的提示、英文语言包。菜单入口那句（新旧名字都认）不在这里，别动
  soft('jdy2/cube-ai/engine/approval/actions.ts', [
    ["'审批流设计器没有打开'", "'流转设计器没有打开'"],
    ["'这条审批流正在启用，启用中的版本不能改。", "'这条流转正在启用，启用中的版本不能改。"],
    ["'另一条审批流还有没保存的修改，先保存或放弃它'", "'另一条流转还有没保存的修改，先保存或放弃它'"],
    ["'审批流设置页'", "'流转设置页'"],
    ["'审批流设计器'", "'流转设计器'"],
    ["'这条审批流里已经有内容了，", "'这条流转里已经有内容了，"],
    ["'这条审批流刚被别人改过，要先看看最新的'", "'这条流转刚被别人改过，要先看看最新的'"],
    ["'你没有修改这条审批流的权限'", "'你没有修改这条流转的权限'"],
    ["'打开的不是这张表单的审批流'", "'打开的不是这张表单的流转'"],
    ["'这条审批流已经不是草稿'", "'这条流转已经不是草稿'"],
  ]);
  soft('locales/langs/en-us.ts', [
    ["'basic-settings_approval-flow': 'Approval flow settings',", "'basic-settings_approval-flow': 'Workflow settings',"],
    ["'basic-settings_approval-flow-designer': 'Approval Flow Designer',", "'basic-settings_approval-flow-designer': 'Workflow Designer',"],
  ]);
  soft('views/home/modules/hero-launch.vue', [['业务表单、审批流程、打印模板和看板', '业务表单、流转（审批 / 告知 / 下发）、打印模板和看板']]);
  soft('views/home/modules/my-systems.vue', [['业务表单、审批流程、打印模板与数据看板', '业务表单、流转、打印模板与数据看板']]);
  soft('views/ai-system/index.vue', [["label: '条审批流' }", "label: '条流转' }"]]);
  soft('views/ai-studio/composables/use-swarm.ts', [["  flows: '审批流',", "  flows: '流转',"], ["  flows: '画审批流',", "  flows: '画流转'," ]]);
  soft('views/ai-studio/modules/swarm/swarm-board.vue', [['点任意一张看真实审批流', '点任意一张看真实流转'], ['AI 正在设计审批流、打印模板和数据工厂', 'AI 正在设计流转、打印模板和数据工厂']]);
  soft('views/ai-studio/modules/completeness-badge.vue', [['补完会重跑一遍字段与审批流', '补完会重跑一遍字段与流转']]);
  soft('views/ai-studio/modules/flow-canvas.vue', [['description="这张表单没有审批流"', 'description="这张表单没有流转"'], ['<span class="ai-flow__endpoint-sub">审批流开始</span>', '<span class="ai-flow__endpoint-sub">流转开始</span>']]);
  soft('views/ai-studio/index.vue', [['包括表单、审批流、打印模板、报表和看板', '包括表单、流转、打印模板、报表和看板'], ['<ElTabPane v-if="activeFlow" label="审批流" name="flow" />', '<ElTabPane v-if="activeFlow" label="流转" name="flow" />']]);
  soft('views/ai-studio/composables/use-studio.ts', [["artifacts: '正在配置审批流与打印模板',", "artifacts: '正在配置流转与打印模板',"]]);
  soft('jdy2/cube-ai/ui/map.ts', [['`${f.name}的审批流`', '`${f.name}的流转`'], [": '审批流'),", ": '流转'),"], ['`${b.name}的审批流`', '`${b.name}的流转`']]);
  soft('jdy2/cube-ai/ui/chat-body.vue', [["item.name.replace(/的审批流$/, '')", "item.name.replace(/的(审批流|流转)$/, '')"], ["'先启用审批流？'", "'先启用流转？'"]]);
  soft('jdy2/cube-ai/ui/build-strip.vue', [['`审批流第 ${e.index} 条', '`流转第 ${e.index} 条']]);
  soft('views/platform-manage/customer-center/customer-center-utils.ts', [["  workflow: '审批流',", "  workflow: '流转',"]]);
  soft('views/platform-manage/biz-flow/flows/enterprise.ts', [['自动做出表单、审批流程、打印模板', '自动做出表单、流转、打印模板'], ['审批流设置', '流转设置']]);
  soft('views/platform-manage/sys-ai-patterns/index.vue', [["label: '审批流骨架' }", "label: '流转骨架' }"], ['AI 生成审批流、打印模板时', 'AI 生成流转、打印模板时']]);
  soft('components/market/market-structure-viewer.vue', [["  flow: '审批流程',", "  flow: '流转',"], ['<h5>审批流程</h5>', '<h5>流转</h5>'], ['description="这个商品不含审批流程"', 'description="这个商品不含流转"']]);
  soft('components/market/market-dict.ts', [["approval: '审批流模板',", "approval: '流转模板',"]]);
  soft('components/market-seller/scan-hints.ts', [['给该流程表单配置审批流，或改为普通表单。', '给该流程表单配置流转，或改为普通表单。']]);
  soft('views/docgen/rules-dialog.vue', [['结束的审批流程', '结束的流转'], ['审批流程结束时', '流转结束时'], ['每结束一次审批流程', '每走完一次流转'], ['里的单据审批流程{{', '里的单据流转{{'], ['没有审批流程，只能手工生成', '没有流转，只能手工生成']]);
}

/** 只换一处，找不到就跳过（上游文件里同一句出现在两层缩进时用） */
function patchReplaceAllSafe(fs, file, search, replacement) {
  softSwap(fs, file, search, replacement);
}
