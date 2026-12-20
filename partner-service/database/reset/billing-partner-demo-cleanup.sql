-- 服务商体系 V2 · N1：billing 库里「旧伙伴体系」演示数据的清理清单（交给总控在部署时人工执行；N1 不改 billing-service、不写线上库）
-- 用法：先只跑 第 1 段（盘点，只读）；确认全部是演示企业的数据后，再在维护窗口跑 第 2 段（事务内）。
-- 2026-12-08 只读盘点结果（jdy2_billing）：PARTNER_FEE / WALLET_TOPUP / PENALTY 订单 0、typed_wallets 0、typed_wallet_ops 0、penalties 0、
--   entitlement_grants 0、pack_instances(PARTNER_GIFT) 0、billing_gifts 0、edition_coupons 0、partner_refunds 0、partner_callbacks 0、带 wallet_code 的 wallet_entries 0；
--   wallet_types 只有 PREPAID / DEPOSIT 两行（status=1）。→ 当前无需清理数据，只需按第 3 段决定是否停用两个钱包类型。
-- 如部署前又产生了演示数据，按下面执行。

-- ============================================================ 第 1 段：盘点（只读）
SELECT type, status, COUNT(*) n, SUM(payable_cents) payable_cents, GROUP_CONCAT(DISTINCT company_id) companies
  FROM orders WHERE type IN ('PARTNER_FEE', 'WALLET_TOPUP', 'PENALTY') GROUP BY type, status;
SELECT wallet_code, COUNT(*) n, SUM(available_cents) available, SUM(gift_cents) gift, SUM(frozen_cents) frozen, GROUP_CONCAT(company_id) companies
  FROM typed_wallets WHERE wallet_code IN ('DEPOSIT', 'PREPAID') GROUP BY wallet_code;
SELECT wallet_code, op, COUNT(*) n, SUM(amount_cents) amount FROM typed_wallet_ops WHERE wallet_code IN ('DEPOSIT', 'PREPAID') GROUP BY wallet_code, op;
SELECT status, COUNT(*) n, SUM(amount_cents) amount FROM penalties GROUP BY status;
SELECT source, COUNT(*) n, GROUP_CONCAT(DISTINCT company_id) companies FROM entitlement_grants WHERE source = 'PARTNER' GROUP BY source;  -- partner GrantsSync::SOURCE
SELECT source, COUNT(*) n FROM pack_instances WHERE source = 'PARTNER_GIFT' GROUP BY source;  -- 入驻礼包的计量包
SELECT (SELECT COUNT(*) FROM billing_gifts) gifts, (SELECT COUNT(*) FROM edition_coupons) coupons,
       (SELECT COUNT(*) FROM partner_refunds) refunds, (SELECT COUNT(*) FROM partner_callbacks) callbacks;
SELECT wallet_code, account, COUNT(*) n, SUM(amount_cents) amount FROM wallet_entries WHERE wallet_code IN ('DEPOSIT', 'PREPAID') GROUP BY wallet_code, account;

-- ============================================================ 第 2 段：清理（仅演示数据；先 mysqldump 备份上述表）
-- 注意：typed_wallets 有余额（available/gift/frozen ≠ 0）或 PAID 的 PARTNER_FEE / WALLET_TOPUP 订单 = 真实资金，
-- 不能直接删：须先经 billing 的退款 / 转现金流程处理（双人审核），处理完再删。下面的语句只在「全部为演示企业、余额已归零」时执行。
-- mysqldump jdy2_billing orders typed_wallets typed_wallet_ops penalties entitlement_grants billing_gifts edition_coupons partner_refunds partner_callbacks wallet_entries > /root/jdy2-billing-partner-demo-<日期>.sql  （chmod 600）
START TRANSACTION;
DELETE FROM partner_callbacks;
DELETE FROM partner_refunds;
DELETE FROM penalties WHERE status IN ('CANCELLED', 'REVERSED', 'EXECUTED', 'FROZEN', 'PENDING');
DELETE FROM typed_wallet_ops WHERE wallet_code IN ('DEPOSIT', 'PREPAID');
DELETE FROM wallet_entries WHERE wallet_code IN ('DEPOSIT', 'PREPAID');
DELETE FROM typed_wallets WHERE wallet_code IN ('DEPOSIT', 'PREPAID') AND available_cents = 0 AND gift_cents = 0 AND frozen_cents = 0;
DELETE FROM entitlement_grants WHERE source = 'PARTNER';
-- 礼包发的计量包 / 版本段（pack_instances、订阅段 source=PARTNER_GIFT）若存在，按企业逐个评估后再处理，这里不自动删
DELETE FROM billing_gifts;
DELETE FROM edition_coupons WHERE status <> 'USED';
UPDATE orders SET status = 'CANCELLED', cancelled_at = NOW() WHERE type IN ('PARTNER_FEE', 'WALLET_TOPUP', 'PENALTY') AND status IN ('PENDING', 'UNPAID');
-- 核对后再 COMMIT；不对就 ROLLBACK
-- COMMIT;

-- ============================================================ 第 3 段（可选）：停用旧钱包类型
-- 伙伴身份免费后 DEPOSIT（保证金）/ PREPAID（预存款）不再使用；N2 的推广收益钱包（PROMO_EARNINGS）不受影响。
-- UPDATE wallet_types SET status = 0, updated_at = NOW() WHERE code IN ('DEPOSIT', 'PREPAID');
