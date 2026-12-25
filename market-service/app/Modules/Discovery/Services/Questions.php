<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Discovery\Support\Text;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 问答（M1 §5.7，开关 MARKET_QA_ENABLED）：登录企业都能提问；主人与已购企业能回答；
 * 主人 48 小时未答 → market.qa.response_timeout（一题只发一次，伙伴商品才发；自营不进伙伴评分）。
 */
final class Questions
{
    public const OWNER_SLA_HOURS = 48;

    public function __construct(private readonly Outbox $outbox, private readonly Notifier $notifier, private readonly Reviews $reviews) {}

    public function ask(array $p, int $companyId, int $userId, string $content): array
    {
        if ((int) $p['owner_company_id'] === $companyId) {
            throw MarketException::validation(['content' => ['不能向自己的商品提问']]);
        }
        $hits = Text::moderate($content);
        $id = (int) DB::table('mks_questions')->insertGetId(['product_id' => $p['id'], 'owner_partner_id' => (int) $p['owner_partner_id'], 'company_id' => $companyId, 'user_id' => $userId,
            'content' => $content, 'status' => $hits === [] ? 'PUBLISHED' : 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        if ($hits === []) {
            $this->notifyOwner($p, '你的商品有新提问', $id);
        } else {
            $this->reviews->platformTodo('market.feedback', '有提问待人审', '/platform-manage/market-feedback?question='.$id, 'mks:question:'.$id);
        }

        return $this->shape($id);
    }

    /** @param bool $isOwner 由调用方按可信头推导（伙伴主体 = 商品主人，或平台自营时的平台管理员） */
    public function answer(int $questionId, int $companyId, int $userId, string $content, bool $isOwner): array
    {
        $q = DB::table('mks_questions')->where('id', $questionId)->where('status', 'PUBLISHED')->first() ?? throw MarketException::notFound('问题不存在');
        if (! $isOwner && ! in_array((int) $q->product_id, Search::ownedIds($companyId), true)) {
            throw MarketException::staffForbidden('只有商品主人和已购企业能回答');
        }
        if (Text::moderate($content) !== []) {
            throw MarketException::validation(['content' => ['回答里不能留联系方式或敏感内容']]);
        }
        $id = (int) DB::table('mks_answers')->insertGetId(['question_id' => $questionId, 'company_id' => $companyId, 'user_id' => $userId, 'is_owner' => $isOwner,
            'content' => $content, 'status' => 'PUBLISHED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mks_questions')->where('id', $questionId)->increment('answer_count', 1, $isOwner && $q->owner_answered_at === null ? ['owner_answered_at' => now()] : []);

        return ['id' => $id, 'question_id' => $questionId, 'is_owner' => $isOwner];
    }

    public function list(int $productId, int $page, int $size): array
    {
        $q = DB::table('mks_questions')->where('product_id', $productId)->where('status', 'PUBLISHED');
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage($page, $size)->pluck('id')->map(fn ($id) => $this->shape((int) $id))->all();

        return ['total' => $total, 'page' => $page, 'size' => $size, 'items' => $items];
    }

    public function shape(int $id): array
    {
        $q = DB::table('mks_questions')->where('id', $id)->first() ?? throw MarketException::notFound('问题不存在');
        $answers = DB::table('mks_answers')->where('question_id', $id)->where('status', 'PUBLISHED')->orderByDesc('is_owner')->orderBy('id')->limit(50)
            ->get(['id', 'is_owner', 'content', 'created_at'])->map(fn ($a) => ['id' => (int) $a->id, 'is_owner' => (bool) $a->is_owner, 'content' => $a->content, 'created_at' => (string) $a->created_at])->all();

        return ['id' => (int) $q->id, 'product_id' => (int) $q->product_id, 'content' => $q->content, 'status' => $q->status, 'answer_count' => (int) $q->answer_count,
            'owner_answered' => $q->owner_answered_at !== null, 'answers' => $answers, 'created_at' => (string) $q->created_at];
    }

    /** 平台：问答审核 approve / hide / restore */
    public function moderate(int $id, string $action): array
    {
        $map = ['approve' => ['PENDING', 'PUBLISHED'], 'hide' => ['PUBLISHED', 'HIDDEN'], 'restore' => ['HIDDEN', 'PUBLISHED']];
        [$from, $to] = $map[$action] ?? throw MarketException::validation(['action' => ['只能是 approve / hide / restore']]);
        $q = DB::table('mks_questions')->where('id', $id)->first() ?? throw MarketException::notFound('问题不存在');
        if (DB::table('mks_questions')->where('id', $id)->where('status', $from)->update(['status' => $to, 'updated_at' => now()]) === 0) {
            throw MarketException::stateConflict((string) $q->status, [$from]);
        }
        $action === 'approve' && $this->notifier->resolveTodo('mks:question:'.$id);

        return $this->shape($id);
    }

    /** 主人 48h 未答 → 评分事件（只发一次）。审核中（PENDING）的问题不计时：从发布起算会更准，这里用 created_at 近似，人审 SLA 远小于 48h */
    public function sweepTimeouts(): int
    {
        $due = DB::table('mks_questions')->where('status', 'PUBLISHED')->where('owner_partner_id', '>', 0)->whereNull('owner_answered_at')->whereNull('timeout_emitted_at')
            ->where('created_at', '<=', Clock::now()->subHours(self::OWNER_SLA_HOURS))->limit(500)->get();
        $n = 0;
        foreach ($due as $q) {
            if (DB::table('mks_questions')->where('id', $q->id)->whereNull('timeout_emitted_at')->update(['timeout_emitted_at' => now()]) === 0) {
                continue;
            }
            $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => 'mb:market.qa.response_timeout:'.$q->id, 'type' => 'market.qa.response_timeout', 'payload' => [
                'subject_id' => (int) $q->owner_partner_id, 'product_id' => (int) $q->product_id, 'question_id' => (int) $q->id, 'asked_at' => (string) $q->created_at,
                'occurred_at' => now()->toIso8601String()]], 'pe:market.qa.response_timeout:'.$q->id);
            $n++;
        }

        return $n;
    }

    private function notifyOwner(array $p, string $title, int $questionId): void
    {
        if ((int) $p['owner_company_id'] > 0) {
            $this->notifier->notify('market.qa.asked', [['company_id' => (int) $p['owner_company_id'], 'role' => 'SUPER_ADMIN']],
                ['title' => $title, 'content' => '商品「'.$p['title'].'」收到新提问，请在 48 小时内回答', 'link' => '/partner/market/products/'.$p['id'].'?tab=qa', 'ref' => 'mks:q:'.$questionId]);
        }
    }
}
