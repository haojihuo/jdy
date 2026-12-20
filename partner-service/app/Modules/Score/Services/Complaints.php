<?php

namespace App\Modules\Score\Services;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 投诉（P4 §5.3）：只限与伙伴有合作 / 委托关系的企业（合作中、结束不满 90 天、或有委托记录），平台也可代建 / 主动立案。
 *   SUBMITTED →（2 工作日内）受理 DEFENDING / 不予受理 NOT_ACCEPTED
 *   DEFENDING：伙伴 5 个工作日申辩（超时视为放弃）→ [可选 MEDIATING → 企业接受调解 → CLOSED/SETTLED]
 *   → 裁定（受理后 10 个工作日内）：UPHELD / PARTIAL → RULED + 处罚单（扣分立即生效，状态处罚等终局）；REJECTED → CLOSED
 *   → 伙伴 7 天申诉（复核人 ≠ 裁定人）→ 终局：维持 → 状态处罚执行；撤销 → 扣分撤销、违约账单撤销。
 */
class Complaints
{
    public const TYPES = [
        'SLOW_RESPONSE' => ['响应慢 / 失联', 'MINOR', 'NONE'],
        'DELIVERY_OVERDUE' => ['交付逾期', 'MINOR', 'NONE'],
        'QUALITY' => ['质量不达标 / 与约定不符', 'GENERAL', 'NONE'],
        'ATTITUDE' => ['服务态度', 'MINOR', 'NONE'],
        'OVERCHARGE' => ['乱收费 / 擅自加价', 'GENERAL', 'NONE'],
        'DIVERSION' => ['私下导流 / 飞单', 'SEVERE', 'NONE'],
        'DATA_ABUSE' => ['泄露或滥用客户数据、越权访问', 'SEVERE', 'EXPEL_REVIEW'],
        'FALSE_CLAIM' => ['虚假宣传 / 虚假资质', 'SEVERE', 'EXPEL_REVIEW'],
        'OTHER' => ['其他', 'MINOR', 'NONE'],
    ];

    public const OPEN = ['SUBMITTED', 'ACCEPTED', 'DEFENDING', 'MEDIATING', 'RULED', 'APPEALING'];

    /** 伙伴端能看投诉的团队角色（超管恒可以），与 PartnerController 的投诉接口一致 */
    public const PARTNER_ROLES = ['PARTNER_ADMIN', 'COOP_MANAGER'];

    /**
     * 伙伴只能看到平台受理过的投诉。受理前（含受理前就撤回、直接不予受理的）一律当作不存在，
     * 凡是会把投诉交给伙伴的地方（列表、详情、申辩、附件、退出义务）都用这一个判断。
     * 按受理时间判断：撤回会把状态改成 WITHDRAWN，只看状态分不出是受理前还是受理后撤的。
     */
    public static function openToPartner(object $c): bool
    {
        return $c->accepted_at !== null && ! in_array($c->status, ['SUBMITTED', 'NOT_ACCEPTED'], true);
    }

    /** openToPartner 的查询写法：某个伙伴能看到的投诉 */
    public static function partnerQuery(int $sid): \Illuminate\Database\Query\Builder
    {
        return DB::table('ps_complaints')->where('subject_id', $sid)->whereNotNull('accepted_at')->whereNotIn('status', ['SUBMITTED', 'NOT_ACCEPTED']);
    }

    /**
     * 共享给对方的投诉附件，这个人现在能不能看。附件在企业提交时就登记了共享，所以读的时候再判断是否已受理。
     * 企业一方照旧；伙伴一方要已受理，并且本人能看投诉。
     */
    public static function canReadSharedFile(string $no, int $companyId, int $userId): bool
    {
        $c = DB::table('ps_complaints')->where('complaint_no', $no)->first();
        if ($c === null) {
            return false;
        }
        if ((int) $c->client_company_id === $companyId) {
            return true;
        }

        return self::openToPartner($c) && S::subjectCompany((int) $c->subject_id) === $companyId && $userId > 0
            && array_intersect(['SUPER_ADMIN', ...self::PARTNER_ROLES], app(\App\Modules\Core\Services\PartnerDirectory::class)->staffRoles($companyId, $userId)) !== [];
    }

    public function __construct(private readonly Settings $settings, private readonly ScoreEvents $events, private readonly Rules $rules) {}

    public function get(string $no): object
    {
        $c = DB::table('ps_complaints')->where('complaint_no', $no)->first();
        if ($c === null) {
            throw PartnerException::notFound('投诉单不存在');
        }

        return $c;
    }

    /** 一张投诉单最多几个附件（含后来补充的）；每项是文件编号或链接 */
    public const MAX_EVIDENCE = 10;

    /**
     * 企业可以投诉的对象。只列本企业的、现在还能投诉的、当前这个人有权投诉的关系。
     * 一条都没有时给原因：NO_RELATION 没合作过 / EXPIRED 都结束超过 90 天 / NOT_CONTACT 有但不归这个人管。
     *
     * @return array{items: list<array<string, mixed>>, empty_reason: ?string}
     */
    public function targets(int $companyId, int $userId, string $role): array
    {
        $links = ServiceLinks::ofCompany($companyId);
        $valid = $links->filter(fn ($l) => ServiceLinks::canComplain($l));
        $mine = $valid->filter(fn ($l) => self::canFile($l, $role, $userId));
        $names = DB::table('pt_subjects')->whereIn('id', $mine->pluck('subject_id')->unique())->pluck('display_name', 'id');
        $open = DB::table('ps_complaints')->where('client_company_id', $companyId)->whereIn('status', self::OPEN)->orderByDesc('id')->get(['complaint_no', 'type', 'subject_id'])->groupBy('subject_id');

        return [
            'items' => $mine->map(fn ($l) => [
                'target' => strtolower((string) $l->ref_type).':'.$l->ref_id, 'kind' => strtolower((string) $l->ref_type), 'ref_id' => (string) $l->ref_id,
                'subject_id' => (int) $l->subject_id, 'partner_name' => (string) ($names[$l->subject_id] ?? '') ?: '服务商 #'.$l->subject_id,
                'status' => $l->status, 'started_at' => S::iso($l->started_at), 'ended_at' => S::iso($l->ended_at),
                // 同一家服务商、同一类问题处理中只能有一张：前端据此提示去看进度
                'open_complaints' => ($open[$l->subject_id] ?? collect())->map(fn ($c) => ['complaint_no' => $c->complaint_no, 'type' => $c->type])->values()->all(),
            ])->values()->all(),
            'empty_reason' => match (true) {
                $mine->isNotEmpty() => null,
                $valid->isNotEmpty() => 'NOT_CONTACT',
                $links->isNotEmpty() => 'EXPIRED',
                default => 'NO_RELATION',
            },
        ];
    }

    /** 谁能代表企业投诉：企业超管、管理员，或这次合作 / 委托的对接人 */
    public static function canFile(object $link, string $role, int $userId): bool
    {
        return in_array($role, ['super_admin', 'admin'], true) || ($userId > 0 && (int) $link->contact_user_id === $userId);
    }

    /**
     * 整理附件：去空、去重，限制个数和长度。
     *
     * @param list<string> $existing 单子上已有的
     * @return list<string>
     */
    private static function evidence(mixed $raw, array $existing = []): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if ($v === null) {
                continue; // 空白项会被框架转成 null
            }
            if (! is_scalar($v) || mb_strlen((string) $v) > 500) {
                throw PartnerException::validation(['evidence' => ['附件内容不对，请重新上传']]);
            }
            $v = trim((string) $v);
            if ($v !== '' && ! in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        if (count(array_unique(array_merge($existing, $out))) > self::MAX_EVIDENCE) {
            throw PartnerException::validation(['evidence' => ['一张投诉单最多 '.self::MAX_EVIDENCE.' 个附件']]);
        }

        return $out;
    }

    /** 企业发起 */
    public function create(int $companyId, int $userId, string $role, array $in): object
    {
        $type = (string) ($in['type'] ?? '');
        if (! isset(self::TYPES[$type])) {
            throw PartnerException::validation(['type' => ['请选择投诉类型']]);
        }
        $content = trim((string) ($in['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 2000) {
            throw PartnerException::validation(['content' => ['投诉内容 1–2000 字']]);
        }
        $link = null;
        if (! empty($in['target']) && preg_match('/^(coop|delegation):([\w\-]{1,64})$/', (string) $in['target'], $mm)) {
            $link = ServiceLinks::find($mm[1], $mm[2]);
            if ($link !== null && (int) $link->client_company_id !== $companyId) {
                $link = null; // 别家企业的合作：按「没有关系」处理，不暴露存在与否
            }
        } elseif (! empty($in['subject_id'])) {
            $sid = (int) $in['subject_id'];
            if (! empty($in['relation_type']) && ! empty($in['relation_ref'])) {
                $link = ServiceLinks::find(strtoupper((string) $in['relation_type']) === 'DELEGATION' ? 'delegation' : 'coop', (string) $in['relation_ref']);
                if ($link !== null && ((int) $link->client_company_id !== $companyId || (int) $link->subject_id !== $sid)) {
                    $link = null;
                }
            } else {
                $link = ServiceLinks::complainable($companyId, $sid);
            }
        }
        if ($link === null || ! ServiceLinks::canComplain($link)) {
            throw new PartnerException('RELATION_REQUIRED', '只有与该服务商有合作（合作中或结束不满 90 天）或委托记录的企业才能投诉', 403);
        }
        if (! self::canFile($link, $role, $userId)) {
            throw PartnerException::staffForbidden('只有企业超管、管理员或该合作 / 委托的对接人能投诉');
        }
        $sid = (int) $link->subject_id;
        $evidence = self::evidence($in['evidence'] ?? []);
        // 滥诉：180 天内 ≥ 3 单不成立 → 新投诉必须附证据才受理（P4 §5.3）
        $abuse = DB::table('ps_complaints')->where('client_company_id', $companyId)->where('ruling', 'REJECTED')->where('ruled_at', '>=', now()->subDays(180))->count() >= 3;
        if ($abuse && $evidence === []) {
            throw PartnerException::validation(['evidence' => ['你的企业近期有多单投诉不成立，新的投诉请附上证据']]);
        }
        $no = S::no('CP');
        $openKey = $companyId.':'.$sid.':'.$type;
        try {
            DB::table('ps_complaints')->insert([
                'complaint_no' => $no, 'subject_id' => $sid, 'membership_id' => $link->membership_id, 'client_company_id' => $companyId, 'complainant_user_id' => $userId,
                'relation_type' => $link->ref_type, 'relation_ref' => $link->ref_id, 'type' => $type, 'severity' => self::TYPES[$type][1], 'content' => $content,
                'evidence' => S::json($evidence), 'status' => 'SUBMITTED', 'needs_evidence' => $abuse,
                'sla_due_at' => S::addWorkdays(S::now(), (int) $this->sla('accept_wd')), 'open_key' => $openKey,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            $existing = DB::table('ps_complaints')->where('open_key', $openKey)->value('complaint_no');
            if ($existing === null) {
                throw $e;
            }
            throw new PartnerException('DUPLICATE', '同一事由已有一单正在处理，请在原投诉里补充证据', 409, ['complaint_no' => $existing]);
        }
        $this->log($no, '企业提交投诉', 'COMPANY', $userId, $content, $evidence);
        S::registerFiles($evidence, $companyId, 'complaint', $no, S::subjectCompany($sid), $sid, $userId);
        foreach (S::platformCompanies() as $pc) {
            app(Notifier::class)->todo('score.complaint', $pc, null, '新投诉待受理：'.S::subjectName($sid), 'platform-manage_partner-complaints?no='.$no, S::addWorkdays(S::now(), (int) $this->sla('accept_wd'))->format('Y-m-d H:i:s'), 'score:complaint:'.$no);
        }

        return $this->get($no);
    }

    /** 平台代建 / 主动立案：直接进入受理 */
    public function createByPlatform(array $in, int $userId): object
    {
        $sid = (int) ($in['subject_id'] ?? 0);
        $type = (string) ($in['type'] ?? '');
        if (! DB::table('pt_subjects')->where('id', $sid)->exists() || ! isset(self::TYPES[$type]) || trim((string) ($in['content'] ?? '')) === '') {
            throw PartnerException::validation(['subject_id' => ['伙伴、类型、内容必填']]);
        }
        $no = S::no('CP');
        DB::table('ps_complaints')->insert([
            'complaint_no' => $no, 'subject_id' => $sid, 'membership_id' => ! empty($in['membership_id']) ? (int) $in['membership_id'] : null,
            'client_company_id' => ! empty($in['client_company_id']) ? (int) $in['client_company_id'] : null, 'complainant_user_id' => null,
            'relation_type' => in_array($in['relation_type'] ?? '', ['COOP', 'DELEGATION'], true) ? $in['relation_type'] : 'PLATFORM', 'relation_ref' => $in['relation_ref'] ?? null,
            'type' => $type, 'severity' => self::TYPES[$type][1], 'content' => mb_substr((string) $in['content'], 0, 2000),
            'evidence' => S::json(array_values((array) ($in['evidence'] ?? []))), 'status' => 'SUBMITTED', 'created_by_platform' => $userId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($no, '平台立案', 'PLATFORM', $userId, (string) $in['content']);
        S::registerFiles((array) ($in['evidence'] ?? []), S::requestCompany(), 'complaint', $no, null, $sid, $userId);

        return $this->accept($no, $userId);
    }

    public function accept(string $no, int $userId): object
    {
        $c = $this->get($no);
        $this->expect($c, ['SUBMITTED']);
        $now = S::now();
        $rulingDue = S::addWorkdays($now, (int) $this->sla('ruling_wd'));
        DB::transaction(function () use ($c, $no, $userId, $now, $rulingDue) {
            // 企业可能同一时刻撤回：谁先改到谁算，撤回了的不能再受理（否则会把撤回的投诉交给伙伴）
            $this->move($c, [
                'status' => 'DEFENDING', 'accepted_at' => $now, 'handler_id' => $userId,
                'defense_due_at' => S::addWorkdays($now, (int) $this->sla('defense_wd')), 'sla_due_at' => $rulingDue,
                'snapshot' => S::json($this->snapshot($c)), 'escalated' => false, 'updated_at' => now(),
            ], ['SUBMITTED']);
            $this->log($no, '平台已受理，通知伙伴申辩', 'PLATFORM', $userId, null);
            app(Notifier::class)->resolveTodo('score:complaint:'.$no);
            $link = 'partner-center_score?tab=complaints&no='.$no;
            $partnerCompany = DB::table('pt_subjects')->where('id', $c->subject_id)->value('company_id');
            if ($partnerCompany) {
                app(Notifier::class)->todo('score.complaint_defense', (int) $partnerCompany, null, '你被投诉了，请在 5 个工作日内申辩', $link, S::addWorkdays($now, (int) $this->sla('defense_wd'))->format('Y-m-d H:i:s'), 'score:defense:'.$no);
            }
            app(Notifier::class)->notify('score.complaint_accepted', app(Reviews::class)->partnerTo((int) $c->subject_id), ['title' => '收到一条投诉', 'content' => '投诉单 '.$no.'：'.self::TYPES[$c->type][0].'。请在 5 个工作日内申辩，超时视为放弃。', 'link' => $link, 'ref' => 'complaint:'.$no], ['inbox', 'sms']);
            $this->notifyCompany($c, '投诉已受理', '平台已受理对「'.S::subjectName((int) $c->subject_id).'」的投诉（投诉单 '.$no.'），正在请服务商说明情况，预计 '.$rulingDue->format('Y-m-d').' 前给出结论。');
        });

        return $this->get($no);
    }

    /** 受理时一次性存档的不可篡改快照：关系、合作时间线（D 的 pd_coop_events） */
    private function snapshot(object $c): array
    {
        $out = ['taken_at' => S::now()->toIso8601String(), 'relation' => ['type' => $c->relation_type, 'ref' => $c->relation_ref]];
        $link = $c->relation_ref ? DB::table('ps_service_links')->where('ref_type', $c->relation_type)->where('ref_id', $c->relation_ref)->first() : null;
        if ($link) {
            $out['link'] = ['status' => $link->status, 'started_at' => S::iso($link->started_at), 'ended_at' => S::iso($link->ended_at), 'submissions' => (int) $link->submissions];
        }
        if ($c->relation_type === 'COOP' && $c->relation_ref && Schema::hasTable('pd_coop_events')) {
            $out['timeline'] = DB::table('pd_coop_events')->where('cooperation_id', (int) $c->relation_ref)->orderBy('id')->limit(200)->get()->map(fn ($r) => (array) $r)->all();
        }

        return $out;
    }

    public function reject(string $no, int $userId, string $reason): object
    {
        $c = $this->get($no);
        $this->expect($c, ['SUBMITTED']);
        if (trim($reason) === '') {
            throw PartnerException::validation(['reason' => ['不予受理必须说明理由']]);
        }
        $this->move($c, ['status' => 'NOT_ACCEPTED', 'handler_id' => $userId, 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()], ['SUBMITTED']);
        $this->log($no, '不予受理', 'PLATFORM', $userId, $reason);
        app(Notifier::class)->resolveTodo('score:complaint:'.$no);
        $this->notifyCompany($c, '投诉不予受理', $reason);

        return $this->get($no);
    }

    public function requestDefense(string $no, int $userId): object
    {
        $c = $this->get($no);
        $this->expect($c, ['ACCEPTED', 'DEFENDING', 'MEDIATING']);
        DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'DEFENDING', 'defense_due_at' => S::addWorkdays(S::now(), (int) $this->sla('defense_wd')), 'updated_at' => now()]);
        $this->log($no, '平台要求伙伴（补充）申辩', 'PLATFORM', $userId, null);

        return $this->get($no);
    }

    public function mediate(string $no, int $userId, ?string $note): object
    {
        $c = $this->get($no);
        $this->expect($c, ['ACCEPTED', 'DEFENDING']);
        DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'MEDIATING', 'updated_at' => now()]);
        $this->log($no, '平台发起调解', 'PLATFORM', $userId, $note);
        $this->notifyCompany($c, '平台发起调解', (string) $note);

        return $this->get($no);
    }

    public function mediationAccept(int $companyId, string $no, int $userId, string $role = 'member'): object
    {
        $c = $this->ownByCompany($companyId, $no);
        $this->assertCompanyActor($c, $role, $userId, '只有投诉发起人或企业超管、管理员能接受调解');
        $this->expect($c, ['MEDIATING']);
        DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'CLOSED', 'ruling' => 'SETTLED', 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()]);
        $this->log($no, '企业接受调解，已和解（不扣分、不计成立）', 'COMPANY', $userId, null);

        return $this->get($no);
    }

    public function supplement(int $companyId, string $no, int $userId, string $content, array $evidence, string $role = 'member'): object
    {
        $c = $this->ownByCompany($companyId, $no);
        $this->assertCompanyActor($c, $role, $userId, '只有投诉发起人或企业超管、管理员能补充证据');
        $this->expect($c, ['SUBMITTED', 'ACCEPTED', 'DEFENDING', 'MEDIATING']);
        $evidence = self::evidence($evidence, S::arr($c->evidence));
        if (trim($content) === '' && $evidence === []) {
            throw PartnerException::validation(['content' => ['请填写补充内容或证据']]);
        }
        if (mb_strlen($content) > 2000) {
            throw PartnerException::validation(['content' => ['补充内容最多 2000 字']]);
        }
        DB::table('ps_complaints')->where('id', $c->id)->update(['evidence' => S::json(array_values(array_unique(array_merge(S::arr($c->evidence), $evidence)))), 'updated_at' => now()]);
        $this->log($no, '企业补充证据', 'COMPANY', $userId, $content, $evidence);
        S::registerFiles($evidence, $companyId, 'complaint', $no, S::subjectCompany((int) $c->subject_id), (int) $c->subject_id, $userId);

        return $this->get($no);
    }

    public function withdraw(int $companyId, string $no, int $userId, ?string $reason, string $role = 'member'): object
    {
        $c = $this->ownByCompany($companyId, $no);
        $this->assertCompanyActor($c, $role, $userId, '只有投诉发起人或企业超管、管理员能撤回投诉');
        $this->expect($c, ['SUBMITTED', 'ACCEPTED', 'DEFENDING', 'MEDIATING']);
        $this->move($c, ['status' => 'WITHDRAWN', 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()], ['SUBMITTED', 'ACCEPTED', 'DEFENDING', 'MEDIATING']);
        $this->log($no, $c->status === 'SUBMITTED' ? '企业撤诉（受理前）' : '企业撤诉（受理后，留记录不计成立）', 'COMPANY', $userId, $reason);
        app(Notifier::class)->resolveTodo('score:complaint:'.$no);
        app(Notifier::class)->resolveTodo('score:defense:'.$no);

        return $this->get($no);
    }

    /**
     * 企业侧对已有投诉的动作（撤诉、接受调解、补充证据）只许发起人本人或企业超管 / 管理员做。
     * 撤诉与和解都会让投诉「不计成立」、不触发罚分和违约金；如果任何成员都能点，伙伴串通一名普通员工就能把投诉消掉（复核 R1 P1-2）。
     * 平台代建、没有发起人的投诉（complainant_user_id 为空）只认管理员。
     */
    public static function canCompanyAct(object $c, string $role, int $userId): bool
    {
        return in_array($role, ['super_admin', 'admin'], true)
            || ($userId > 0 && $c->complainant_user_id !== null && (int) $c->complainant_user_id === $userId);
    }

    private function assertCompanyActor(object $c, string $role, int $userId, string $message): void
    {
        if (! self::canCompanyAct($c, $role, $userId)) {
            throw PartnerException::staffForbidden($message);
        }
    }

    public function defense(int $sid, string $no, int $userId, string $content, array $evidence): object
    {
        $c = $this->get($no);
        if ((int) $c->subject_id !== $sid || ! self::openToPartner($c)) {
            throw PartnerException::notFound('投诉单不存在'); // 受理前也按不存在答，不能靠单号试出来
        }
        $this->expect($c, ['ACCEPTED', 'DEFENDING', 'MEDIATING']);
        if (trim($content) === '') {
            throw PartnerException::validation(['content' => ['申辩内容必填']]);
        }
        DB::table('ps_complaints')->where('id', $c->id)->update(['defended_at' => now(), 'updated_at' => now()]);
        $this->log($no, '伙伴提交申辩', 'PARTNER', $userId, $content, $evidence);
        S::registerFiles($evidence, S::subjectCompany($sid), 'complaint', $no, $c->client_company_id ? (int) $c->client_company_id : null, $sid, $userId);
        app(Notifier::class)->resolveTodo('score:defense:'.$no);

        return $this->get($no);
    }

    /** 裁定 */
    public function rule(string $no, int $userId, array $in): object
    {
        $c = $this->get($no);
        $this->expect($c, ['ACCEPTED', 'DEFENDING', 'MEDIATING']);
        $ruling = (string) ($in['ruling'] ?? '');
        if (! in_array($ruling, ['UPHELD', 'PARTIAL', 'REJECTED'], true) || trim((string) ($in['note'] ?? '')) === '') {
            throw PartnerException::validation(['ruling' => ['裁定结果与说明必填']]);
        }
        $severity = in_array($in['severity'] ?? '', ['MINOR', 'GENERAL', 'SEVERE'], true) ? $in['severity'] : $c->severity;
        $now = S::now();
        if ($ruling === 'REJECTED') {
            DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'CLOSED', 'ruling' => 'REJECTED', 'ruling_note' => $in['note'], 'severity' => $severity,
                'ruled_by' => $userId, 'ruled_at' => $now, 'closed_at' => $now, 'open_key' => null, 'updated_at' => now()]);
            $this->log($no, '裁定：投诉不成立', 'PLATFORM', $userId, (string) $in['note']);
            $this->notifyCompany($c, '投诉裁定：不成立', (string) $in['note']);
            PartnerEvents::emit('partner.complaint.ruled', ['subject_id' => (int) $c->subject_id, 'complaint_no' => $no, 'ruling' => 'REJECTED', 'severity' => $severity], 'partner.complaint.ruled:'.$no);

            return $this->get($no);
        }
        $appealDue = $now->addDays((int) $this->sla('appeal_days'));
        $typeCode = ($in['event_type_code'] ?? null) ?: ($c->type === 'FALSE_CLAIM' ? 'VIOLATION_SEVERE' : 'COMPLAINT_'.$severity);
        $statusAction = in_array($in['status_action'] ?? '', ['NONE', 'RESTRICT', 'FREEZE', 'EXPEL_REVIEW'], true) ? $in['status_action']
            : ($severity === 'SEVERE' ? 'EXPEL_REVIEW' : self::TYPES[$c->type][2]);

        return DB::transaction(function () use ($c, $no, $userId, $in, $ruling, $severity, $now, $appealDue, $typeCode, $statusAction) {
            $m = $c->membership_id ? DB::table('pt_memberships')->where('id', $c->membership_id)->first() : $this->events->resolveMembership((int) $c->subject_id, null, null);
            $ev = $this->events->record('complaint:'.$no, (int) $c->subject_id, $m, $typeCode, [
                'factor' => $ruling === 'PARTIAL' ? 0.5 : 1, 'ref_type' => 'complaint', 'ref_id' => $no, 'appeal_due_at' => $appealDue,
                'reason' => '投诉'.($ruling === 'PARTIAL' ? '部分' : '').'成立：'.self::TYPES[$c->type][0], 'created_by' => $userId,
            ]);
            $penaltyNo = S::no('PN');
            $billNo = null;
            if ((int) ($in['penalty_cents'] ?? 0) > 0) {
                $bill = app(PenaltyBills::class)->create(['subject_id' => (int) $c->subject_id, 'membership_id' => $m?->id, 'amount_cents' => (int) $in['penalty_cents'],
                    'violation_type' => 'COMPLAINT_'.$c->type, 'description' => '投诉 '.$no.' 裁定'.($ruling === 'PARTIAL' ? '部分' : '').'成立：'.$in['note'], 'complaint_no' => $no], $userId);
                $billNo = $bill->bill_no;
            }
            DB::table('ps_penalties')->insert([
                'penalty_no' => $penaltyNo, 'subject_id' => $c->subject_id, 'membership_id' => $m?->id, 'source' => $c->relation_type === 'PLATFORM' ? 'VIOLATION' : 'COMPLAINT',
                'source_ref' => $no, 'score_event_ids' => S::json($ev ? [(int) $ev->id] : []), 'status_action' => $statusAction, 'bill_no' => $billNo,
                'appeal_due_at' => $appealDue, 'status' => 'PENDING_FINAL', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'RULED', 'ruling' => $ruling, 'ruling_note' => $in['note'], 'severity' => $severity,
                'ruled_by' => $userId, 'ruled_at' => $now, 'appeal_due_at' => $appealDue, 'updated_at' => now()]);
            $this->log($no, '裁定：投诉'.($ruling === 'PARTIAL' ? '部分' : '').'成立'.($ev ? '，扣 '.abs((float) $ev->points).' 分' : '').($billNo ? '，违约账单 '.$billNo.' 待复核' : ''), 'PLATFORM', $userId, (string) $in['note']);
            app(Notifier::class)->resolveTodo('score:defense:'.$no);
            $this->notifyCompany($c, '投诉裁定：'.($ruling === 'PARTIAL' ? '部分成立' : '成立'), (string) $in['note']);
            app(Notifier::class)->notify('score.complaint_ruled', app(Reviews::class)->partnerTo((int) $c->subject_id), ['title' => '投诉裁定：'.($ruling === 'PARTIAL' ? '部分成立' : '成立'), 'content' => $in['note'].'。你可以在 7 天内申诉（换人复核）。', 'link' => 'partner-center_score?tab=penalties', 'ref' => 'complaint:'.$no], ['inbox', 'sms']);
            PartnerEvents::emit('partner.complaint.ruled', ['subject_id' => (int) $c->subject_id, 'complaint_no' => $no, 'ruling' => $ruling, 'severity' => $severity], 'partner.complaint.ruled:'.$no);

            return $this->get($no);
        });
    }

    public function close(string $no, int $userId, ?string $note): object
    {
        $c = $this->get($no);
        $this->expect($c, ['RULED']);
        $p = DB::table('ps_penalties')->where('source_ref', $no)->first();
        if ($p && $p->status === 'PENDING_FINAL') {
            throw PartnerException::stateConflict('RULED', [], '处罚还在申诉期内，期满后自动结案');
        }
        DB::table('ps_complaints')->where('id', $c->id)->update(['status' => 'CLOSED', 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()]);
        $this->log($no, '结案', 'PLATFORM', $userId, $note);

        return $this->get($no);
    }

    /** 处罚终局：维持 → 状态处罚按规则执行 */
    public function finalizePenalty(object $p, ?int $operatorId = null): void
    {
        if ($p->status !== 'PENDING_FINAL') {
            return;
        }
        DB::table('ps_penalties')->where('id', $p->id)->update(['status' => 'FINAL', 'updated_at' => now()]);
        foreach (S::arr($p->score_event_ids) as $eid) {
            $this->events->setStatus((int) $eid, 'ACTIVE');
        }
        if ($p->status_action !== 'NONE') {
            $this->rules->fireEvent((string) $p->status_action, (int) $p->subject_id, $p->membership_id ? (int) $p->membership_id : null, '处罚单 '.$p->penalty_no.'（'.$p->source_ref.'）终局');
        }
        if ($p->source_ref) {
            DB::table('ps_complaints')->where('complaint_no', $p->source_ref)->whereIn('status', ['RULED', 'APPEALING'])
                ->update(['status' => 'CLOSED', 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()]);
            $this->log((string) $p->source_ref, '处罚终局（维持）', 'SYSTEM', $operatorId, null);
        }
        PartnerEvents::emit('partner.penalty.finalized', ['subject_id' => (int) $p->subject_id, 'penalty_no' => $p->penalty_no, 'status_action' => $p->status_action], 'partner.penalty.finalized:'.$p->penalty_no);
        $this->clearAppealingFlag((int) $p->subject_id);
    }

    /** 申诉成立：撤销扣分、撤销违约账单、结案 */
    public function revokePenalty(object $p, int $userId, string $reason): void
    {
        DB::table('ps_penalties')->where('id', $p->id)->update(['status' => 'REVOKED', 'updated_at' => now()]);
        foreach (S::arr($p->score_event_ids) as $eid) {
            $this->events->revoke((int) $eid, '申诉成立：'.$reason, $userId);
        }
        if ($p->bill_no) {
            $b = DB::table('ps_penalty_bills')->where('bill_no', $p->bill_no)->first();
            if ($b && in_array($b->status, ['FROZEN', 'APPEALING'], true)) {
                app(PenaltyBills::class)->doCancel($b, $userId, '投诉处罚申诉成立');
            } elseif ($b && $b->status === 'PENDING_REVIEW') {
                DB::table('ps_penalty_bills')->where('id', $b->id)->update(['status' => 'REJECTED', 'review_note' => '投诉处罚申诉成立，账单作废', 'updated_at' => now()]);
                app(Notifier::class)->resolveTodo('score:bill:'.$b->bill_no);
            } elseif ($b && $b->status === 'CANCEL_PENDING') {
                // 撤销复核在途、钱仍冻结：申诉成立即直接撤销（裁定人已做出决定），结掉撤销复核待办
                app(PenaltyBills::class)->doCancel($b, $userId, '投诉处罚申诉成立');
                app(Notifier::class)->resolveTodo('score:bill-cancel:'.$b->bill_no);
            } elseif ($b && $b->status === 'EXECUTED') {
                // Y：账单已执行（历史数据或处罚单终局前就执行了）→ 自动发起「执行后撤销」平台双人单 PENALTY_REVERSE，
                // 复核通过后调 billing /penalties/{no}/reverse 原路退回（替代原来只挂人工待办）
                try {
                    // 申诉裁定人在资金审核岗就记为发起人（复核须另一人）；否则系统发起（billing operator = 系统操作账号）
                    $by = $userId > 0 && \App\Modules\Core\Services\DualReview::inReviewPost($userId) ? $userId : 0;
                    $rid = app(PenaltyBills::class)->requestReverse((string) $b->bill_no, $by, '投诉处罚申诉成立（'.$reason.'）');
                    $this->log((string) $p->source_ref, '处罚撤销，违约账单 '.$b->bill_no.' 已执行，已发起执行后撤销复核（审核单 '.$rid.'）', 'SYSTEM', $userId, null, [], 'INTERNAL');
                } catch (\Throwable $e) {
                    report($e);
                    $this->log((string) $p->source_ref, '处罚撤销，但违约账单 '.$b->bill_no.' 执行后撤销发起失败，需平台人工处理', 'SYSTEM', $userId, null, [], 'INTERNAL');
                    foreach (S::platformCompanies() as $pc) {
                        app(Notifier::class)->todo('score.penalty_bill_manual', $pc, null, '处罚已撤销，违约账单需人工处理：'.$b->bill_no, 'platform-manage_partner-complaints?tab=bills&no='.$b->bill_no, null, 'score:bill-manual:'.$b->bill_no);
                    }
                }
            }
        }
        if ($p->source_ref) {
            DB::table('ps_complaints')->where('complaint_no', $p->source_ref)->update(['status' => 'CLOSED', 'closed_at' => now(), 'open_key' => null, 'updated_at' => now()]);
            $this->log((string) $p->source_ref, '伙伴申诉成立，处罚撤销', 'PLATFORM', $userId, $reason);
        }
        $this->clearAppealingFlag((int) $p->subject_id);
    }

    public function clearAppealingFlag(int $sid): void
    {
        $still = DB::table('ps_appeals')->where('subject_id', $sid)->where('status', 'PENDING')->whereIn('target_type', ['PENALTY', 'PENALTY_BILL'])->exists()
            || DB::table('ps_penalty_bills')->where('subject_id', $sid)->where('status', 'APPEALING')->exists();
        if ($still) {
            return;
        }
        foreach (DB::table('pt_memberships')->where('subject_id', $sid)->whereIn('status', ScoreEngine::LIVE)->pluck('id') as $mid) {
            app(PartnerLifecycle::class)->setFlag((int) $mid, 'PENALTY_APPEALING', false, '处罚申诉已结束');
        }
    }

    /** 时效：受理 / 裁定超时升级；申辩超时记录；处罚申诉期满终局 @return array<string,int> */
    public function sla(string|null $key = null): mixed
    {
        $cfg = (array) $this->settings->get('complaint_sla');

        return $key === null ? $cfg : ($cfg[$key] ?? 0);
    }

    public function tick(): array
    {
        $n = ['escalated' => 0, 'defense_timeout' => 0, 'finalized' => 0];
        $now = S::now();
        foreach (DB::table('ps_complaints')->whereIn('status', ['SUBMITTED', 'DEFENDING', 'MEDIATING', 'ACCEPTED'])->where('escalated', false)->where('sla_due_at', '<', $now)->limit(200)->get() as $c) {
            DB::table('ps_complaints')->where('id', $c->id)->update(['escalated' => true, 'updated_at' => now()]);
            $this->log($c->complaint_no, '处理超时，已升级给运营主管', 'SYSTEM', null, null);
            foreach (S::platformCompanies() as $pc) {
                app(Notifier::class)->todo('score.complaint_escalated', $pc, null, '投诉处理超时（已升级）：'.$c->complaint_no, 'platform-manage_partner-complaints?no='.$c->complaint_no, null, 'score:escalate:'.$c->complaint_no);
            }
            $n['escalated']++;
        }
        foreach (DB::table('ps_complaints')->where('status', 'DEFENDING')->whereNull('defended_at')->where('defense_due_at', '<', $now)->limit(200)->get() as $c) {
            if (! DB::table('ps_complaint_logs')->where('complaint_no', $c->complaint_no)->where('action', '伙伴申辩超时，视为放弃申辩')->exists()) {
                $this->log($c->complaint_no, '伙伴申辩超时，视为放弃申辩', 'SYSTEM', null, null);
                app(Notifier::class)->resolveTodo('score:defense:'.$c->complaint_no);
                $n['defense_timeout']++;
            }
        }
        foreach (DB::table('ps_penalties')->where('status', 'PENDING_FINAL')->where('appeal_due_at', '<', $now)->limit(200)->get() as $p) {
            $pending = DB::table('ps_appeals')->where('target_type', 'PENALTY')->where('target_id', $p->penalty_no)->where('status', 'PENDING')->exists();
            if (! $pending) {
                $this->finalizePenalty($p);
                $n['finalized']++;
            }
        }

        return $n;
    }

    public function log(string $no, string $action, string $actorType, ?int $actorId, ?string $content, array $attachments = [], string $visibility = 'ALL'): void
    {
        DB::table('ps_complaint_logs')->insert(['complaint_no' => $no, 'action' => mb_substr($action, 0, 64), 'actor_type' => $actorType, 'actor_id' => $actorId,
            'content' => $content, 'attachments' => S::json($attachments), 'visibility' => $visibility, 'created_at' => now()]);
    }

    private function notifyCompany(object $c, string $title, string $content): void
    {
        if (! $c->client_company_id) {
            return;
        }
        $to = [['company_id' => (int) $c->client_company_id, 'role' => 'super_admin']];
        if ($c->complainant_user_id) {
            $to[] = ['company_id' => (int) $c->client_company_id, 'user_id' => (int) $c->complainant_user_id];
        }
        app(Notifier::class)->notify('score.complaint_update', $to, ['title' => $title, 'content' => $content, 'link' => 'service-provider_feedback?tab=complaints&no='.$c->complaint_no,
            // 外发箱把 10 分钟内 ref 相同的合并成一条、只留第一条的内容。同一张单的每一步都要告诉企业，所以 ref 带上内容；内容一样的仍然合并
            'ref' => 'complaint:'.$c->complaint_no.':'.substr(md5($title."\n".$content), 0, 12)]);
    }

    private function ownByCompany(int $companyId, string $no): object
    {
        $c = DB::table('ps_complaints')->where('complaint_no', $no)->where('client_company_id', $companyId)->first();
        if ($c === null) {
            throw PartnerException::notFound('投诉单不存在');
        }

        return $c;
    }

    public function ownedByCompany(int $companyId, string $no): object
    {
        return $this->ownByCompany($companyId, $no);
    }

    /** 按读到的状态改：期间被别人改过就报状态冲突，不覆盖别人的结果 */
    private function move(object $c, array $to, array $allowed): void
    {
        if (DB::table('ps_complaints')->where('id', $c->id)->where('status', $c->status)->update($to) === 0) {
            throw PartnerException::stateConflict((string) DB::table('ps_complaints')->where('id', $c->id)->value('status'), $allowed);
        }
    }

    private function expect(object $c, array $allowed): void
    {
        if (! in_array($c->status, $allowed, true)) {
            throw PartnerException::stateConflict((string) $c->status, $allowed);
        }
    }

    /** @param 'company'|'partner'|'admin' $as */
    /** @param array{0:string,1:int}|null $viewer 企业端 [角色, 用户]，给出 can_act 让前端按权限显示撤诉 / 调解 / 补充按钮 */
    public function view(object $c, string $as, bool $withLogs = false, ?array $viewer = null): array
    {
        $out = [
            'complaint_no' => $c->complaint_no, 'subject_id' => (int) $c->subject_id, 'partner_name' => S::subjectName((int) $c->subject_id),
            'membership_id' => $c->membership_id ? (int) $c->membership_id : null,
            'client_company_id' => $as === 'partner' ? null : ($c->client_company_id ? (int) $c->client_company_id : null),
            'client_name' => $c->client_company_id ? S::companyName((int) $c->client_company_id) : null,
            'relation_type' => $c->relation_type, 'relation_ref' => $c->relation_ref, 'type' => $c->type, 'type_name' => self::TYPES[$c->type][0] ?? $c->type,
            'severity' => $c->severity, 'content' => $c->content, 'evidence' => S::arr($c->evidence), 'status' => $c->status, 'ruling' => $c->ruling,
            'ruling_note' => $c->ruling_note, 'sla_due_at' => S::iso($c->sla_due_at), 'escalated' => (bool) $c->escalated,
            'defense_due_at' => S::iso($c->defense_due_at), 'appeal_due_at' => S::iso($c->appeal_due_at), 'created_at' => S::iso($c->created_at), 'closed_at' => S::iso($c->closed_at),
        ];
        if ($as === 'admin') {
            $out['handler_id'] = $c->handler_id ? (int) $c->handler_id : null;
            $out['ruled_by'] = $c->ruled_by ? (int) $c->ruled_by : null;
            $out['needs_evidence'] = (bool) $c->needs_evidence;
            $out['snapshot'] = S::arr($c->snapshot);
        }
        if ($as === 'company' && $viewer !== null) {
            $out['can_act'] = self::canCompanyAct($c, $viewer[0], $viewer[1]);
        }
        if ($withLogs) {
            $vis = match ($as) { 'company' => ['ALL', 'COMPANY'], 'partner' => ['ALL', 'PARTNER'], default => ['ALL', 'COMPANY', 'PARTNER', 'INTERNAL'] };
            $out['logs'] = DB::table('ps_complaint_logs')->where('complaint_no', $c->complaint_no)->whereIn('visibility', $vis)->orderBy('id')->get()
                ->map(fn ($l) => ['action' => $l->action, 'actor_type' => $l->actor_type, 'content' => $l->content, 'attachments' => S::arr($l->attachments), 'created_at' => S::iso($l->created_at)])->all();
            $p = DB::table('ps_penalties')->where('source_ref', $c->complaint_no)->first();
            $out['penalty'] = $p ? self::penaltyView($p) : null;
        }

        return $out;
    }

    public static function penaltyView(object $p): array
    {
        return ['penalty_no' => $p->penalty_no, 'subject_id' => (int) $p->subject_id, 'membership_id' => $p->membership_id ? (int) $p->membership_id : null,
            'source' => $p->source, 'source_ref' => $p->source_ref, 'score_event_ids' => array_map('intval', S::arr($p->score_event_ids)), 'status_action' => $p->status_action,
            'bill_no' => $p->bill_no, 'appeal_due_at' => S::iso($p->appeal_due_at), 'status' => $p->status, 'created_at' => S::iso($p->created_at)];
    }
}
