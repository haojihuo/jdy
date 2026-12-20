<?php
// 把服务端清理后的结果交给真浏览器再走一遍：php php-out.php <forms-service 目录> <cases.json> <输出>
require $argv[1].'/app/Support/RichHtmlSanitizer.php';
$c = json_decode(file_get_contents($argv[2]), true);
$c['attacks'] = array_map(\App\Support\RichHtmlSanitizer::clean(...), $c['attacks']);
file_put_contents($argv[3], json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
