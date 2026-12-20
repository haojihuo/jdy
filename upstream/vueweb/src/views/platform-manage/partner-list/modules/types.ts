/** 伙伴详情里身份操作对话框的动作：平台身份操作 + 清退（force-exit 带 expel）+ 手动标记 */
export type OpAction = Api.PartnerCore.MembershipOp | 'expel' | 'flag';
