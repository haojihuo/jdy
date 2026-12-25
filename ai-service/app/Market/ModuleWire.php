<?php

namespace App\Market;

use App\Models\AiTool;
use App\Tools\Runtime\ToolException;

/**
 * 应用功能拆开卖：和别的服务约好的地址、字段名、状态名，以及给人看的三句话，全部集中在这里。
 * 对方改名只改这一个文件（判断本身在 ModuleGate）。
 *
 * 工具上的标记放在 listing.market.module，由市场的同步程序写，分三种：
 *   {key, name, rev}   归某个功能管 → 要查这家企业买了没有
 *   {none: true, rev}  确认和功能划分无关 → 不查
 *   没有标记           还不知道归谁 → 这套应用有功能划分时不能当「不用查」
 * rev 是打标记时那份功能划分的版本，和 tool-license 现在回的 split_rev（同步没完成时还有 split_revs）都对不上，就等于没有标记。
 */
final class ModuleWire
{
    // ---- market 的 tool-license 回答里：有功能划分、且这家企业的开关开着，才有这个字段 ----
    public const SPLIT_REV = 'split_rev';

    /** 改了划分、标记还没同步完时才有：这段时间里都算数的版本，第一个就是 split_rev */
    public const SPLIT_REVS = 'split_revs';

    private const SPLIT_REVS_MAX = 7;

    // ---- company-service 的锁定清单 ----
    public const LOCKS_PATH = '/api/v1/internal/jdy2/module-locks';

    private const ITEMS = 'items';

    private const KIND = 'kind';

    private const KIND_TOOL = 'tool';

    private const OBJECT_ID = 'object_id';

    private const STATE = 'state';

    public const LOCKED = 'LOCKED';

    public const READONLY = 'READONLY';

    /** 清单里没有这个工具：可以用。只在本服务里用，不是对方的状态 */
    public const OPEN = 'OPEN';

    // ---- 写标记的内部口收的字段 ----
    private const IN_KEY = 'module_key';

    private const IN_NAME = 'module_name';

    private const IN_REV = 'rev';

    /** suspend、resume 带的原因，见 byModule */
    public const IN_REASON = 'reason';

    private const REASON_MODULE = 'module';

    // ---- 错误码 ----
    public const CODE_LOCKED = 'MODULE_LOCKED';

    public const CODE_READONLY = 'MODULE_READONLY';

    public const CODE_UNKNOWN = 'MODULE_CHECK_FAILED';

    /**
     * 停用、启用是不是因为功能没买 / 买了：正好是 module，或者 module:<功能>（后面空着、被截断都认）。
     * 是，才用新规矩（再停要停得住、企业自己停过的不替他打开）；license、没带、认不得、不是文字的都按老规矩。
     */
    public static function byModule(mixed $reason): bool
    {
        return is_string($reason) && ($reason === self::REASON_MODULE || str_starts_with($reason, self::REASON_MODULE.':'));
    }

    /** @param  string|null  $state  LOCKED / READONLY；null = 查不到 */
    public static function refuse(?string $state): ToolException
    {
        return match ($state) {
            self::LOCKED => new ToolException('这个功能还没有开通', self::CODE_LOCKED, 403, ours: true),
            self::READONLY => new ToolException('这个功能已到期，只能查看和导出', self::CODE_READONLY, 403, ours: true),
            default => new ToolException('暂时查不到这个功能有没有开通，请稍后再试', self::CODE_UNKNOWN, 503, true, ours: true),
        };
    }

    public static function refused(ToolException $e): bool
    {
        return in_array($e->errorCode, [self::CODE_LOCKED, self::CODE_READONLY, self::CODE_UNKNOWN], true);
    }

    /**
     * tool-license 回答里的划分版本：没有这个字段是 null；有但不像样的给空串，和谁都对不上（按查不到处理，不能当成没有划分）。
     *
     * @param  array<string, mixed>  $data
     */
    public static function splitRev(array $data): ?string
    {
        $v = $data[self::SPLIT_REV] ?? null;

        return $v === null ? null : (is_string($v) || is_int($v) ? trim((string) $v) : '');
    }

    /**
     * 同时算数的几个划分版本。没有这个字段、或者有一处不像样，整个不认，返回 null（只认 split_rev）。
     *
     * @param  array<string, mixed>  $data
     * @return list<string>|null
     */
    public static function splitRevs(array $data): ?array
    {
        $revs = $data[self::SPLIT_REVS] ?? null;
        if (! is_array($revs) || ! array_is_list($revs) || $revs === [] || count($revs) > self::SPLIT_REVS_MAX) {
            return null;
        }
        foreach ($revs as $i => $rev) {
            if (! is_string($rev) || trim($rev) === '') {
                return null;
            }
            $revs[$i] = trim($rev);
        }

        return $revs[0] === self::splitRev($data) ? $revs : null;
    }

    /**
     * 标记的版本现在还算不算数。$license 可能来自旧格式的缓存，里面没有 split_revs。
     *
     * @param  array<string, mixed>  $license  ToolLicenseGate 的判定结果
     */
    public static function revCounts(string $rev, array $license): bool
    {
        $revs = $license[self::SPLIT_REVS] ?? null;

        return $rev === ($license[self::SPLIT_REV] ?? null) || (is_array($revs) && in_array($rev, $revs, true));
    }

    /** 清单里这个工具的状态：OPEN / LOCKED / READONLY；格式不对返回 null */
    public static function stateOf(mixed $body, int $toolId): ?string
    {
        $rows = is_array($body) ? ($body[self::ITEMS] ?? null) : null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            return null;
        }
        $state = self::OPEN;
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row[self::KIND] ?? null)) {
                return null;
            }
            if ($row[self::KIND] !== self::KIND_TOOL) {
                continue;
            }
            $id = $row[self::OBJECT_ID] ?? null;
            if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
                return null;
            }
            if ((int) $id !== $toolId) {
                continue;
            }
            $s = $row[self::STATE] ?? null;
            if ($s !== self::LOCKED && $s !== self::READONLY) {
                return null;
            }
            $state = $state === self::LOCKED ? $state : $s; // 同一个工具有两行时取严的
        }

        return $state;
    }

    /**
     * 工具上的标记。没有、或者写得不完整都返回 null。
     *
     * @return array{key: ?string, name: string, rev: string}|null key 为 null = 确认无关
     */
    public static function mark(AiTool $tool): ?array
    {
        $m = MarketToolMeta::get($tool)['module'] ?? null;
        if (! is_array($m) || ! is_string($m['rev'] ?? null) || $m['rev'] === '') {
            return null;
        }
        if (($m['none'] ?? null) === true) {
            return ['key' => null, 'name' => '', 'rev' => $m['rev']];
        }

        return is_string($m['key'] ?? null) && $m['key'] !== '' ? ['key' => $m['key'], 'name' => (string) ($m['name'] ?? ''), 'rev' => $m['rev']] : null;
    }

    public static function owned(AiTool $tool): bool
    {
        return (self::mark($tool)['key'] ?? null) !== null;
    }

    /**
     * 写标记的内部口收到的内容 → 要存的标记；写得不对返回 null。
     * 传原始 JSON 进来：框架会把空串变成 null，而这里 null 的意思是「确认无关」，漏填不能变成确认。
     *
     * @return array<string, mixed>|null
     */
    public static function fromRequest(mixed $in): ?array
    {
        if (! is_array($in) || ! array_key_exists(self::IN_KEY, $in)) {
            return null;
        }
        $rev = $in[self::IN_REV] ?? null;
        $rev = is_int($rev) ? (string) $rev : (is_string($rev) ? trim($rev) : '');
        if ($rev === '' || mb_strlen($rev) > 64) {
            return null;
        }
        if ($in[self::IN_KEY] === null) {
            return ['none' => true, 'rev' => $rev];
        }
        $key = is_string($in[self::IN_KEY]) ? trim($in[self::IN_KEY]) : '';
        $name = is_string($in[self::IN_NAME] ?? null) ? trim($in[self::IN_NAME]) : '';
        if ($key === '' || mb_strlen($key) > 64 || $name === '' || mb_strlen($name) > 100) {
            return null;
        }

        return ['key' => $key, 'name' => $name, 'rev' => $rev];
    }
}
