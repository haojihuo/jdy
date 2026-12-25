<?php

namespace App\Docgen\Notify;

use App\Docgen\Generate\RecordChecks;
use App\Docgen\Generate\ValueMapper;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Support\Jdy2Notify;

/**
 * 规则里的「发通知」：算出发给谁、写什么，交给平台现有的站内信。试运行用同一套算法，只是不发。
 *
 * 内容里引用了表单字段时，逐个收件人查他看不看得到这张单：看不到的，他那一份里字段位置写「（无权查看）」。
 * 点开链接看到什么，仍由打开的人自己的权限决定。只发站内信，不发微信、短信。
 * 同一条触发对同一个人只发一次（键里没有重试次数），重试只补没收到的人。
 */
class RuleNotifier
{
    public const NO_RIGHT = '（无权查看）';

    private const PLACEHOLDER = '/\{\{\s*([A-Za-z0-9_\-]+)\s*\}\}/';

    /** 站内信接口给每个人推送要花时间：一次只发这么多人，免得请求超时，也免得一条触发一直占着 worker */
    private const BATCH = 10;

    public function __construct(
        private readonly CompanyClient $company,
        private readonly ValueMapper $mapper,
        private readonly RecordChecks $checks,
    ) {}

    /** @return list<string>  标题、正文里引用的字段 id */
    public static function placeholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER, $text, $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * 发给谁。null = 暂时问不到平台。
     *
     * @param  array<string, mixed>  $detail  来源记录（系统身份读的）
     * @return array{users: array<int, string>, note: string}|null  users：平台用户号 => 姓名（不知道是空串）
     */
    public function recipients(DgRule $rule, FieldCatalog $src, array $detail): ?array
    {
        $to = RuleConfig::notify($rule->config)['to'];
        $as = (int) $rule->updated_by;
        $users = [];
        $notes = [];
        foreach ($to['users'] as $id) {
            $users[$id] = '';
        }
        foreach ($to['roles'] !== [] ? [null, ...$to['depts']] : $to['depts'] as $dept) {
            $list = $dept === null ? $this->company->membersByLevel($as, $to['roles']) : $this->company->membersOfDept($as, $dept);
            if ($list === null) {
                return null;
            }
            $users = $list + $users;
        }
        if ($to['submitter'] && (int) ($detail['created_by'] ?? 0) > 0) {
            $users += [(int) $detail['created_by'] => ''];
        }
        $root = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        foreach ($to['fields'] as $id) {
            $field = $src->get($id);
            if ($field === null) {
                continue;
            }
            $refs = $this->checks->memberRefs($this->mapper->read($root, $field));
            if ($refs === []) {
                $notes[] = "「{$field['label']}」没有选人";
            }
            foreach ($refs as [$kind, $memberId]) {
                $userId = $kind === 'platform' ? $memberId : (int) $this->company->memberUserId($as, $memberId);
                if ($userId > 0) {
                    $users += [$userId => ''];
                } else {
                    $notes[] = "「{$field['label']}」里有人已经不在企业里";
                }
            }
        }
        $max = (int) config('docgen.notify_max_recipients');
        if (count($users) > $max) {
            $notes[] = '收件人有 '.count($users)." 个，一次最多发 {$max} 个，超出的没有发";
            $users = array_slice($users, 0, $max, true);
        }

        return ['users' => $users, 'note' => implode('；', array_values(array_unique($notes)))];
    }

    /**
     * 标题和正文。$canSee = false 时字段的位置都写「（无权查看）」。
     *
     * @param  array<string, mixed>  $detail
     * @return array{title: string, content: string}
     */
    public function render(DgRule $rule, FieldCatalog $src, array $detail, bool $canSee): array
    {
        $root = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        $fill = fn (string $text): string => (string) preg_replace_callback(self::PLACEHOLDER, function (array $m) use ($src, $root, $canSee): string {
            $field = $src->get($m[1]);
            if ($field === null || ! $canSee) {
                return $canSee ? '' : self::NO_RIGHT;
            }

            return self::text($src->labelled($field['id'], $this->mapper->read($root, $field)));
        }, $text);
        $notify = RuleConfig::notify($rule->config);

        return ['title' => mb_substr(trim(PlainText::of($fill($notify['title']))), 0, 100), 'content' => mb_substr(trim(PlainText::of($fill($notify['content']))), 0, 2000)];
    }

    /** 最后保存这条规则的人叫什么；问不到是空串 */
    public function ownerName(DgRule $rule): string
    {
        return $this->company->memberName((int) $rule->updated_by);
    }

    /** 这个人看不看得到这张来源单（和表单服务按创建人过滤是同一个口径） */
    public function canSee(int $userId, DgRule $rule, array $detail): bool
    {
        return self::covers($this->company->effectiveAccess($userId, (int) $rule->source_system_id, (int) $rule->source_column_id), (int) ($detail['created_by'] ?? 0));
    }

    private static function covers(FormAccess $access, int $createdBy): bool
    {
        return $access->canRead && ($access->createdByUserIds === null || in_array($createdBy, $access->createdByUserIds, true));
    }

    /**
     * 试运行：逐个查收件人看不看得到来源单、看不看得到通知点开的那张。只查不改，不会给任何人加权限。
     * 要一个一个去问平台，所以最多查 dry_run_check_users 个人、dry_run_check_seconds 秒，没查的是 null。
     *
     * @param  array<string, mixed>  $detail
     * @param  array<int, string>  $users  recipients() 算出来的
     * @param  int|null  $targetOwner  点开的是生成的单据时，它记在谁名下（目标表单也按这个人过滤）；点开的是来源单时 null
     * @return array{people: array<int, array{source: bool|null, link: bool|null}>, checked: int, blocked: list<array<string, mixed>>, blocked_count: int}
     */
    public function whoCanOpen(DgRule $rule, FieldCatalog $src, array $detail, array $users, ?int $targetOwner): array
    {
        $notify = RuleConfig::notify($rule->config);
        $quotes = self::placeholders($notify['title'].$notify['content']) !== [];
        $sides = ['source' => [(int) $rule->source_system_id, (int) $rule->source_column_id, (int) ($detail['created_by'] ?? 0)]]
            + ($targetOwner !== null ? ['target' => [(int) $rule->target_system_id, (int) $rule->target_column_id, $targetOwner]] : []);
        $until = microtime(true) + (int) config('docgen.dry_run_check_seconds');
        $people = [];
        $groups = [];
        $lines = [];
        $blocked = [];
        $checked = 0;
        foreach (array_slice($users, 0, (int) config('docgen.dry_run_check_users'), true) as $userId => $name) {
            $people[$userId] = ['source' => null, 'link' => null];
            if (microtime(true) > $until) {
                continue;
            }
            $can = [];
            try {
                foreach ($sides as $side => [$system, $column, $owner]) {
                    $access = $this->company->strictly(fn (): FormAccess => $this->company->effectiveAccess($userId, $system, $column));
                    $can[$side] = self::covers($access, $owner);
                    // 点开的是新单、内容又没引用来源字段：看不到来源单不碍事
                    if (! $can[$side] && ($side === 'target' || $targetOwner === null || $quotes)) {
                        $groups[$side][$access->canRead ? $access->dataScope : ''][$userId] = $name;
                    }
                }
            } catch (PlatformUnavailable) {
                continue;   // 问不到 ≠ 没有权限
            }
            $checked++;
            $people[$userId] = ['source' => $can['source'], 'link' => $can[$targetOwner !== null ? 'target' : 'source']];
        }
        foreach ($groups as $side => $scopes) {
            $form = $this->company->visibleColumns((int) $rule->updated_by, $sides[$side][0])[$sides[$side][1]]['name'] ?? '';
            foreach ($scopes as $scope => $who) {
                $blocked += $who;
                $names = [];
                foreach ($who as $userId => $name) {
                    $names[] = $name !== '' ? $name : ($this->company->memberName($userId) ?: '（未知姓名）');
                }
                $lines[] = [
                    'side' => $side, 'form_name' => $form, 'names' => $names, 'count' => count($who), 'scope' => (string) $scope,
                    'message' => self::advice($names, $form, $side === 'source' ? ($targetOwner === null ? 'open' : 'quote') : 'open', (string) $scope),
                ];
            }
        }

        return ['people' => $people, 'checked' => $checked, 'blocked' => $lines, 'blocked_count' => count($blocked)];
    }

    /**
     * 谁看不到、为什么、去哪里改哪一项。
     *
     * @param  list<string>  $names
     * @param  'open'|'quote'  $hurts  open 点开看不到；quote 只是通知里引用的内容看不到
     */
    private static function advice(array $names, string $form, string $hurts, string $scope): string
    {
        $who = implode('、', array_slice($names, 0, 5)).(count($names) > 5 ? ' 等 '.count($names).' 人' : '');
        $form = $form !== '' ? $form : '这张表单';
        $labels = ['add_only' => '仅添加数据', 'manage_own' => '添加并管理本人数据', 'manage_dept' => '添加并管理本部门数据'];
        $why = $scope === '' || $scope === 'none' ? '没有这张表单的权限' : (isset($labels[$scope]) ? "现在的数据权限是「{$labels[$scope]}」，不包括这张单" : '现在的数据权限不包括这张单');
        $fix = $scope === '' || $scope === 'none' ? '把他们加进成员范围，数据权限选「添加并管理全部数据」' : '把他们的数据权限改成「添加并管理全部数据」';

        return "{$who} 看不到「{$form}」里的这张单：{$why}。".($hurts === 'open' ? '通知能收到，但点开看不到这张单。' : '通知里引用的内容会显示「（无权查看）」。')
            ."要让他们看到，请到「系统配置」选中「{$form}」，点「发布表单」，{$fix}。改了以后，他们也能看到这张表单里的其他单据，请先确认合适。";
    }

    /**
     * 真发，一次只发一批（BATCH 人）。发到哪了记在 progress 里，下一次接着发：
     *   more   还有人没发，放回队列，中间让别的触发先来
     *   later  有人暂时发不了（查不到他的权限、通知服务不通），过一会儿只补这些人
     * 查不到权限的人不会被当成「没有权限」发出去。
     *
     * @param  list<string>  $targets  这条规则为这张单生成出来的单据
     * @return array{outcome: 'sent'|'more'|'later'|'failed', count: int, note: string, progress: array<string, mixed>|null}
     */
    public function send(DgRule $rule, DgTrigger $trigger, FieldCatalog $src, array $detail, array $targets, callable $beat): array
    {
        $p = is_array($trigger->notify_progress) && ($trigger->notify_progress['todo'] ?? []) !== [] ? $trigger->notify_progress : null;
        if ($p === null) {
            try {
                $found = $this->company->strictly(fn (): ?array => $this->recipients($rule, $src, $detail));
            } catch (PlatformUnavailable) {
                $found = null;
            }
            if ($found === null) {
                return ['outcome' => 'later', 'count' => 0, 'note' => '暂时查不到收件人', 'progress' => null];
            }
            if ($found['users'] === []) {
                return ['outcome' => 'failed', 'count' => 0, 'note' => '没有找到收件人'.($found['note'] !== '' ? '（'.$found['note'].'）' : ''), 'progress' => null];
            }
            $p = ['todo' => array_keys($found['users']), 'bad' => [], 'sent' => 0, 'skipped' => 0, 'note' => $found['note']];
        }
        $notify = RuleConfig::notify($rule->config);
        $quotes = self::placeholders($notify['title'].$notify['content']) !== [];
        $link = $notify['link'] === 'target' && count($targets) === 1
            ? self::link((int) $rule->target_system_id, (int) $rule->target_column_id, $targets[0])
            : self::link((int) $rule->source_system_id, (int) $rule->source_column_id, (string) $trigger->source_record_id);
        $batch = array_splice($p['todo'], 0, self::BATCH);
        $groups = [];
        foreach ($batch as $userId) {
            $beat();
            try {
                $groups[! $quotes || $this->company->strictly(fn (): bool => $this->canSee($userId, $rule, $detail)) ? 1 : 0][] = $userId;
            } catch (PlatformUnavailable) {
                $p['bad'][] = $userId;
            }
        }
        foreach ($groups as $canSee => $userIds) {
            $text = $this->render($rule, $src, $detail, $canSee === 1);
            $beat();
            $result = Jdy2Notify::deliver([
                'company_id' => (int) $trigger->company_id,
                'user_ids' => $userIds,
                'to_admins' => false,
                'title' => $text['title'] !== '' ? $text['title'] : (string) $rule->name,
                'content' => $text['content'] !== '' ? $text['content'] : (string) $rule->name,
                'link' => $link,
                'level' => 'normal',
                'source' => '自动化',
                'idempotency_key' => 'dg:'.$trigger->company_id.':trigger:'.$trigger->id.':notify',
                'wechat' => false,
            ]);
            if ($result === null || $result['failed'] > 0) {
                // 这一组里有人没收到：整组留着再发一次，收到过的人对方按键去重，不会收到两条
                $p['bad'] = array_merge($p['bad'], $userIds);

                continue;
            }
            $p['sent'] += $result['sent'] + $result['duplicate'];
            $p['skipped'] += $result['skipped'];
        }
        if ($p['todo'] !== []) {
            return ['outcome' => 'more', 'count' => $p['sent'], 'note' => '', 'progress' => $p];
        }
        if ($p['bad'] !== []) {
            $note = '有 '.count($p['bad']).' 个人没发成';

            return ['outcome' => 'later', 'count' => $p['sent'], 'note' => $note, 'progress' => ['todo' => $p['bad'], 'bad' => []] + $p];
        }
        if ($p['sent'] === 0) {
            return ['outcome' => 'failed', 'count' => 0, 'note' => '收件人都已经离职或停用，没有人收到', 'progress' => null];
        }
        $note = (string) $p['note'];
        if ($p['skipped'] > 0) {
            $note .= ($note !== '' ? '；' : '')."有 {$p['skipped']} 个人已离职或停用，没有发";
        }

        return ['outcome' => 'sent', 'count' => $p['sent'], 'note' => mb_substr($note, 0, 200), 'progress' => null];
    }

    public static function link(int $systemId, int $columnId, string $recordId): string
    {
        return "/cube/system-manage?systemId={$systemId}&columnId={$columnId}&recordId={$recordId}";
    }

    /** 一个字段的值写成给人看的一段字：成员、部门、文件取名称，选项取文字，富文本去掉标签 */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '是' : '否';
        }
        if (is_array($value)) {
            if (! array_is_list($value)) {
                foreach (['name', 'label', 'text', 'title', 'value'] as $k) {
                    if (isset($value[$k]) && is_scalar($value[$k])) {
                        return self::text($value[$k]);
                    }
                }

                return '';
            }
            $value = implode('、', array_filter(array_map(self::text(...), $value), static fn (string $s): bool => $s !== ''));
        }

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', PlainText::of((string) $value))), 0, 200);
    }
}
