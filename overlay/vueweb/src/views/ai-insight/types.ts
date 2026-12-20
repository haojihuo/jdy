import type {
  AiInsightEvidence,
  AiInsightIntent,
  AiInsightStep,
  AiInsightTurnStatus,
  AiInsightVerification,
} from '@/service/api/ai-insight';

/** 页面上一轮问答的渲染态：落库的 turn + 流式过程中的临时标记 */
export interface TurnView {
  id: number | null;
  question: string;
  status: AiInsightTurnStatus;
  reasoning: string;
  steps: AiInsightStep[];
  answer: string;
  evidence: AiInsightEvidence[];
  /** 数字核对与出处（done 后才有） */
  verification: AiInsightVerification | null;
  /** 这一轮按什么模式跑（快速查数 / 分析 …） */
  intent: AiInsightIntent | null;
  /** 回答后的追问建议 */
  followUps: string[];
  scopeLabel: string | null;
  error: string | null;
  durationMs: number | null;
  /** 还在流（思考 / 回答任一在动） */
  streaming: boolean;
  /** 回答已开始流出来（思考块可以收起了） */
  answering: boolean;
}
