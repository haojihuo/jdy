<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 导出 / 安装过程中的问题清单（lint 报告的格式，和 kit Linter 一致：level / code / msg / ref，外加 path）。
 * level=error 的项挡住上架（G1），warning 进人审。
 */
final class Report
{
    /** @var list<array{level: string, code: string, msg: string, ref: ?string, path: ?string}> */
    public array $items = [];

    public function add(string $level, string $code, string $msg, ?string $ref = null, ?string $path = null): void
    {
        foreach ($this->items as $i) {
            if ($i['code'] === $code && $i['ref'] === $ref && $i['path'] === $path && $i['msg'] === $msg) {
                return;
            }
        }
        $this->items[] = ['level' => $level, 'code' => $code, 'msg' => $msg, 'ref' => $ref, 'path' => $path];
    }

    public function error(string $code, string $msg, ?string $ref = null, ?string $path = null): void
    {
        $this->add('error', $code, $msg, $ref, $path);
    }

    public function warn(string $code, string $msg, ?string $ref = null, ?string $path = null): void
    {
        $this->add('warning', $code, $msg, $ref, $path);
    }

    public function hasErrors(): bool
    {
        foreach ($this->items as $i) {
            if ($i['level'] === 'error') {
                return true;
            }
        }

        return false;
    }

    /** @return list<array<string, mixed>> */
    public function ofCode(string $code): array
    {
        return array_values(array_filter($this->items, static fn (array $i): bool => $i['code'] === $code));
    }

    /** @return list<array<string, mixed>> */
    public function toArray(): array
    {
        return $this->items;
    }
}
