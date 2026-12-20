import type { ComputedRef, InjectionKey, Ref } from 'vue';
import type { Connection } from '@vue-flow/core';
import type { AiToolRunStep } from '@/service/api/ai-tools';
import type { WfContext, WfProblem } from './model';

/** 画布编辑器提供给节点卡片的东西（节点卡片由画布组件渲染，不方便一层层传） */
export interface WfEditorContext {
  ctx: ComputedRef<WfContext>;
  /** 节点 id → 它身上的问题 */
  problems: ComputedRef<Map<string, WfProblem[]>>;
  /** 节点 id → 上一次测试里它的执行记录 */
  steps: ComputedRef<Map<string, AiToolRunStep>>;
  selectedId: Ref<string | null>;
  /**
   * 拉线时这条线能不能连。只挂在各个连线口上，不能挂在画布上：
   * 画布会拿同一个函数重新校验已有的线，而「这条线已经有了」会让它把现有的线全部丢掉。
   */
  canConnect: (c: Connection) => boolean;
}

export const WF_EDITOR_KEY: InjectionKey<WfEditorContext> = Symbol('ai-tool-workflow-editor');
