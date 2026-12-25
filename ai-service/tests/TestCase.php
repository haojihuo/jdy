<?php

namespace Tests;

use App\Tools\Runtime\SafeHttpFetcher;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 用例里的主机名（img.stub、jdy.example.com 之类）都是假的，真去查 DNS 会失败并被当成「无法解析」拒绝。
        // 统一解析到一个公网地址；要测内网 / 解析失败的用例自己再换。
        SafeHttpFetcher::resolveUsing(static fn (string $host): array => ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        SafeHttpFetcher::resolveUsing(null);

        parent::tearDown();
    }
}
