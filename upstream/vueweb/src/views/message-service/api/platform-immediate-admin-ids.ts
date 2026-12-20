/** 平台即时发送按全局 user_id 一人一条，而不是按企业+人计数。 */
export const PLATFORM_IMMEDIATE_RECIPIENT_LIMIT = 5000;

export function selectPlatformImmediateAdminIds(
  recipients: Array<{ adminId: string }>,
  limit = PLATFORM_IMMEDIATE_RECIPIENT_LIMIT,
): { adminIds: string[]; overLimit: boolean } {
  const ids = [
    ...new Set(recipients.map((item) => String(item.adminId || '').trim()).filter(Boolean)),
  ];
  return { adminIds: ids.length > limit ? [] : ids, overLimit: ids.length > limit };
}
