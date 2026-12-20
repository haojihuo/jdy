/**
 * 合作伙伴 · 沙箱（G 包）企业端接口类型。
 *
 * 网关 /api/v1/partner/sandbox/** 原样转给 partner-service 的 Sandbox 模块（契约 product/13 §3、§7）。
 * 返回统一 {code, message, data}，code = 'OK' 才算成功；错误码见契约 §2。
 *
 * 差异树是 installer-service 用 jdy-tenant-kit 的 DiffBuilder 算出来的「逻辑包」差异，按
 * 系统 → 栏目 → 表单 → 字段 / 审批 / 打印 分组；节点 op 只有新增 / 修改 / 删除 / 未变（未变的父节点用于挂子节点）。
 * 前端读取时对缺字段容错（可选字段 + 兜底），后端多给少给都不会白屏。
 */
declare namespace Api {
  namespace PartnerSandbox {
    interface Envelope<T> {
      code: string;
      message?: string;
      data: T;
    }

    /** 沙箱状态（契约 §7 SandboxGateway::status） */
    type SandboxState = 'CREATING' | 'READY' | 'FAILED' | 'PUBLISHING' | 'PUBLISHED' | 'ROLLED_BACK' | 'DESTROYED';

    /** 差异对象类型 */
    type ObjectType =
      | 'system'
      | 'column'
      | 'form'
      | 'field'
      | 'approval'
      | 'print'
      | 'page'
      | 'dataflow'
      | 'publish_scope';

    type DiffOp = 'added' | 'modified' | 'removed' | 'unchanged';

    interface SandboxStatus {
      state: SandboxState;
      /** 0–100 */
      progress: number;
      error?: string | null;
      sandbox_company_id?: number | null;
      /** 最近一个安装器任务 */
      last_task?: TaskBrief | null;
    }

    interface TaskBrief {
      id: number;
      kind: 'sandbox_clone' | 'delegation_snapshot' | 'delegation_publish' | 'delegation_rollback';
      status: 'PENDING' | 'RUNNING' | 'SUCCEEDED' | 'FAILED' | 'COMPENSATED' | 'COMPENSATE_INCOMPLETE';
      progress: number;
      error?: string | null;
    }

    /** 单个属性变更（表单字段的 label、required、选项…；审批节点；打印模板的单元格计数等） */
    interface PropChange {
      path: string;
      /** 给人看的名称，如「标题」「必填」「选项」 */
      label?: string;
      before?: unknown;
      after?: unknown;
    }

    interface DiffNode {
      /** 逻辑键，如 sys:5、col:42、form:42、field:42/fld_3、flow:42、print:17 */
      key: string;
      type: ObjectType;
      name: string;
      op: DiffOp;
      children?: DiffNode[];
      /** 修改类的明细 */
      changes?: PropChange[];
      /** 删除字段：生产里已有多少条数据（只读统计，可能为 null = 未统计） */
      data_count?: number | null;
      /** 删除字段默认处理：hide = 生产里改为隐藏（数据保留）；remove = 彻底移除 */
      removal_default?: 'hide' | 'remove';
      /** 字段类型变更是否在兼容矩阵内 */
      type_change?: { from: string; to: string; compatible: boolean } | null;
      /** 是否为新建对象（沙箱 id ≥ 10 亿） */
      is_new?: boolean;
      /** reference_only：只读克隆的外部系统 */
      reference_only?: boolean;
    }

    type LintLevel = 'error' | 'warning' | 'info';

    interface LintItem {
      level: LintLevel;
      /** 规则编码，如 FIELD_STILL_REFERENCED、PARTNER_MEMBER_REF、INCOMPATIBLE_TYPE_CHANGE */
      code?: string;
      msg: string;
      /** 关联对象逻辑键（点击可在差异树里定位） */
      ref?: string | null;
    }

    interface DiffSummary {
      added: number;
      modified: number;
      removed: number;
      by_type?: Partial<Record<ObjectType, { added: number; modified: number; removed: number }>>;
      lint_errors?: number;
      lint_warnings?: number;
    }

    /** GET /delegations/{id}/submissions/{sid}/review */
    interface Review {
      diff_id: number;
      delegation_id: number;
      submission_id: number;
      /** PENDING：installer 还在算；READY：可看；FAILED：算失败 */
      status: 'PENDING' | 'READY' | 'FAILED';
      error?: string | null;
      summary: DiffSummary;
      tree: DiffNode[];
      lint: LintItem[];
      /** 沙箱只读冻结后生成的提交包哈希，审核意见挂在这一版上 */
      package_hash?: string | null;
      generated_at?: string | null;
    }

    interface QuotaIssue {
      key: string;
      name?: string;
      limit?: number;
      used?: number;
      need?: number;
      code?: string;
    }

    interface Conflict {
      key: string;
      type: ObjectType;
      name: string;
      /** 冲突原因：生产在基线之后被改过（超管强制解锁等） */
      reason: string;
    }

    /** GET /delegations/{id}/submissions/{sid}/precheck */
    interface Precheck {
      ok: boolean;
      quota_issues: QuotaIssue[];
      conflicts: Conflict[];
      /** lint 里的 error 级问题（有则不能发布） */
      blocking_lint?: LintItem[];
    }

    /** POST /delegations/{id}/submissions/{sid}/publish 的请求体 */
    interface PublishOptions {
      /** 删除字段的默认处理 */
      hidden_fields_mode: 'hide' | 'remove';
      /** 逐字段覆盖：键 = 字段逻辑键 field:{col}/{fieldId} */
      field_overrides?: Record<string, 'hide' | 'remove'>;
      /** 冲突处理：键 = 对象逻辑键 */
      conflict_resolutions?: Record<string, 'overwrite' | 'skip'>;
      /** 灰度：新系统 / 新栏目只对审核人可见 */
      gray_release: boolean;
    }

    interface TaskLog {
      seq: number;
      level: 'info' | 'warning' | 'error';
      msg: string;
      at: string;
      step?: string | null;
    }

    /** GET /tasks/{taskId}?after_seq= */
    interface TaskProgress extends TaskBrief {
      logs: TaskLog[];
      next_seq: number;
      result?: Record<string, unknown> | null;
    }

    /** GET /delegations/{id}/publishes/latest */
    interface PublishRecord {
      id: number;
      submission_id: number;
      status: 'PUBLISHING' | 'PUBLISHED' | 'PUBLISH_FAILED' | 'ROLLING_BACK' | 'ROLLED_BACK' | 'ROLLBACK_INCOMPLETE';
      task?: TaskBrief | null;
      rollback_task?: TaskBrief | null;
      published_at?: string | null;
      /** 验收期内可回滚的截止时间 */
      rollback_until?: string | null;
      can_rollback: boolean;
      /** 发布 / 回滚报告：做了什么、哪些对象跳过、哪些补偿不完整 */
      report?: {
        changes?: string[];
        skipped?: string[];
        incomplete?: string[];
        /** W1：灰度对象。reviewers = 只发布给审核人；super_admins = 没找到审核人，只发布给超管；off = 没开灰度 */
        gray_audience?: GrayAudience | null;
        /** W1：这次发布在残留清理队列里还没处理完的条数 */
        residuals_open?: number;
      } | null;
    }

    type GrayAudience = 'reviewers' | 'super_admins' | 'off';

    /** W1 残留清理队列（平台端 /api/v1/partner/admin/sandbox/residuals） */
    type ResidualStatus = 'OPEN' | 'EXECUTING' | 'RESOLVED' | 'DISMISSED';

    /** publish_compensate = 发布失败自动回滚没撤干净；rollback = 企业回滚不完整；abandoned = 平台放弃的发布后来写进了生产；legacy = 第一批老记录 */
    type ResidualSource = 'publish_compensate' | 'rollback' | 'abandoned' | 'legacy';

    interface Residual {
      id: number;
      delegation_id: number;
      publish_id: number | null;
      origin_company_id: number;
      source: ResidualSource | string;
      /** 补偿记录类型；rollback_publish = 整次回滚一次发布；空 = 只有文字的人工项 */
      op: string | null;
      label: string;
      message: string;
      /** 带补偿记录、可以自动重试 */
      retryable: boolean;
      status: ResidualStatus;
      review_id: number | null;
      /** 有一张双人审核单还没审 */
      review_pending: boolean;
      task_id: number | null;
      attempts: number;
      last_error: string | null;
      resolution: string | null;
      created_at: string | null;
      resolved_at: string | null;
      /** 只有详情接口带 */
      entry?: Record<string, unknown> | null;
    }

    interface ResidualPage {
      items: Residual[];
      total: number;
      page: number;
      page_size: number;
    }

    interface ResidualQuery {
      status?: ResidualStatus | '';
      delegation_id?: number;
      publish_id?: number;
      origin_company_id?: number;
      page?: number;
      page_size?: number;
    }
  }
}
