<?php if (strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') === '/up') { require dirname(__DIR__) . '/configs/jdy2_up.php'; exit; } // jdy2-audit: XQ up

require(__DIR__ . '/../vendor/ybluesky/h2o/h2o.php');
(new H2O\web\Application(include(dirname(__DIR__).'/configs/web.php')))->run();
?>