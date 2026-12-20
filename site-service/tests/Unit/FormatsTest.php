<?php

namespace Tests\Unit;

use App\Site\Config\Formats;
use PHPUnit\Framework\TestCase;

/** S2 报的 bug：httpUrl 正则定界符冲突导致永远 false */
class FormatsTest extends TestCase
{
    public function test_http_urls(): void
    {
        $this->assertTrue(Formats::httpUrl('https://example.com/a?b=1#c'));
        $this->assertTrue(Formats::httpUrl('http://example.com'));
        $this->assertFalse(Formats::httpUrl('javascript:alert(1)'));
        $this->assertFalse(Formats::httpUrl('https://user:pw@example.com/'));
        $this->assertFalse(Formats::httpUrl('//example.com'));
    }

    public function test_links_images_and_site_links(): void
    {
        $this->assertTrue(Formats::link('https://example.com/x'));
        $this->assertTrue(Formats::link('page:about#s1'));
        $this->assertTrue(Formats::link('tel:022-1234'));
        $this->assertFalse(Formats::link('javascript:alert(1)'));
        $this->assertFalse(Formats::link('data:text/html,x'));
        $this->assertTrue(Formats::image('https://cdn.example.com/a.png'));
        $this->assertFalse(Formats::image('http://cdn.example.com/a.png'));
        $this->assertTrue(Formats::image('asset:12'));
        $this->assertTrue(Formats::check('site-link', '/files/a.pdf'));
        $this->assertTrue(Formats::check('site-link', 'asset:3'));
        $this->assertFalse(Formats::check('site-link', '//evil.com'));
        $this->assertFalse(Formats::check('site-link', '/a/../b'));
        $this->assertTrue(Formats::check('media', 'https://v.example.com/a.mp4'));
    }
}
