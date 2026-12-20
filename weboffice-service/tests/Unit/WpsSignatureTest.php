<?php

namespace Tests\Unit;

use App\WebOffice\LinkSigner;
use App\WebOffice\WpsSignature;
use PHPUnit\Framework\TestCase;

class WpsSignatureTest extends TestCase
{
    /** 官方转换服务文档里的样例：空 Body、application/json、固定 Date */
    public function test_matches_official_sample_vector(): void
    {
        // 文档样例：Content-Md5 d41d8cd98f00b204e9800998ecf8427e（空串 md5），
        // Authorization = WPS-2:APPID:sha1(AppSecret + Content-Md5 + Content-Type + Date)
        $signer = new WpsSignature('APPID', 'SECRET');
        $date = 'Wed, 23 Jan 2013 06:43:08 GMT';
        $md5 = 'd41d8cd98f00b204e9800998ecf8427e';
        $expected = 'WPS-2:APPID:'.sha1('SECRET'.$md5.'application/json'.$date);

        $this->assertSame($expected, $signer->sign($md5, 'application/json', $date));
    }

    /** 社区帖子里的真实回调：GET、无 Body、Content-Md5 = md5(URI)、Content-Type 为空串 */
    public function test_verifies_get_request_with_uri_md5_and_empty_content_type(): void
    {
        $secret = 'fpbrRSTSSfrGKnyXaBxzWHeVlmgNolXF';
        $appId = 'EX20230209CROQGQ';
        $uri = '/api/sandbox/v3/3rd/files/ZWYIRUCDXBFGVLOOYVWGX3QO5AC6XQ5AZEKWK6I2PHKDYVA';
        $date = 'Fri, 10 Feb 2023 13:14:51 CST';
        $md5 = md5($uri);
        $auth = 'WPS-2:'.$appId.':'.sha1($secret.$md5.''.$date);

        $signer = new WpsSignature($appId, $secret);
        $this->assertNull($signer->verify($auth, $md5, '', $date, '', $uri, $uri));
        // 没带 Content-Md5 头也能算出来
        $this->assertNull($signer->verify($auth, '', '', $date, '', $uri, $uri.'?x=1'));
        // 用 application/json 算就通不过（社区帖子里的坑）
        $wrong = 'WPS-2:'.$appId.':'.sha1($secret.$md5.'application/json'.$date);
        $this->assertSame('signature_mismatch', $signer->verify($wrong, $md5, '', $date, '', $uri, $uri));
    }

    public function test_post_body_md5_and_failure_reasons(): void
    {
        $signer = new WpsSignature('A1', 's3');
        $body = '{"name":"a.docx","size":10}';
        $date = gmdate('D, d M Y H:i:s').' GMT';
        $md5 = md5($body);
        $auth = $signer->sign($md5, 'application/json', $date);

        $this->assertNull($signer->verify($auth, $md5, 'application/json', $date, $body, '/v3/3rd/files/x/upload/address', '/v3/3rd/files/x/upload/address'));
        $this->assertSame('content_md5_mismatch', $signer->verify($auth, md5('other'), 'application/json', $date, $body, '/p', '/p'));
        $this->assertSame('app_id_mismatch', $signer->verify('WPS-2:B2:'.str_repeat('a', 40), $md5, 'application/json', $date, $body, '/p', '/p'));
        $this->assertSame('authorization_malformed', $signer->verify('Bearer x', $md5, 'application/json', $date, $body, '/p', '/p'));
        $this->assertSame('app_not_configured', (new WpsSignature('', ''))->verify($auth, $md5, 'application/json', $date, $body, '/p', '/p'));
    }

    public function test_date_freshness(): void
    {
        $now = 1_700_000_000;
        $this->assertTrue(WpsSignature::dateFresh(gmdate('D, d M Y H:i:s', $now - 100).' GMT', 900, $now));
        $this->assertFalse(WpsSignature::dateFresh(gmdate('D, d M Y H:i:s', $now - 1000).' GMT', 900, $now));
        $this->assertFalse(WpsSignature::dateFresh('not a date', 900, $now));
        $this->assertTrue(WpsSignature::dateFresh('not a date', 0, $now), 'skew 0 = 不校验');

        // WPS 线上发的是 `… CST`（中国标准时间 UTC+8），不能按美国中部时间解析
        $cst = gmdate('D, d M Y H:i:s', $now + 8 * 3600).' CST';
        $this->assertSame($now, WpsSignature::parseDate($cst));
        $this->assertTrue(WpsSignature::dateFresh($cst, 900, $now));
        $this->assertSame($now, WpsSignature::parseDate(gmdate('D, d M Y H:i:s', $now).' GMT'));
    }

    public function test_link_signer_roundtrip(): void
    {
        $links = new LinkSigner('k');
        $url = $links->url('http://h/wps', '/files/f1/content', 2_000_000_000, ['v' => 3]);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        $this->assertSame('http://h/wps/files/f1/content', strtok($url, '?'));
        $this->assertTrue($links->verify('/files/f1/content', (int) $q['exp'], ['v' => 3], $q['sig'], 1_900_000_000));
        $this->assertFalse($links->verify('/files/f1/content', (int) $q['exp'], ['v' => 4], $q['sig'], 1_900_000_000), '参数改了就不认');
        $this->assertFalse($links->verify('/files/f1/content', (int) $q['exp'], ['v' => 3], $q['sig'], 2_100_000_000), '过期不认');
    }
}
