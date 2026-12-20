<?php

// 命令都写成类，放在 app/Console/Commands（Laravel 自动发现）；定时由 /etc/cron.d/jdy2-billing 调（部署脚本 G 包写）：
//   * * * * *    billing:settle          按量结算、释放过期预留 / 并发槽、重试写回上游
//   10 0 * * *   billing:lifecycle       到期、宽限、回落免费、降级生效、到期提醒（北京时间）
//   30 1 * * *   billing:reconcile       对账
//   */5 * * * *  billing:pay-timeout     关超时订单 / 支付单 / 充值单
//   */2 * * * *  billing:pay-sync         在线付款补查、原路退款推进（product/32 C1）
//   * * * * *    billing:market-outbox   补发给 market-service 的订单 / 退款回调、套餐赠品、伙伴事件（billing:settle 也会顺带跑一轮）
//   20 2 * * *   billing:settlement      伙伴结算：明细到期、自动确认、出结算单（按周期日）、欠款升级（product/15 MH6）
//   * * * * *    billing:partner-callbacks 补发给 partner-service 的支付结果回调（billing:settle 也会顺带跑一轮，不加这行也能工作）
//   */5 * * * *  billing:commission run        推广佣金：补计提（查推荐归属）、冷静期满转待出账；上月账单漏出时补出（服务商体系 V2 · N2）
//   0 3 1 * *    billing:commission statements 推广佣金：每月 1 号出上月账单（北京时间；双审入钱包在平台端）
// 部署时：billing:sync-upstream-plans（版本写回 rules-service），billing:migrate-existing（存量企业迁移）
