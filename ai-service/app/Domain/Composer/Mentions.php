<?php

namespace App\Domain\Composer;

use App\Billing\UsageContext;
use App\Models\AiGenMention;
use App\Models\AiGenSession;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 会话里艾特过的人：核实、登记、查回来。
 *
 * 线上格式：文字里照常写「@张三」，旁边带 mentions: [{user_id, iam_user_id, label, at, len}]。
 * at / len 按字符（不是字节）数，从 @ 开始。
 */
final class Mentions
{
    public const MAX = 20;

    /** within() 明确指定的会话，优先于上下文 */
    private static ?int $within = null;

    public function __construct(private readonly PeopleDirectory $people) {}

    /**
     * 核实客户端报上来的艾特。任何一条对不上就整条不收：宁可让用户重选，不能指到别人头上。
     *
     * @param  list<array<string, mixed>>  $raw
     * @return list<array{user_id: int, iam_user_id: int, name: string, label: string, at: int, len: int}>
     */
    public function verify(int $companyId, int $viewerId, string $text, array $raw): array
    {
        if (count($raw) > self::MAX) {
            throw new MentionRejected('MENTION_TOO_MANY', '一条消息最多艾特 '.self::MAX.' 次。');
        }
        $people = [];
        $out = [];
        foreach ($raw as $m) {
            $userId = (int) ($m['user_id'] ?? 0);
            $iam = (int) ($m['iam_user_id'] ?? 0);
            $label = (string) ($m['label'] ?? '');
            $at = (int) ($m['at'] ?? -1);
            $len = mb_strlen($label) + 1;
            if ($label === '' || $at < 0 || mb_substr($text, $at, $len) !== '@'.$label) {
                throw new MentionRejected('MENTION_MISPLACED', '艾特的人和文字对不上，请删掉后重新选一次。');
            }
            $key = $userId.':'.$iam;
            if (! array_key_exists($key, $people)) {
                $people[$key] = $this->people->verify($companyId, $viewerId, $userId, $iam);
            }
            $p = $people[$key];
            if ($p === null || ! in_array($label, PeopleDirectory::labels($p), true)) {
                // 名字对不上（刚改名）和人不在都让用户重选；不说是哪一种，也不透露别的企业有没有这个人
                throw new MentionRejected('MENTION_INVALID', '「'.PeopleDirectory::clean($label).'」现在选不了（可能已离职、停用或改了名字），请重新 @ 一次。');
            }
            $out[] = ['user_id' => $userId, 'iam_user_id' => $iam, 'name' => $p['name'], 'label' => $label, 'at' => $at, 'len' => $len];
        }

        return $out;
    }

    /**
     * 登记到会话。同一个人编号不变；换了写法（后来有了同名的人才带部门）就把旧写法也留着，前面的消息照样认得。
     *
     * @param  list<array{user_id: int, iam_user_id: int, name: string, label: string, at: int, len: int}>  $mentions
     * @return list<array{0: AiGenMention, 1: array}>
     */
    public function register(int $companyId, int $sessionId, array $mentions): array
    {
        if ($mentions === []) {
            return [];
        }

        return DB::transaction(static function () use ($companyId, $sessionId, $mentions): array {
            // 锁会话行，两个窗口同时发不会给出两个 M3
            AiGenSession::query()->whereKey($sessionId)->lockForUpdate()->value('id');
            $rows = AiGenMention::query()->where('session_id', $sessionId)->get();
            $out = [];
            foreach ($mentions as $m) {
                if ($rows->contains(static fn (AiGenMention $r): bool => in_array($m['label'], $r->spellings(), true) && $r->user_id !== $m['user_id'])) {
                    throw new MentionRejected('MENTION_LABEL_TAKEN', '这段对话里已经有另一位「'.$m['label'].'」，请重新 @ 一次，从列表里按部门选。');
                }
                $row = $rows->firstWhere('user_id', $m['user_id']);
                if ($row === null) {
                    $row = AiGenMention::query()->create([
                        'company_id' => $companyId, 'session_id' => $sessionId, 'token' => 'M'.($rows->count() + 1),
                        'user_id' => $m['user_id'], 'iam_user_id' => $m['iam_user_id'], 'name' => $m['name'], 'label' => $m['label'],
                    ]);
                    $rows->push($row);
                } elseif ($row->label !== $m['label'] || $row->name !== $m['name'] || $row->iam_user_id !== $m['iam_user_id']) {
                    $row->update(['aliases' => array_values(array_diff($row->spellings(), [$m['label']])), 'label' => $m['label'], 'name' => $m['name'], 'iam_user_id' => $m['iam_user_id']]);
                }
                $out[] = [$row, $m];
            }

            return $out;
        });
    }

    /** @param list<array{0: AiGenMention, 1: array}> $registered */
    public function link(int $sessionId, ?int $messageId, array $registered): void
    {
        if ($registered === [] || ($messageId !== null && DB::table('ai_gen_message_mentions')->where('message_id', $messageId)->exists())) {
            return;
        }
        DB::table('ai_gen_message_mentions')->insert(array_map(static fn (array $r): array => [
            'session_id' => $sessionId, 'message_id' => $messageId, 'mention_id' => $r[0]->id, 'user_id' => $r[1]['user_id'],
            'name' => $r[1]['name'], 'at' => $r[1]['at'], 'len' => $r[1]['len'], 'created_at' => now(),
        ], $registered));
    }

    /** @return Collection<int, AiGenMention> */
    public static function of(?int $sessionId): Collection
    {
        if ($sessionId === null || $sessionId <= 0) {
            return new Collection;
        }
        try {
            return AiGenMention::query()->where('session_id', $sessionId)->orderBy('id')->get();
        } catch (Throwable) {
            return new Collection; // 表还没建（先上代码后迁移、只测导入引擎的用例）：当作没有艾特
        }
    }

    /**
     * 写法 → 人，长的在前：先认「张三·生产部」再认「张三」。
     *
     * @param  iterable<AiGenMention>  $known
     * @return array<string, AiGenMention>
     */
    public static function spelled(iterable $known): array
    {
        $out = [];
        foreach ($known as $m) {
            foreach ($m->spellings() as $s) {
                $out[$s] = $m;
            }
        }
        uksort($out, static fn ($a, $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a));

        return $out;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function within(int $sessionId, callable $fn): mixed
    {
        [$before, self::$within] = [self::$within, $sessionId];
        try {
            return $fn();
        } finally {
            self::$within = $before;
        }
    }

    /** 现在在替哪个会话干活：后台任务看记账上下文，HTTP 请求看路由 */
    public static function currentSession(): ?int
    {
        if (self::$within !== null) {
            return self::$within;
        }
        $ctx = UsageContext::current();
        if ($ctx->refType() === 'gen_session' && $ctx->refId() !== null) {
            return $ctx->refId();
        }
        $raw = app()->bound('request') ? request()->route('session') : null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * 这段话里出现了哪几位（按出现先后）。
     *
     * @param  Collection<int, AiGenMention>  $known
     * @return list<AiGenMention>
     */
    public static function in(string $text, Collection $known): array
    {
        $hits = [];
        foreach (self::spelled($known) as $spelling => $m) {
            $needle = '@'.$spelling;
            while (($pos = strpos($text, $needle)) !== false) {
                $hits[$pos] = $m;
                $text = substr_replace($text, str_repeat("\0", strlen($needle)), $pos, strlen($needle));
            }
        }
        ksort($hits);

        return array_values($hits);
    }
}
