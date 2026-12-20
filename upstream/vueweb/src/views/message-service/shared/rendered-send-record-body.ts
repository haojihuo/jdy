/** 只取发送时正文快照；undefined=接口未返回字段，null=历史快照未留存。 */
export function pickRenderedSendRecordBody<T extends { rendered_content?: string | null }>(
  record?: T,
): string | null | undefined {
  if (!record || !Object.hasOwn(record, 'rendered_content')) return undefined;
  return typeof record.rendered_content === 'string' ? record.rendered_content : null;
}
