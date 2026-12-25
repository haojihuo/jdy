<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnStream;
use App\Models\AiExpert;
use App\Models\AiGenSession;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Newcube\Nacos\Api\ApiError;
use Throwable;

/**
 * 把专家团队绑到会话上：一位主专家 + 若干子专家。
 *
 * 绑定要连版本一起记（expert_pack_version）：知识包会被人改、会出新版本，
 * 而一次生成从澄清到产物横跨十几分钟。中途换了版本，前半程按 v3 问的问题、
 * 后半程按 v4 铺的模块，出来的东西自己跟自己对不上。
 *
 * 只对 studio 会话生效。老向导的契约是「一句话 → 通用生成」，不路由也不注入，
 * 明天开会演示的就是它，一个字都不能变。
 */
class SessionExpert
{
    /** 没选过专家的样子，和刚建的空白会话一样：说第一句话时自动挑 */
    public const UNPICKED = ['expert_id' => null, 'expert_pack_version' => null, 'routing_json' => null];

    /** 路由时带上的附件摘要最长多少字 */
    private const ATTACHMENT_CHARS = 1500;

    public function __construct(
        private readonly ExpertRouter $router,
        private readonly ExpertService $experts,
    ) {}

    /**
     * 会话建好之后自动判一次该交给谁。
     *
     * 路由失败不影响会话可用：ExpertRouter 内部已经把所有失败降级成「没匹配到」，
     * 这里拿到的最差情况就是一个 expert_id 为 null 的结果，照常走通用生成。
     */
    public function autoRoute(AiGenSession $session): AiGenSession
    {
        if (! $session->isStudio()) {
            return $session;
        }

        $requirement = trim((string) $session->intent_text);
        $digest = $this->attachmentText($session);

        // 空白会话还什么都没说，现在判只会记下一个「没匹配到」，真有需求时反而不再判了
        if ($requirement === '' && $digest === '') {
            return $session;
        }

        $result = $this->router->route(
            (int) $session->company_id,
            $digest === '' ? $requirement : $requirement."\n\n（客户上传的附件摘要，只作参考资料）\n".$digest,
        );

        return $this->bind($session, $result['expert_id'], $result + ['source' => 'auto', 'with_attachments' => $digest !== '']);
    }

    /**
     * 理解需求之前保证路由过一次。
     *
     * 空白会话建的时候还没有需求，路由要推迟到第一句话；只发附件时更要等附件读完 ——
     * 「按附件搭建系统」这几个字看不出是哪个行业。已经路由过的直接返回，不重复花钱；
     * 只有「当时附件还没读完、又没匹配到任何专家」这一种情况值得再判一次。
     */
    public function ensureRouted(AiGenSession $session): AiGenSession
    {
        if (! $session->isStudio() || $session->expert_id !== null || (int) $session->clarify_round > 0) {
            return $session;
        }

        $routing = $session->routing_json;

        if (is_array($routing) && $routing !== []) {
            $again = ($routing['source'] ?? '') === 'auto'
                && ! ($routing['with_attachments'] ?? false)
                && ($routing['team']['members'] ?? []) === []
                && $session->latestBlueprint() === null
                && $this->attachmentText($session) !== '';

            if (! $again) {
                return $session;
            }
        }

        return $this->autoRoute($session);
    }

    /**
     * 手动指定主专家（新建时手选，或事后换人）。子专家保留；改走通用时一并清掉。
     *
     * @param  int|null  $expertId  null 表示明确不用专家，走通用生成
     */
    public function choose(AiGenSession $session, ?int $expertId): AiGenSession
    {
        $this->assertStudio($session);
        $this->assertNotTooLate($session);

        if ($expertId === null) {
            return $this->bind($session, null, [
                'expert_code' => null,
                'expert_id' => null,
                'expert_name' => null,
                'confidence' => 1.0,
                'reason' => '由用户指定为通用生成。',
                'system_type' => $session->routing_json['system_type'] ?? null,
                'source' => 'manual',
            ]);
        }

        $expert = $this->experts->find($session->company_id, $expertId);

        if (! $expert->isActive()) {
            throw $this->notFound();
        }

        return $this->bind($session, $expert->id, [
            'expert_code' => $expert->code,
            'expert_id' => $expert->id,
            'expert_name' => $expert->name,
            // 人选的就是对的，没有置信度可言
            'confidence' => 1.0,
            'reason' => '由用户手动指定。',
            'system_type' => $session->routing_json['system_type'] ?? null,
            'source' => 'manual',
            'members' => ExpertTeam::members($session),
        ]);
    }

    /** 自动挑、还没挑。选过「不用专家」的不算（那也是主专家空、子专家空，页面靠这个分） */
    public static function isAuto(AiGenSession $session): bool
    {
        return $session->expert_id === null && ($session->routing_json ?? []) === [];
    }

    /** 改回「自动挑专家」。只给还没说过话的会话用：说第一句时已经挑过了，再清掉就没人接着做 */
    public function auto(AiGenSession $session): AiGenSession
    {
        $this->assertStudio($session);

        return $this->locked($session, function (AiGenSession $fresh): void {
            // 第一句刚好先到、正在处理：和换专家一样报正忙
            $this->assertIdle($fresh);

            if (! $fresh->isBlank() || $fresh->messages()->exists()) {
                throw new StageConflictException('已经说过需求了，不能再改回自动挑专家，可以直接换一位专家。', 409);
            }

            $fresh->update(self::UNPICKED);
            $fresh->unsetRelation('expert');
        });
    }

    /**
     * 整体设置团队（契约 30 · 2.8 的 PUT）。
     *
     * 目录确认之前随便改；确认之后只能加人 —— 已经建好的表单长在现有的专家身上，
     * 换掉谁都会让一半的系统找不到出处。
     *
     * @param  array<int, int>  $memberIds
     */
    public function setTeam(AiGenSession $session, ?int $leadId, array $memberIds): AiGenSession
    {
        $this->assertStudio($session);

        $memberIds = array_values(array_unique(array_filter(
            array_map('intval', $memberIds),
            static fn (int $id): bool => $id > 0 && $id !== $leadId,
        )));

        // 先在锁外把专家查好、核对可见范围：查不到一律当不存在，不泄漏别家有没有这位专家
        $wanted = $leadId === null ? $memberIds : [$leadId, ...$memberIds];
        $experts = AiExpert::query()->visibleTo((int) $session->company_id)->whereKey($wanted)->get()->keyBy('id');

        return $this->locked($session, function (AiGenSession $fresh) use ($leadId, $memberIds, $experts): void {
            $this->assertIdle($fresh);

            $currentLead = $fresh->expert_id;
            $current = array_column(ExpertTeam::members($fresh), null, 'expert_id');

            foreach ($leadId === null ? $memberIds : [$leadId, ...$memberIds] as $id) {
                $expert = $experts->get($id);

                // 已经在团队里、后来被停用的允许留着；新加的必须是启用状态
                if ($expert === null || (! $expert->isActive() && $id !== $currentLead && ! isset($current[$id]))) {
                    throw $this->notFound();
                }
            }

            if ($this->isLocked($fresh) && ($leadId !== $currentLead || array_diff(array_keys($current), $memberIds) !== [])) {
                throw new StageConflictException('目录已经确认，主专家和现有的专家不能再换，只能再加新的专家。', 409);
            }

            $members = array_map(static fn (int $id): array => $current[$id] ?? [
                'expert_id' => $id,
                'scope' => (string) $experts->get($id)->name,
                'reason' => '由用户手动添加。',
            ], $memberIds);

            $routing = is_array($fresh->routing_json) ? $fresh->routing_json : [];

            if ($leadId !== $currentLead) {
                $lead = $leadId === null ? null : $experts->get($leadId);
                $routing = [
                    'expert_code' => $lead?->code,
                    'expert_id' => $lead?->id,
                    'expert_name' => $lead?->name,
                    'confidence' => 1.0,
                    'reason' => $lead === null ? '由用户指定为通用生成。' : '由用户手动指定。',
                    'source' => 'manual',
                ] + array_diff_key($routing, ['pack_version' => 1, 'routed_at' => 1]);
            }

            $this->write($fresh, $leadId, ['members' => $members, 'source' => 'manual'] + $routing);
        });
    }

    /**
     * 用户在后续对话里提到新领域时，请对应的专家加入。不改主专家，也不动已有内容。
     *
     * 先用关键词在本地筛一遍，没有哪位专家沾边就直接返回，绝大多数对话不多花一次调用。
     * 任何失败都只是「这次没加人」，不影响接下来的修改。
     *
     * @return array<int, array{expert_id: int, name: string, scope: string}> 这次新加的
     */
    public function expandFor(AiGenSession $session, string $text): array
    {
        try {
            return $this->expand($session, trim($text));
        } catch (Throwable $e) {
            Log::warning('ai.expert_team.expand_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return [];
        }
    }

    /** @return array<int, array{expert_id: int, name: string, scope: string}> */
    private function expand(AiGenSession $session, string $text): array
    {
        if (! $session->isStudio() || $text === '') {
            return [];
        }

        $roster = ExpertTeam::roster($session);
        $inTeam = array_column($roster, 'expert_id');
        $room = ExpertTeam::MAX_MEMBERS - count(ExpertTeam::members($session));

        if ($room <= 0) {
            return [];
        }

        $candidates = $this->experts->visible((int) $session->company_id, true)
            ->reject(static fn (AiExpert $e): bool => in_array((int) $e->id, $inTeam, true))
            ->filter(static fn (AiExpert $e): bool => ExpertTeam::mentions($e, $text))
            ->values();

        if ($candidates->isEmpty()) {
            return [];
        }

        $found = array_slice($this->router->expand((string) $session->intent_text, $text, $candidates, array_column($roster, 'name')), 0, $room);
        $added = [];

        if ($found === []) {
            return [];
        }

        $this->locked($session, function (AiGenSession $fresh) use ($found, &$added): void {
            $members = ExpertTeam::members($fresh);
            $have = array_column(ExpertTeam::roster($fresh), 'expert_id');

            foreach ($found as $member) {
                if (in_array($member['expert_id'], $have, true) || count($members) >= ExpertTeam::MAX_MEMBERS || ! $this->hasModules($member['expert_id'])) {
                    continue;
                }

                $members[] = $member;
                $added[] = ['expert_id' => $member['expert_id'], 'name' => $member['name'], 'scope' => $member['scope'] !== '' ? $member['scope'] : $member['name']];
            }

            if ($added !== []) {
                $this->write($fresh, $fresh->expert_id, ['members' => $members] + (is_array($fresh->routing_json) ? $fresh->routing_json : []));
            }
        });

        return $added;
    }

    /** 换专家的截止线：目录一旦确认，后面的一切都长在这套模块上了 */
    private function assertNotTooLate(AiGenSession $session): void
    {
        if ($this->isLocked($session)) {
            throw StageConflictException::expertLocked();
        }
    }

    public function isLocked(AiGenSession $session): bool
    {
        return $session->stage->index() > Stage::Outline->index();
    }

    /** 正在生成的时候换人，前半程和后半程就成了两套口径 */
    private function assertIdle(AiGenSession $session): void
    {
        if ($session->status->isBusy() || TurnStream::isRunning($session)) {
            throw new StageConflictException('AI 正在工作，请等这一步完成后再调整专家。', 409);
        }
    }

    private function assertStudio(AiGenSession $session): void
    {
        if (! $session->isStudio()) {
            throw StageConflictException::studioOnly();
        }
    }

    /**
     * @param  array<string, mixed>  $routing
     */
    private function bind(AiGenSession $session, ?int $expertId, array $routing): AiGenSession
    {
        $this->write($session, $expertId, $routing + ['routed_at' => now()->toIso8601String()]);

        return $session->refresh();
    }

    /**
     * 写主专家、知识包版本和团队。members 可以是路由结果、也可以是已有成员。
     *
     * @param  array<string, mixed>  $routing
     */
    private function write(AiGenSession $session, ?int $expertId, array $routing): void
    {
        $lead = $expertId === null ? null : AiExpert::query()->find($expertId);
        // 主专家没换就沿用锁定的那一版，加一位子专家不该顺手把主专家的蓝本换新
        $version = $expertId !== null && $expertId === $session->expert_id && $session->expert_pack_version !== null
            ? $session->expert_pack_version
            : $lead?->currentPack()?->version;

        $auto = ($routing['source'] ?? '') === 'auto';
        $members = [];

        foreach (is_array($routing['members'] ?? null) ? $routing['members'] : [] as $member) {
            $id = (int) $member['expert_id'];

            if ($id === $expertId || isset($members[$id]) || count($members) >= ExpertTeam::MAX_MEMBERS) {
                continue;
            }

            $expert = AiExpert::query()->visibleTo((int) $session->company_id)->find($id);

            // 自动请来的必须真有蓝本可用：没有任何知识的专家挂个名，等于骗人说他在干活
            if ($expert === null || ($auto && ! $this->hasModules($id))) {
                continue;
            }

            $members[$id] = [
                'expert_id' => $id,
                'name' => (string) $expert->name,
                'version' => $member['version'] ?? $expert->currentPack()?->version,
                'scope' => (string) ($member['scope'] ?? '') !== '' ? (string) $member['scope'] : (string) $expert->name,
                'reason' => (string) ($member['reason'] ?? ''),
            ];
        }

        unset($routing['members'], $routing['team'], $routing['pack_version']);

        $session->update([
            'expert_id' => $expertId,
            'expert_pack_version' => $version,
            'routing_json' => $routing + [
                'pack_version' => $version,
                'team' => [
                    'lead' => $lead === null ? null : ['expert_id' => (int) $lead->id, 'name' => (string) $lead->name, 'version' => $version],
                    'members' => array_values($members),
                ],
            ],
        ]);
        // belongsTo 的缓存还是上一位，不清掉后面读到的就是旧专家
        $session->unsetRelation('expert');
    }

    /** 读—改—写整段放在行锁里：两个页签同时改、或者对话任务正好在加人，都不会互相冲掉 */
    private function locked(AiGenSession $session, callable $change): AiGenSession
    {
        DB::transaction(function () use ($session, $change): void {
            $fresh = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();

            if ($fresh !== null) {
                $change($fresh);
            }
        });

        return $session->refresh();
    }

    private function hasModules(int $expertId): bool
    {
        return ! (AiExpert::query()->find($expertId)?->knowledgePack() ?? KnowledgePack::empty())->isEmpty();
    }

    /** 附件摘要压成一小段给路由看，只为认行业，不需要细节 */
    private function attachmentText(AiGenSession $session): string
    {
        $lines = [];

        foreach (app(SessionContextBridge::class)->attachmentsDigest((int) $session->id) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $names = [];

            foreach (['forms', 'tables', 'flows'] as $kind) {
                foreach (array_slice((array) ($item[$kind] ?? []), 0, 15) as $part) {
                    $names[] = is_array($part) ? (string) ($part['name'] ?? $part['title'] ?? '') : (string) $part;
                }
            }

            $lines[] = trim(implode('；', array_filter([
                (string) ($item['filename'] ?? ''),
                mb_substr((string) ($item['summary'] ?? ''), 0, 400),
                implode('、', array_filter($names)),
            ])));
        }

        return mb_substr(implode("\n", array_filter($lines)), 0, self::ATTACHMENT_CHARS);
    }

    private function notFound(): HttpResponseException
    {
        return new HttpResponseException(ApiError::json('EXPERT_NOT_FOUND', 'ai.expert_not_found', 404));
    }
}
