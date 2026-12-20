export interface PlatformTaskPushParams {
  tid: string | number;
  pushMethods?: string[] | string;
  message?: string;
}

/** 平台规则任务只提交一次，绝不能传 adminid 后再按人循环调用。 */
export function buildPlatformTaskPushPayload(
  params: PlatformTaskPushParams,
): Record<string, unknown> {
  const methods = Array.isArray(params.pushMethods)
    ? params.pushMethods
    : String(params.pushMethods || '').split(',');
  const normalizedMethods = methods.map((method) => method.trim()).filter(Boolean);
  const payload: Record<string, unknown> = {
    tid: String(params.tid),
    cid: '0',
    pushMethods: normalizedMethods.length ? normalizedMethods : ['站内信'],
  };
  if (params.message) {
    payload.message = params.message;
    payload.content = params.message;
  }
  return payload;
}
