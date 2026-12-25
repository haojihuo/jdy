<?php

/*
 * jdy2 安全修复 S06-1 / S06-4 / S06-10（overlay 新增文件，框架自动加载为 config('jdy2_files.*')）。
 * 三个独立的开关，值都是 enforce（拦）/ log（只记日志不拦）/ off（不检查，只应急用）：
 *   access  按编号看文件（详情、原文件、临时地址、缩略图）：要能看到引用它的业务数据，或是上传人、企业超管、公开素材
 *   refs    保存数据时，附件地址 / 文件编号必须是本人看得到的，不能把别人的文件塞进自己的单据再读出来
 *   链接本身（过期、伪造）拦不拦由 oss-service 的 OSS_LINK_MODE 定，网关只负责签
 * 删除、恢复、回收站只给上传人和企业超管，审批签名必须是本人上传的签名图：这两条没有开关。
 */

$mode = static function (string $key, string $default): string {
    $v = strtolower(trim((string) env($key, $default)));

    return in_array($v, ['enforce', 'log', 'off'], true) ? $v : $default;
};
$list = static fn (string $key, string $default): array => array_values(array_filter(array_map('trim', explode(',', (string) env($key, $default)))));

return [
    'access' => $mode('JDY2_GW_FILE_ACCESS', 'enforce'),
    'refs' => $mode('JDY2_GW_FILE_REFS', 'log'),

    // 要不要给响应里的附件地址加短期签名。第一步只按编号拦人，不改任何返回内容；打开前 oss 出口、nginx、CDN、官网要先配好（S06-10）
    'sign' => filter_var(env('JDY2_GW_FILE_SIGN', false), FILTER_VALIDATE_BOOL),

    // 地址签名的密钥：和 oss-service 必须一样；不写就用两边都有的 OSS_RAW_TOKEN 推出来
    'link_key' => trim((string) env('JDY2_OSS_LINK_KEY', '')),
    // 地址有效期（秒）。实际有效 ttl ～ ttl×1.25：同一时间段内签出来的地址一样，浏览器才能用缓存
    'link_ttl' => min(86400, max(600, (int) env('JDY2_GW_FILE_LINK_TTL', 14400))),

    // 本来就给所有人看的素材（应用图标、头像、消息封面、商品图）：地址不签、按编号也都能看
    'public_domains' => $list('JDY2_FILE_PUBLIC_DOMAINS', 'system-app,user-avatar,weixin-message-cover,market-product,market-asset'),
];
