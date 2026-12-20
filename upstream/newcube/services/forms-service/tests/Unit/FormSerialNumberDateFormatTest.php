<?php

namespace Tests\Unit;

use App\Domain\Forms\FormSerialNumberGenerator;
use App\Services\Tenant\AppObjectNames;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class FormSerialNumberDateFormatTest extends TestCase
{
    private FormSerialNumberGenerator $generator;

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->generator = new FormSerialNumberGenerator(new AppObjectNames);
        $this->now = new DateTimeImmutable('2026-10-13 07:48:22');
    }

    public function test_formats_supported_tokens(): void
    {
        $this->assertSame('20261013', $this->generator->formatDatePattern('yyyyMMdd', $this->now));
        $this->assertSame('26-10-13 07:48:22', $this->generator->formatDatePattern('yy-MM-dd HH:mm:ss', $this->now));
    }

    public function test_keeps_non_token_characters_literal(): void
    {
        $this->assertSame('2026年10月13日', $this->generator->formatDatePattern('yyyy年MM月dd日', $this->now));
        $this->assertSame('2026T10Q', $this->generator->formatDatePattern('yyyyTMMQ', $this->now));
        $this->assertSame('2026M13', $this->generator->formatDatePattern('yyyyMdd', $this->now));
    }

    public function test_falls_back_to_default_when_pattern_has_no_token(): void
    {
        $this->assertSame('20261013', $this->generator->formatDatePattern('abcd', $this->now));
        $this->assertSame('20261013', $this->generator->formatDatePattern('', $this->now));
    }
}
