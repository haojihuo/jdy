<?php

/*
 * 扩展中心（原「AI 小工具」）第一期开关，契约 product/76 第 1 节。
 * 总开关关着 = 名字、页面、发布、搭系统自动挂都和以前一样。
 */
$on = static fn (string $key, bool $default): bool => filter_var(env($key, $default), FILTER_VALIDATE_BOOL);
$center = $on('EXT_CENTER_ENABLED', false);

return [
    'enabled' => $center,
    'chat' => $center && $on('EXT_CHAT_ENABLED', true),
    'mobile' => $center && $on('EXT_MOBILE_ENABLED', true),
];
