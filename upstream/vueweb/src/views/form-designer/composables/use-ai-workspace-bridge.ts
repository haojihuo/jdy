import { ref } from 'vue';

export type AiWorkspaceBridgeMode = 'idle' | 'generating' | 'generated' | 'error';

type GenerateHandler = (prompt: string) => void | Promise<void>;
type PanelFocusHandler = () => void;

const workspaceMode = ref<AiWorkspaceBridgeMode>('idle');
const generateHandler = ref<GenerateHandler | null>(null);
const focusAiPanelHandler = ref<PanelFocusHandler | null>(null);
const focusComponentPanelHandler = ref<PanelFocusHandler | null>(null);

export function useAiWorkspaceBridge() {
  function registerGenerateHandler(handler: GenerateHandler): void {
    generateHandler.value = handler;
  }

  function unregisterGenerateHandler(): void {
    generateHandler.value = null;
  }

  function registerFocusAiPanelHandler(handler: PanelFocusHandler): void {
    focusAiPanelHandler.value = handler;
  }

  function unregisterFocusAiPanelHandler(): void {
    focusAiPanelHandler.value = null;
  }

  function registerFocusComponentPanelHandler(handler: PanelFocusHandler): void {
    focusComponentPanelHandler.value = handler;
  }

  function unregisterFocusComponentPanelHandler(): void {
    focusComponentPanelHandler.value = null;
  }

  function requestFocusAiPanel(): void {
    focusAiPanelHandler.value?.();
  }

  async function requestAiGenerate(prompt: string): Promise<void> {
    requestFocusAiPanel();
    await generateHandler.value?.(prompt);
  }

  function requestFocusComponentPanel(): void {
    focusComponentPanelHandler.value?.();
  }

  function setWorkspaceMode(mode: AiWorkspaceBridgeMode): void {
    workspaceMode.value = mode;
  }

  return {
    workspaceMode,
    registerGenerateHandler,
    unregisterGenerateHandler,
    registerFocusAiPanelHandler,
    unregisterFocusAiPanelHandler,
    registerFocusComponentPanelHandler,
    unregisterFocusComponentPanelHandler,
    requestAiGenerate,
    requestFocusAiPanel,
    requestFocusComponentPanel,
    setWorkspaceMode,
  };
}
