<?php

namespace Tests\Unit;

use App\Infrastructure\Pdf\GotenbergClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GotenbergClientTest extends TestCase
{
    public function test_it_posts_html_as_a_file_and_returns_pdf_bytes(): void
    {
        config(['services.gotenberg.url' => 'http://gotenberg.test']);
        Http::fake([
            'http://gotenberg.test/forms/chromium/convert/html' => Http::response('%PDF-1.7 test', 200),
        ]);

        $pdf = app(GotenbergClient::class)->convertHtml('<html><body>测试</body></html>', 45);

        $this->assertSame('%PDF-1.7 test', $pdf);
        Http::assertSent(function (Request $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'http://gotenberg.test/forms/chromium/convert/html'
                && str_contains($request->body(), 'name="files"')
                && str_contains($request->body(), 'index.html')
                && str_contains($request->body(), '<html><body>测试</body></html>');
        });
    }

    public function test_it_returns_null_when_gotenberg_returns_an_error(): void
    {
        config(['services.gotenberg.url' => 'http://gotenberg.test']);
        Http::fake([
            'http://gotenberg.test/forms/chromium/convert/html' => Http::response('', 503),
        ]);

        $pdf = app(GotenbergClient::class)->convertHtml('<html><body>test</body></html>');

        $this->assertNull($pdf);
    }
}
