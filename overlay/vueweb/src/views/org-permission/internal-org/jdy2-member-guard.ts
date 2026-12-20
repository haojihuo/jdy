import { reactive } from 'vue';

/**
 * 成员编辑弹窗里「哪些项不能改、为什么」（复核 R3-05、R3-09）。
 * 由 overlay/patches.d/70-frontend.mjs 接进上游的 internal-org/index.vue（写入）和 dialog.vue（读取）。
 *
 * 背景：后端这一轮收紧了三件事，前端入口还照旧，点了才报错：
 *   - 已启用自己账号的成员，手机号管理员改不了（users-service Jdy2IdentityGuard，422 USER_MOBILE_CHANGE_FORBIDDEN）；
 *   - 只有超级管理员能调整角色、新增管理员；超管不能改自己的角色；企业创建人不能被降级（company-service Jdy2OrgGuard）；
 *   - 代绑微信只对「本企业代开且从未登录」的账号开放（DelegateBindGuard）。
 * 这里只做「入口置灰 + 说明原因」，不新增功能；最终以后端判断为准。
 *
 * 「成员是否已启用账号」前端目前无从得知（成员列表接口不返回）。约定两个可选字段，后端返回了就按它来：
 *   mobile_editable === true      → 手机号可改（否则编辑时一律置灰）
 *   can_delegate_bind === false   → 隐藏「绑定微信」（没返回时照旧显示，点了由后端给出原因）
 */
export type Jdy2PermissionRole = 'superAdmin' | 'admin' | 'employee';

export const jdy2MemberGuard = reactive({
  operatorRole: 'employee' as Jdy2PermissionRole,
  operatorUserId: 0,
  target: null as null | { userId: number; isCreator: boolean; mobileEditable: boolean },
});

/** 编辑成员时手机号是否置灰 */
export function jdy2PhoneLocked(mode: 'create' | 'edit'): boolean {
  if (mode !== 'edit') return false;
  return jdy2MemberGuard.target?.mobileEditable !== true;
}

export const JDY2_PHONE_LOCK_HINT =
  '成员启用账号后，手机号只能由本人修改，管理员不能代改。尚未登录过的账号如果手机号填错了，请删除该成员后重新添加。';

/** 角色下拉不可用的原因；空串表示可以调整 */
export function jdy2RoleLockReason(mode: 'create' | 'edit'): string {
  if (jdy2MemberGuard.operatorRole !== 'superAdmin') {
    return mode === 'create'
      ? '只有超级管理员可以新增管理员；你添加的成员角色固定为「员工」。'
      : '只有超级管理员可以调整成员角色。';
  }
  if (mode !== 'edit') return '';
  const target = jdy2MemberGuard.target;
  if (!target) return '';
  if (target.isCreator) return '企业创建人的角色不能调整。';
  if (target.userId > 0 && target.userId === jdy2MemberGuard.operatorUserId) {
    return '不能调整自己的角色，请由其他超级管理员操作。';
  }
  return '';
}
