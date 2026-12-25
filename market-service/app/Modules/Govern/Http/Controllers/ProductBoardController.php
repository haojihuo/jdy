<?php

namespace App\Modules\Govern\Http\Controllers;

use App\Http\Middleware\MarketContext;
use App\Modules\Catalog\Http\Controllers\AdminCatalogController;
use App\Modules\Govern\Services\Actions;
use App\Modules\Govern\Services\Appeals;
use App\Modules\Govern\Services\Emergency;
use App\Modules\Govern\Services\GovernNotifier;
use App\Modules\Govern\Services\ProductBoard;
use App\Modules\Govern\Services\ProductDeletion;
use App\Modules\Govern\Services\ProductHolds;
use App\Modules\Govern\Services\ProductRequests;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 平台「商品管理」：/api/v1/market/admin/product-board（契约 61 §4.1、§4.2、§5） */
final class ProductBoardController extends Controller
{
    /** 同一商品发给伙伴的通知，一小时最多几条 */
    private const NOTIFY_PER_HOUR = 5;

    public function __construct(private readonly ProductBoard $board, private readonly ProductDeletion $deletion) {}

    public function index(Request $r): JsonResponse
    {
        return Api::ok($this->board->list($r));
    }

    public function facets(): JsonResponse
    {
        return Api::ok($this->board->facets());
    }

    public function owners(Request $r): JsonResponse
    {
        return Api::ok(['items' => $this->board->owners((string) $r->query('q', ''))]);
    }

    public function show(Request $r, int $id, ProductRequests $requests, Appeals $appeals): JsonResponse
    {
        $p = $this->find($id);
        $me = MarketContext::userId($r);
        $base = app(AdminCatalogController::class)->product($id)->getData(true)['data'];
        unset($base['status_log']);
        $rv = DB::table('mkt_dual_reviews')->where('product_id', $id)->orderByDesc('id')->limit(30)->get();

        return Api::ok(['row' => $this->board->rows([$p])[0], 'holds' => DB::table('mkt_product_holds')->where('product_id', $id)->orderByDesc('id')->limit(30)->get()->map(fn ($h) => ProductHolds::shape($h))->all(),
            'appeals' => DB::table('mkt_product_appeals')->where('product_id', $id)->orderByDesc('id')->limit(30)->get()->map(fn ($a) => $appeals->shape($a, $me))->all(),
            'reviews' => $rv->map(fn ($v) => $requests->shape($v, $me))->all(), 'operations' => $this->operations($id, $rv->pluck('id')->all()), 'impact' => $this->deletion->impact($id)] + $base);
    }

    public function deleteImpact(int $id): JsonResponse
    {
        $this->find($id);

        return Api::ok($this->deletion->impact($id));
    }

    public function delete(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason' => 'required|string|max:500', 'confirm_title' => 'nullable|string|max:255']);

        return Api::ok($this->deletion->deleteOwn($r, $id, $this->reason($b['reason']), $b['confirm_title'] ?? null));
    }

    public function restore(Request $r, int $id): JsonResponse
    {
        $b = $r->validate(['reason' => 'required|string|max:500']);

        return Api::ok($this->deletion->restoreOwn($r, $id, $this->reason($b['reason'])));
    }

    public function emergencyPause(Request $r, int $id, Emergency $emergency): JsonResponse
    {
        $b = $r->validate(['reason_code' => 'required|string|max:32', 'reason' => 'required|string|max:500', 'follow_action' => 'required|string|max:48', 'level' => 'nullable|string|max:12', 'internal_note' => 'nullable|string|max:500', 'evidence' => 'nullable|array|max:9']);

        return Api::ok($emergency->start($r, $id, $b));
    }

    /** 给伙伴发一条站内信（纯文本）。同样的内容 10 分钟内只发一次，一小时最多 5 条 */
    public function notifyPartner(Request $r, int $id, GovernNotifier $notify, AuditLogger $audit): JsonResponse
    {
        $b = $r->validate(['content' => 'required|string|min:2|max:500']);
        $content = trim($b['content']);
        if (mb_strlen($content) < 2) {
            throw MarketException::validation(['content' => ['至少写 2 个字']], '至少写 2 个字');
        }

        return DB::transaction(function () use ($r, $id, $content, $notify, $audit) {
            $p = ProductDeletion::lock($id); // 连点两次：第二次等第一次写完再数
            if ((int) $p->owner_partner_id <= 0) {
                throw MarketException::stateConflict((string) $p->status, [], '平台自己的商品没有伙伴可以通知');
            }
            $sent = DB::table('mkt_notifications')->where('event', 'govern.partner.message')->where('company_id', $p->owner_company_id)->where('ref', 'like', 'gmsg:'.$id.':%')->where('created_at', '>', Clock::ts(Clock::now()->subHour()));
            $ref = 'gmsg:'.$id.':'.substr(sha1($content), 0, 12);
            if ((clone $sent)->where('ref', 'like', $ref.'%')->where('created_at', '>', Clock::ts(Clock::now()->subMinutes(10)))->exists()) {
                return Api::ok(['sent' => true, 'already' => true]);
            }
            if ($sent->count() >= self::NOTIFY_PER_HOUR) {
                throw new MarketException('TOO_MANY_REQUESTS', '这个商品一小时内已经发过 '.self::NOTIFY_PER_HOUR.' 条，请稍后再发', 429);
            }
            $notify->owner($p, 'govern.partner.message', '平台就商品「'.$p->title.'」给您的通知', $content, $ref.':'.Clock::now()->format('YmdHis'));
            $audit->log($r, 'govern.partner.message', 'product', $id, null, ['content' => $content]);

            return Api::ok(['sent' => true, 'already' => false]);
        });
    }

    /** 状态日志 + 审计日志，按时间倒序 @param list<int> $reviewIds */
    private function operations(int $id, array $reviewIds): array
    {
        $log = DB::table('mkt_product_status_log')->where('product_id', $id)->orderByDesc('id')->limit(50)->get()->map(fn ($x) => ['type' => 'status', 'id' => 's'.$x->id, 'at' => (string) $x->created_at, 'operator_id' => $x->operator_id !== null ? (int) $x->operator_id : null,
            'action' => 'status', 'from' => $x->from, 'to' => $x->to, 'from_text' => $this->text($x->from, $x->version_id), 'to_text' => $this->text($x->to, $x->version_id), 'version_id' => $x->version_id !== null ? (int) $x->version_id : null, 'reason' => $x->reason]);
        $aud = DB::table('mkt_audit_logs')->where(fn ($w) => $w->where(fn ($a) => $a->where('target_type', 'product')->where('target_id', (string) $id))
            ->orWhere(fn ($a) => $a->where('target_type', 'dual_review')->whereIn('target_id', array_map('strval', $reviewIds))))->orderByDesc('id')->limit(50)->get()
            ->map(fn ($x) => ['type' => 'audit', 'id' => 'a'.$x->id, 'at' => (string) $x->created_at, 'operator_id' => (int) $x->actor_user_id, 'action' => $x->action, 'before' => Clock::decode($x->before), 'after' => Clock::decode($x->after), 'reason' => $x->reason]);

        return $log->concat($aud)->sortByDesc('at')->values()->take(80)->all();
    }

    private function text(?string $s, mixed $versionId): ?string
    {
        return $s === null || $versionId !== null ? $s : ($s === 'DELETED' ? '已删除' : Actions::status($s));
    }

    private function find(int $id): object
    {
        return DB::table('mkt_products')->where('id', $id)->first() ?? throw MarketException::productNotFound();
    }

    private function reason(string $s): string
    {
        return trim($s) !== '' ? trim($s) : throw MarketException::validation(['reason' => ['请填写原因']], '请填写原因');
    }
}
