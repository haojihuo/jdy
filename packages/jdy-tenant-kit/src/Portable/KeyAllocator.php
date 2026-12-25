<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 业务键分配（M3 §3.1 第 1 步）：栏目名转拼音 / 英文 slug，冲突加序号；
 * **已上架过的商品沿用上一版 keys.json 的键，业务键发布后永不改**（升级三方合并、ins_objects 都按业务键对齐）。
 *
 * 也给「再导出」用：安装后 installedKeys（业务键 → 目标企业逻辑键）倒过来当 previous 传进来，
 * 再导出的键与原包一致，G5 回环才能逐对象比哈希。
 */
final class KeyAllocator
{
    /** @var array<string, string> 源逻辑键 → 业务键 */
    private array $byLogical = [];

    /** @var array<string, true> 已占用的业务键 */
    private array $taken = [];

    private bool $ownById = false;

    /**
     * @param  array<string, string>  $previous  业务键 → 源逻辑键（上一版 keys.json；或安装后的 installedKeys）
     */
    public function __construct(array $previous = [])
    {
        foreach ($previous as $biz => $logical) {
            $this->byLogical[(string) $logical] = (string) $biz;
            $this->taken[(string) $biz] = true;
        }
    }

    /**
     * 没有映射的对象（升级时：客户自己建的）按真实编号发键，不按名字：每次升级都是同一个键，改名也不变。
     * slug 里不会有「-」，所以和应用现在、以后的任何键都撞不上。
     */
    public function ownById(): void
    {
        $this->ownById = true;
    }

    /** 已有映射（沿用）或 null */
    public function known(string $logicalKey): ?string
    {
        return $this->byLogical[$logicalKey] ?? null;
    }

    /**
     * 给一个源对象发业务键。$prefix 如 col、print:hazard、df；$name 用来生成 slug。
     * 固定键（sys、col:target）用 fixed()。
     */
    public function assign(string $logicalKey, string $prefix, string $name): string
    {
        if (isset($this->byLogical[$logicalKey])) {
            return $this->byLogical[$logicalKey];
        }
        $sep = str_contains($prefix, ':') ? '/' : ':';
        $base = $prefix.$sep.($this->ownById ? 'own-'.substr((string) strrchr(strtr($logicalKey, '/', ':'), ':'), 1) : self::slug($name));
        $key = $base;
        for ($i = 2; isset($this->taken[$key]); $i++) {
            $key = $base.'_'.$i;
        }

        return $this->fixed($logicalKey, $key);
    }

    /** 绑定一个确定的业务键（sys、派生键 form:x / flow:x / page:x / publish:x、锚点 col:target） */
    public function fixed(string $logicalKey, string $bizKey): string
    {
        $this->byLogical[$logicalKey] = $bizKey;
        $this->taken[$bizKey] = true;

        return $bizKey;
    }

    public function isTaken(string $bizKey): bool
    {
        return isset($this->taken[$bizKey]);
    }

    /** @return array<string, string> 业务键 → 源逻辑键（写 keys.json） */
    public function keys(): array
    {
        $out = array_flip($this->byLogical);
        ksort($out, SORT_STRING);

        return $out;
    }

    /** @return array<string, string> 源逻辑键 → 业务键 */
    public function map(): array
    {
        return $this->byLogical;
    }

    /**
     * 名称 → slug：有 intl 时汉字转拼音（Han-Latin），否则退回名称哈希；只留 [a-z0-9_]，以字母开头，最长 32。
     * 同一名称在同一台机器上结果稳定；跨机器的稳定性靠 keys.json 沿用，不靠它。
     */
    public static function slug(string $name): string
    {
        $s = trim($name);
        if ($s !== '' && class_exists(\Transliterator::class)) {
            $t = \Transliterator::create('Han-Latin; Latin-ASCII; Lower()');
            if ($t !== null) {
                $r = $t->transliterate($s);
                if (is_string($r)) {
                    $s = $r;
                }
            }
        }
        $s = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '_', $s));
        $s = trim($s, '_');
        if ($s === '' || ! preg_match('/^[a-z]/', $s)) {
            $s = 'k'.($s === '' ? substr(hash('sha256', $name), 0, 8) : '_'.$s);
        }
        if (strlen($s) > 32) {
            $s = rtrim(substr($s, 0, 32), '_');
        }

        return $s;
    }
}
