<?php

namespace App\Domain\Oss;

class StoragePolicyResolver
{
    public function resolveDriver(?string $bizDomain = null): string
    {
        $driver = (string) config('oss.default_driver', 'local');

        $domainMapping = (array) config('oss.domain_driver_mapping', []);
        if (is_string($bizDomain) && $bizDomain !== '' && isset($domainMapping[$bizDomain])) {
            $driver = (string) $domainMapping[$bizDomain];
        }

        return $driver === 'object' ? 'object' : 'local';
    }

    public function resolveDisk(string $driver): string
    {
        return $driver === 'object'
            ? (string) config('oss.object_disk', 's3')
            : (string) config('oss.local_disk', 'public');
    }
}
