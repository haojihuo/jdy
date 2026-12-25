<?php

/**
 * 企业到期停用（契约 product/67 §8）：停用期间表单推送、定时消息、数据工厂定时都不跑，不补发，任务开关不动。
 * 只看套餐服务权益快照里的 data_hold。问不到用上一次的结果，没有上一次就照常发。
 */
require_once __DIR__ . '/jdy2_billing.php';

/** 停用了返回 true */
function jdy2_company_hold($cid)
{
    $cid = intval($cid);
    if ($cid <= 0) {
        return false;
    }
    $file = jdy2_billing_runtime('hold-' . $cid);
    $ent = jdy2_billing_entitlements($cid);
    if ($ent === null) {
        return is_file($file);
    }
    $on = isset($ent['data_hold']) && is_string($ent['data_hold']) && $ent['data_hold'] !== '';
    if ($on) {
        @file_put_contents($file, $ent['data_hold']);
    } elseif (is_file($file)) {
        @unlink($file);
    }
    return $on;
}
