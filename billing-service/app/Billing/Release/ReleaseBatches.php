<?php

namespace App\Billing\Release;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/** 批次：冻结批只是记录，清除批要双人批准（契约 67 §5）。真正删数据的执行部分在三期，这里没有。 */
class ReleaseBatches
{
    private const APPROVED_HOURS = 48;

    private const DRAFT_DAYS = 7;

    public function __construct(
        private readonly ReleaseRules $rules,
        private readonly ReleaseCases $cases,
        private readonly ReleaseHolds $holds,
        private readonly ReleaseGates $gates,
    ) {}

    /** 到日冻结。$execute=false 只列清单，什么都不改 @return array<string, mixed> */
    public function freeze(bool $execute): array
    {
        $due = $this->cases->dueToFreeze();
        $max = (int) ($this->rules->active()?->config['batch.freeze_max'] ?? 0);
        $missing = array_values(array_filter([
            $execute ? null : '没带 --execute',
            ...$this->gates->freezeMissing(),
            app(Runtime::class)->blocked(),
        ]));
        $executed = $missing === [];
        $items = [];
        foreach (array_slice($due, 0, $max) as $c) {
            // 每一家之前都重新问一次：中途有人按了暂停或关了闸门，后面的都不再停用
            if ($missing === [] && ($why = app(Runtime::class)->blocked() ?? $this->gates->freezeMissing()[0] ?? null) !== null) {
                $missing = ['中途停下：'.$why];
            }
            if ($missing !== []) {
                $h = $this->holds->check($c);
                $items[] = ['case_id' => (int) $c->id, 'company_id' => (int) $c->company_id, 'result' => ReleaseHolds::blocks($h, 'FREEZE') ? 'WOULD_SKIP' : 'WOULD_FREEZE', 'holds' => array_column($h, 'code')];

                continue;
            }
            $r = $this->cases->freeze((int) $c->id);
            $items[] = ['case_id' => (int) $c->id, 'company_id' => (int) $c->company_id, 'result' => $r['ok'] ? 'FROZEN' : 'SKIPPED', 'holds' => array_column($r['holds'], 'code')];
        }
        $out = ['due' => count($due), 'max' => $max, 'executed' => $executed, 'missing' => $missing, 'items' => $items];
        if ($executed && $items !== []) {
            $this->insert('FREEZE', 'DONE', $items, $out);
        }

        return $out;
    }

    /** 今天够条件清除的，出一批待批准的名单。已有没办完的清除批就不再出 @return array<string, mixed> */
    public function planPurge(): array
    {
        $this->expire();
        $open = DB::table('rel_batches')->where('kind', 'PURGE')->whereIn('status', ['DRAFT', 'APPROVED', 'RUNNING', 'PAUSED'])->first();
        if ($open !== null) {
            return ['created' => false, 'reason' => '还有没办完的批次 '.$open->batch_no, 'items' => []];
        }
        if (($why = app(Runtime::class)->blocked()) !== null) {
            return ['created' => false, 'reason' => $why, 'items' => []];
        }
        $max = (int) ($this->rules->active()?->config['batch.purge_max'] ?? 0);
        $items = [];
        $due = DB::table('rel_cases')->where('scope', 'COMPANY')->where('status', 'KEPT')->whereNull('paused_at')->where('manual_required', false)
            ->whereDate('keep_until', '<', Day::today())->orderBy('keep_until')->orderBy('id')->get();
        foreach ($due as $c) {
            if (count($items) >= $max) {
                break;
            }
            if (! ReleaseHolds::blocks($this->holds->check($c), 'PURGE')) {
                $items[] = ['case_id' => (int) $c->id, 'company_id' => (int) $c->company_id, 'version' => (int) $c->version];
            }
        }
        if ($items === []) {
            return ['created' => false, 'reason' => $due->isEmpty() ? '没有到日的' : '到日的都被挡住了', 'items' => []];
        }

        return ['created' => true, 'batch_id' => $this->insert('PURGE', 'DRAFT', $items, null), 'reason' => null, 'items' => $items];
    }

    /** custops 双人批完后调。前提不全、名单变过、过期了，都批不下来 */
    public function approve(int $id, int $requestId, int $submittedBy, int $approvedBy): object
    {
        Runtime::twoPersons($submittedBy, $approvedBy);
        $this->expire();

        return DB::transaction(function () use ($id, $requestId, $submittedBy, $approvedBy): object {
            $b = DB::table('rel_batches')->where('id', $id)->lockForUpdate()->first();
            if ($b === null) {
                throw BillingException::notFound('没有这个批次');
            }
            if ((int) $b->request_id === $requestId && $b->status === 'APPROVED') {
                return $b;
            }
            if ($b->kind !== 'PURGE' || $b->status !== 'DRAFT') {
                throw BillingException::conflict('RELEASE_STATE', '这个批次现在不能批准');
            }
            $missing = $this->gates->missing();
            if ($missing !== []) {
                throw BillingException::conflict('RELEASE_GATES', '清除的前提还不满足，不能批准：'.implode('；', $missing), ['missing' => $missing]);
            }
            $items = (array) json_decode((string) $b->items, true);
            if (self::hash($items) !== $b->items_hash) {
                throw BillingException::conflict('RELEASE_BATCH_CHANGED', '名单和生成时不一样，请重新出批次');
            }
            foreach ($items as $i) {
                $c = DB::table('rel_cases')->where('id', $i['case_id'])->first();
                if ($c === null || $c->status !== 'KEPT' || (int) $c->version !== (int) $i['version'] || $c->paused_at !== null) {
                    throw BillingException::conflict('RELEASE_BATCH_CHANGED', '名单里有企业的状态变了，请重新出批次', ['company_id' => $i['company_id']]);
                }
            }
            DB::table('rel_batches')->where('id', $id)->update([
                'status' => 'APPROVED', 'request_id' => $requestId, 'approved_at' => now(), 'expires_at' => now()->addHours(self::APPROVED_HOURS), 'updated_at' => now(),
            ]);
            Events::add(0, 'BATCH_APPROVED', null, null, ['batch_id' => $id, 'submitted_by' => $submittedBy], 'user:'.$approvedBy);

            return DB::table('rel_batches')->where('id', $id)->first();
        });
    }

    public function expire(): void
    {
        DB::table('rel_batches')->where('status', 'APPROVED')->where('expires_at', '<', now())->update(['status' => 'EXPIRED', 'updated_at' => now()]);
        DB::table('rel_batches')->where('status', 'DRAFT')->where('created_at', '<', now()->subDays(self::DRAFT_DAYS))->update(['status' => 'EXPIRED', 'updated_at' => now()]);
    }

    /** @param list<array<string, mixed>> $items @param array<string, mixed>|null $report */
    private function insert(string $kind, string $status, array $items, ?array $report): int
    {
        return DB::transaction(static function () use ($kind, $status, $items, $report): int {
            DB::table('rel_runtime')->where('id', 1)->lockForUpdate()->first();
            $prefix = ($kind === 'PURGE' ? 'RP' : 'RF').Day::now()->format('Ymd').'-';
            $no = $prefix.str_pad((string) (DB::table('rel_batches')->where('batch_no', 'like', $prefix.'%')->count() + 1), 2, '0', STR_PAD_LEFT);

            return (int) DB::table('rel_batches')->insertGetId([
                'batch_no' => $no, 'kind' => $kind, 'status' => $status, 'items' => json_encode($items, JSON_UNESCAPED_UNICODE), 'items_hash' => self::hash($items),
                'report' => $report === null ? null : json_encode($report, JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    /** 只看编号和版本，不受数据库里键的顺序影响 @param list<array<string, mixed>> $items */
    private static function hash(array $items): string
    {
        return hash('sha256', implode('|', array_map(static fn (array $i): string => $i['case_id'].':'.$i['company_id'].':'.($i['version'] ?? ''), $items)));
    }
}
