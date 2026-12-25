<?php

namespace Tests\Feature\SiteTemplate;

use App\Site\Catalog\ThemeRegistry;
use App\SiteTemplate\TemplateCatalog;
use Tests\TestCase;

/** 封面截图：缺了、过期了、太大了都不通过；上线后列表给得出地址 */
class TemplateCoverTest extends TestCase
{
    public function test_covers_are_present_and_up_to_date(): void
    {
        $this->assertSame([], app(TemplateCatalog::class)->coverProblems(), '改过模板要重拍封面（见 74-模板制作说明）');
    }

    public function test_changing_a_template_makes_its_cover_stale(): void
    {
        $dir = sys_get_temp_dir().'/jdy2-tpl-'.bin2hex(random_bytes(4));
        exec('mkdir -p '.escapeshellarg($dir).' && cp -r '.escapeshellarg(resource_path('themes')).'/. '.escapeshellarg($dir));
        try {
            app(ThemeRegistry::class)->usePaths([$dir]);
            $c = app(TemplateCatalog::class);
            $a = $c->fingerprint('steel-ridge');
            $old = $c->fingerprint('steady-blue');
            file_put_contents($dir.'/steel-ridge/style.css', "\n/* x */", FILE_APPEND);
            $this->assertNotSame($a, $c->fingerprint('steel-ridge'));
            $this->assertSame($old, $c->fingerprint('steady-blue'));
            is_dir($dir.'/steel-ridge/cover') || mkdir($dir.'/steel-ridge/cover');
            file_put_contents($dir.'/steel-ridge/cover/other.webp', 'x');
            $b = $c->fingerprint('steel-ridge');
            file_put_contents($dir.'/_kit/kit.css', "\n/* x */", FILE_APPEND);
            $this->assertNotSame($b, $c->fingerprint('steel-ridge'));
            $this->assertStringContainsString('steel-ridge', implode("\n", $c->coverProblems()));
        } finally {
            exec('rm -rf '.escapeshellarg($dir));
        }
    }

    public function test_publishing_covers_gives_hashed_urls(): void
    {
        $this->fakePlatform();
        $url = fn () => $this->getJson('/api/v1/website/templates', $this->gatewayHeaders())->json('data.items.0.cover.pc');
        $this->assertNull($url());
        $this->artisan('site:template-covers')->assertSuccessful();
        $this->assertMatchesRegularExpression('#^/site-library/[a-z0-9][a-z0-9-]*\.[a-f0-9]+\.webp$#', (string) $url());
        $this->assertFileExists($this->publishRoot.'/_library/'.basename((string) $url()));
        $this->artisan('site:template-covers')->expectsOutputToContain('新增 0 张')->assertSuccessful();
    }
}
