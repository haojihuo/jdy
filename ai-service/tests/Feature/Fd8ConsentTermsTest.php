<?php

namespace Tests\Feature;

use Tests\TestCase;

/** FD8 E05 P1-1：授权面板的服务商名单与服务说明按隐患识别服务的实际协议写，不能自相矛盾 */
class Fd8ConsentTermsTest extends TestCase
{
    private function loadWith(string $url): array
    {
        $old = [$_SERVER['HAZARD_API_URL'] ?? null, $_ENV['HAZARD_API_URL'] ?? null];
        $_SERVER['HAZARD_API_URL'] = $_ENV['HAZARD_API_URL'] = $url;
        try {
            return require base_path('config/tools.php');
        } finally {
            if ($old[0] === null) {
                unset($_SERVER['HAZARD_API_URL']);
            } else {
                $_SERVER['HAZARD_API_URL'] = $old[0];
            }
            if ($old[1] === null) {
                unset($_ENV['HAZARD_API_URL']);
            } else {
                $_ENV['HAZARD_API_URL'] = $old[1];
            }
        }
    }

    public function test_plain_http_is_stated_consistently(): void
    {
        $c = $this->loadWith('http://10.0.0.9:8000')['consent'];
        $this->assertStringContainsString('HTTP 明文', $c['providers']['hazard-api']);
        $this->assertStringContainsString('隐患识别服务目前走 HTTP 明文', $c['terms'][0]);
        $this->assertStringNotContainsString('以 HTTPS 送到所选服务商', $c['terms'][0]);
    }

    public function test_https_keeps_plain_wording(): void
    {
        $c = $this->loadWith('https://hazard.example.com')['consent'];
        $this->assertStringNotContainsString('明文', $c['providers']['hazard-api']);
        $this->assertStringContainsString('以 HTTPS 送到所选服务商', $c['terms'][0]);
    }
}
