const AI_SESSION_ID_KEY = 'FORM_DESIGNER_AI_SESSION_ID';

/** session_id 仅在浏览器页签关闭时清理；左侧 Tab 切换与 SPA 路由离开均保留。 */
function createAiSessionId(): string {
  return `form-designer-ai-${Date.now()}-${Math.random().toString(16).slice(2)}`;
}

export function getAiSessionId(): string {
  let sessionId = sessionStorage.getItem(AI_SESSION_ID_KEY);
  if (!sessionId) {
    sessionId = createAiSessionId();
    sessionStorage.setItem(AI_SESSION_ID_KEY, sessionId);
  }
  return sessionId;
}

export function clearAiSessionId(): void {
  sessionStorage.removeItem(AI_SESSION_ID_KEY);
}
