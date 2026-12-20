/**
 * 平台后台 Y5：L3 动作前的二次验证（F4；Y1 发布稿 admin-handoff/Y1-权限点.md §5）。
 * FD5：改为直接用 Y1 的 service/api/ops.ts（弹 6 位码 → POST /api/v1/ops/2fa/verify → X-Ops-Verify-Token，只存内存），
 * 与「员工与角色」「客户运维」等页共用一份凭证缓存；接口、头名、取消时 reject(new Error('cancelled')) 的行为不变。
 */
export { clearOpsVerify, opsVerifyHeaders } from '@/service/api/ops';
