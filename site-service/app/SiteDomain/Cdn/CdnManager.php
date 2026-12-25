<?php

namespace App\SiteDomain\Cdn;

use App\SiteDomain\Services\CdnSettings;

class CdnManager
{
    public const DRIVERS = ['fake' => '模拟（不接真实 CDN）', 'cdn007' => '007CDN'];

    public function __construct(private readonly CdnSettings $settings) {}

    public function driver(?string $name = null): CdnDriver
    {
        $name ??= $this->settings->driver();
        if ($name === 'fake') {
            return new FakeDriver;
        }
        if ($name === 'cdn007') {
            [$id, $secret] = $this->settings->credentials();

            return new Cdn007Driver(new Cdn007Client($id, $secret));
        }
        throw new CdnError('CDN_DRIVER_UNKNOWN', '没有这个 CDN 驱动');
    }
}
