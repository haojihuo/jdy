-- 服务商订单「已付款但没开通」只读核查。只有 SELECT，整段放在只读事务里。
-- 状态：2026-12-16 在开发服务器临时库上试跑过（语法、字段、只读都对）；正式站没有执行过。
-- 用法（数据库机）：mysql --table < 本文件
-- 不输出企业名、联系方式。金额单位：分。refunded = billing 已退金额；refunded 不小于 paid 的不用再处理。
SET SESSION TRANSACTION READ ONLY;
START TRANSACTION READ ONLY;

SELECT '1 年费/续费/升级/充值：billing 已付，本地没对上或没开通' AS section;
SELECT o.order_no, o.ext_idem_key AS request_no, o.company_id, o.type, o.sub_type, o.ref_type, o.ref_id,
       o.payable_cents AS paid, (SELECT COALESCE(SUM(r.amount_cents), 0) FROM jdy2_billing.partner_refunds r WHERE r.order_no = o.order_no) AS refunded,
       o.paid_at, p.status AS local_status, p.order_no AS local_order_no, p.amount_cents AS local_amount,
       CASE WHEN p.id IS NULL THEN '本地没有记录'
            WHEN p.order_no IS NULL THEN '本地没存单号'
            WHEN p.company_id <> o.company_id OR p.amount_cents <> o.payable_cents THEN '企业或金额对不上'
            ELSE '有记录但没履约' END AS problem
FROM jdy2_billing.orders o
LEFT JOIN jdy2_partner.pt_billing_orders p ON BINARY p.request_no = BINARY o.ext_idem_key
WHERE o.status = 'PAID' AND o.ref_type IN ('PT_MEMBERSHIP', 'PT_PLAN_CHANGE', 'PT_WALLET_TOPUP')
  AND (p.id IS NULL OR p.order_no IS NULL OR p.handled_at IS NULL OR p.company_id <> o.company_id OR p.amount_cents <> o.payable_cents)
ORDER BY o.paid_at;

SELECT '2 标成已履约，但年费/续费/升级没有对应的计期记录，且没退满' AS section;
SELECT p.order_no, p.request_no, p.company_id, p.sub_type, p.ref_type, p.ref_id, p.amount_cents AS paid,
       (SELECT COALESCE(SUM(r.amount_cents), 0) FROM jdy2_billing.partner_refunds r WHERE BINARY r.order_no = BINARY p.order_no) AS refunded,
       p.paid_at, p.handled_at, m.status AS membership_status, c.status AS change_status
FROM jdy2_partner.pt_billing_orders p
LEFT JOIN jdy2_partner.pt_membership_periods d ON d.order_no = p.order_no
LEFT JOIN jdy2_partner.pt_memberships m ON p.ref_type = 'PT_MEMBERSHIP' AND m.id = CAST(p.ref_id AS UNSIGNED)
LEFT JOIN jdy2_partner.pt_plan_changes c ON p.ref_type = 'PT_PLAN_CHANGE' AND c.id = CAST(p.ref_id AS UNSIGNED)
WHERE p.status = 'PAID' AND p.handled_at IS NOT NULL AND p.ref_type IN ('PT_MEMBERSHIP', 'PT_PLAN_CHANGE') AND d.id IS NULL
HAVING refunded < paid
ORDER BY p.paid_at;

SELECT '3 同一笔业务付了不止一次（入驻费、同一张升级单）' AS section;
SELECT ref_type, ref_id, sub_type, company_id, COUNT(*) AS paid_orders, SUM(amount_cents) AS paid, GROUP_CONCAT(order_no) AS order_nos
FROM jdy2_partner.pt_billing_orders
WHERE status = 'PAID' AND (ref_type = 'PT_PLAN_CHANGE' OR sub_type = 'NEW')
GROUP BY ref_type, ref_id, sub_type, company_id HAVING COUNT(*) > 1;

SELECT '4 流程自建缴费单：billing 已付，本地没入账' AS section;
SELECT o.order_no, o.ext_idem_key AS pay_no, o.company_id, o.payable_cents AS paid, o.paid_at, f.status AS local_status,
       f.order_no AS local_order_no, f.amount_cents AS local_amount, i.instance_no, i.status AS flow_status
FROM jdy2_billing.orders o
LEFT JOIN jdy2_partner.pf_payments f ON BINARY f.pay_no = BINARY o.ext_idem_key
LEFT JOIN jdy2_partner.pf_instances i ON i.id = f.instance_id
WHERE o.status = 'PAID' AND o.ref_type = 'partner_flow_payment'
  AND (f.id IS NULL OR f.status <> 'PAID' OR f.company_id <> o.company_id OR f.amount_cents <> o.payable_cents)
ORDER BY o.paid_at;

SELECT '5 流程没通过但钱还没退完' AS section;
SELECT f.pay_no, f.order_no, f.company_id, f.paid_cents, f.paid_at, f.refund_policy, f.refund_status, i.instance_no, i.status AS flow_status
FROM jdy2_partner.pf_payments f JOIN jdy2_partner.pf_instances i ON i.id = f.instance_id
WHERE f.status = 'PAID' AND f.source = 'flow' AND i.status IN ('rejected', 'withdrawn', 'terminated', 'expired', 'discarded')
  AND (f.refund_status IS NULL OR f.refund_status IN ('MANUAL_REQUIRED', 'REFUNDING'))
ORDER BY f.paid_at;

SELECT '6 没有单号的本地单（还没付款的隐患）' AS section;
SELECT 'fee' AS kind, p.request_no, p.company_id, p.amount_cents, p.status AS local_status, p.created_at, o.order_no AS billing_order_no, o.status AS billing_status
FROM jdy2_partner.pt_billing_orders p LEFT JOIN jdy2_billing.orders o ON BINARY o.ext_idem_key = BINARY p.request_no
WHERE p.order_no IS NULL
UNION ALL
SELECT 'flow', f.pay_no, f.company_id, f.amount_cents, f.status, f.created_at, o.order_no, o.status
FROM jdy2_partner.pf_payments f LEFT JOIN jdy2_billing.orders o ON BINARY o.ext_idem_key = BINARY f.pay_no
WHERE f.order_no IS NULL;

SELECT '7 本地已关、billing 还能付' AS section;
SELECT o.order_no, o.ext_idem_key AS local_no, o.company_id, o.payable_cents, o.created_at, o.expires_at
FROM jdy2_billing.orders o
LEFT JOIN jdy2_partner.pt_billing_orders p ON BINARY p.request_no = BINARY o.ext_idem_key
LEFT JOIN jdy2_partner.pf_payments f ON BINARY f.pay_no = BINARY o.ext_idem_key
WHERE o.status = 'PENDING' AND o.type IN ('PARTNER_FEE', 'WALLET_TOPUP') AND (p.status = 'CLOSED' OR f.status = 'CLOSED');

SELECT '8 付款通知发送失败、已不再重试的' AS section;
SELECT c.order_no, c.event_key, c.attempts, c.last_error, c.created_at, o.status AS billing_status
FROM jdy2_billing.partner_callbacks c LEFT JOIN jdy2_billing.orders o ON o.order_no = c.order_no
WHERE c.status = 'DEAD' ORDER BY c.id;

SELECT '9 申请已撤回 / 驳回、升级已撤销，但收到的钱没从订单退满' AS section;
-- 保证金、预存款那部分走钱包退回，不计在 refunded 里：lines 里有 DEPOSIT / PREPAID 的要再对一下钱包流水
SELECT p.order_no, p.request_no, p.company_id, p.ref_type, p.ref_id, p.amount_cents AS paid,
       (SELECT COALESCE(SUM(r.amount_cents), 0) FROM jdy2_billing.partner_refunds r WHERE BINARY r.order_no = BINARY p.order_no) AS refunded,
       p.paid_at, m.status AS membership_status, c.status AS change_status, p.`lines`
FROM jdy2_partner.pt_billing_orders p
LEFT JOIN jdy2_partner.pt_memberships m ON p.ref_type = 'PT_MEMBERSHIP' AND p.sub_type = 'NEW' AND m.id = CAST(p.ref_id AS UNSIGNED)
LEFT JOIN jdy2_partner.pt_plan_changes c ON p.ref_type = 'PT_PLAN_CHANGE' AND c.id = CAST(p.ref_id AS UNSIGNED)
WHERE p.status = 'PAID' AND (m.status IN ('REJECTED', 'WITHDRAWN') OR c.status = 'CANCELLED')
HAVING refunded < paid
ORDER BY p.paid_at;

COMMIT;
