-- XF / RT1：上线前只读核对。找出「还没审完、发起人没登记为平台员工」的单子，上线后这些单子不能通过，只能驳回重提或先登记发起人。
-- 用一个能读下面各库的只读账号执行；库名有自定义前后缀的先改库名。只有 SELECT，不改数据。0 行 = 没有受影响的单子。
-- 各库表的字符集、排序规则不一致（UNION 会报 Illegal mix of collations），所以每一列都显式转成 utf8mb4_unicode_ci；只读，不改会话以外的东西。
-- 客户、服务商发起的（对公转账、服务商提审）和系统发起的（requested_by = 0）不受影响，没列。
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SELECT x.* FROM (
  SELECT CONVERT('钱包调账' USING utf8mb4) COLLATE utf8mb4_unicode_ci AS kind, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci AS ref, requested_by AS requester FROM jdy2_billing.wallet_adjustments WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('原路退款和订单退款' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_billing.refunds WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('结算操作' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_billing.settlement_ops WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('佣金规则变更' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_billing.commission_rule_changes WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('佣金账单复核（初审人）' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, first_reviewer_id FROM jdy2_billing.commission_statements WHERE second_reviewer_id IS NULL AND first_reviewer_id > 0
  UNION ALL SELECT CONVERT('市场退款（多半是买家或服务商发起，人工看）' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_billing.market_refunds WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('伙伴审核单' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_partner.pt_admin_requests WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('伙伴审核单（第一位审核人）' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, first_reviewed_by FROM jdy2_partner.pt_admin_requests WHERE status = 'PENDING' AND first_reviewed_by IS NOT NULL
  UNION ALL SELECT CONVERT('评分调整' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, created_by FROM jdy2_partner.ps_score_events WHERE status = 'PENDING_APPROVAL'
  UNION ALL SELECT CONVERT('评分模型' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, published_by FROM jdy2_partner.ps_models WHERE status = 'PENDING_APPROVAL'
  UNION ALL SELECT CONVERT('清退建议（第一位确认人）' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, confirmed_by FROM jdy2_partner.ps_suggestions WHERE status = 'CONFIRMED' AND action = 'FORCE_EXIT'
  UNION ALL SELECT CONVERT('申诉（原处理人）' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, original_operator_id FROM jdy2_partner.ps_appeals WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('违约账单' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(bill_no USING utf8mb4) COLLATE utf8mb4_unicode_ci, created_by FROM jdy2_partner.ps_penalty_bills WHERE status = 'PENDING_REVIEW'
  UNION ALL SELECT CONVERT('违约账单撤销' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(bill_no USING utf8mb4) COLLATE utf8mb4_unicode_ci, cancel_requested_by FROM jdy2_partner.ps_penalty_bills WHERE status = 'CANCEL_PENDING'
  UNION ALL SELECT CONVERT('推荐关系变更' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, COALESCE(first_reviewer_id, requested_by) FROM jdy2_partner.pr_binding_changes WHERE status = 'PENDING' AND (action <> 'COMPANY_REQUEST' OR first_reviewer_id IS NOT NULL)
  UNION ALL SELECT CONVERT('流程干预' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_partner.pf_interventions WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('市场审核单' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_market.mkt_dual_reviews WHERE status = 'PENDING'
  UNION ALL SELECT CONVERT('自营商品上架' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(review_no USING utf8mb4) COLLATE utf8mb4_unicode_ci, submitted_by FROM jdy2_market.mkl_reviews WHERE owner_partner_id = 0 AND open_key IS NOT NULL
  UNION ALL SELECT CONVERT('客户评分规则' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, submitted_by FROM jdy2_custops.cs_score_rule_changes WHERE status = 'pending'
  UNION ALL SELECT CONVERT('代查看' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_custops.cs_support_requests WHERE status = 'pending'
  UNION ALL SELECT CONVERT('客户运维单' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, submitted_by_user FROM jdy2_custops.cs_ops_requests WHERE (status = 'pending' OR (status = 'failed' AND outcome_unknown = 1))
  UNION ALL SELECT CONVERT('官网下线和恢复' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_site.site_admin_changes WHERE status = 'pending'
  UNION ALL SELECT CONVERT('提示词发布' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_by FROM jdy2_newcube_ai.ai_prompt_changes WHERE status = 'pending'
  UNION ALL SELECT CONVERT('教程助手改配置' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, user_id FROM jdy2_newcube_ai.ai_guide_cards WHERE status = 'reviewing'
  UNION ALL SELECT CONVERT('配置变更' USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(id USING utf8mb4) COLLATE utf8mb4_unicode_ci, requested_user FROM jdy2_newcube.ops_config_changes WHERE status = 'pending'
) x
WHERE x.requester <> 0 AND x.requester NOT IN (SELECT linked_user_id FROM jdy2_ops.ops_staff);
-- 角色变更单记的是员工号，单独查：没有员工号的旧单子也不能再通过
SELECT '角色变更' AS kind, id AS ref, requested_by AS requester FROM jdy2_ops.ops_role_changes WHERE status = 'pending' AND (requested_by_staff_id IS NULL OR requested_by_staff_id <= 0);
