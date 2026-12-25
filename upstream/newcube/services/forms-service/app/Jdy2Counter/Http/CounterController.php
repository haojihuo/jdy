<?php

namespace App\Jdy2Counter\Http;

use App\Http\Controllers\Controller;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Jdy2Billing\BillingClient;
use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\BillingGate;
use App\Jdy2Counter\CounterAudit;
use App\Jdy2Counter\CounterBook;
use App\Jdy2Counter\CounterCalc;
use App\Jdy2Counter\CounterConfig;
use App\Jdy2Counter\CounterForm;
use App\Jdy2Counter\CounterGuard;
use App\Jdy2Counter\CounterNotifier;
use App\Jdy2Counter\CounterRejected;
use App\Jdy2Counter\CounterRules;
use App\Jdy2Counter\CounterTables;
use App\Jdy2Counter\Dec;
use App\Jdy2Io\OrgDirectory;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;

/**
 * jdy2 overlay 新增文件：「自动加减」的设置接口（/api/v1/forms/counters/*），只给网关调。
 *
 * 网关已经查过：登录、企业管理员、表单设计器维护权限。它把这个人能搭建的系统号放在 X-Jdy2-Designable 里，
 * 规则的来源表和被改的表都要在里面；没有这个头一律不给（只有 active 例外，它只回有没有）。
 */
class CounterController extends Controller
{
    public const MAX_RULES = 50;

    private const PREVIEW = 500;

    private const REASONS = ['submit' => '提交', 'edit' => '修改', 'delete' => '删除', 'restore' => '恢复', 'opening' => '起点', 'correct' => '校正'];

    private int $company = 0;

    private int $user = 0;

    /** @var list<int> */
    private array $designable = [];

    private string $conn = TenantConnectionManager::MYSQL_CONNECTION;

    public function active(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            return ['active' => CounterGuard::activeRule($this->company, $this->conn, (int) $r->query('system_id'), (int) $r->query('column_id')) !== ''];
        }, false);
    }

    public function meta(Request $r): JsonResponse
    {
        return $this->run($r, fn (): array => $this->config()->meta($this->source($r), CounterBook::mode($this->company)));
    }

    public function index(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            [$sys, $col] = [(int) $r->query('system_id'), (int) $r->query('column_id')];
            $this->may($sys);
            $rows = CounterTables::orNone(fn (): array => $this->t(CounterTables::RULES)->where('system_id', $sys)->where('column_id', $col)->orderBy('id')->get()->all(), []);

            return ['items' => array_map($this->present(...), $rows)];
        });
    }

    public function store(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            $in = $this->input($r);
            $src = $this->source($r);
            $this->plan();
            if ($src->isFlow) {
                throw new \InvalidArgumentException('流程表单暂不支持自动加减，后续开放');
            }
            [$config, $fields] = $this->config()->compile($src, $in['config'], $in['limits']);
            CounterTables::ensure($this->conn);
            $rules = $this->rules();
            $id = DB::connection($this->conn)->transaction(function () use ($rules, $src, $in, $config, $fields): int {
                if ($this->t(CounterTables::RULES)->lockForUpdate()->count() >= self::MAX_RULES) {
                    throw new \InvalidArgumentException('每家企业最多 '.self::MAX_RULES.' 条自动加减规则');
                }

                return $rules->create($this->conn, $src->systemId, $src->columnId, $in['name'], $this->config()->register($this->conn, $config, $fields), $this->user);
            });

            return ['rule' => $this->present($this->rule($id))];
        });
    }

    public function update(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($r, $id): array {
            $in = $this->input($r);
            $rule = $this->rule($id);
            $src = $this->form($rule);
            [$config, $fields] = $this->config()->compile($src, $in['config'], $in['limits']);
            CounterTables::ensure($this->conn);
            DB::connection($this->conn)->transaction(fn () => $this->rules()->update($this->conn, $id, $this->config()->register($this->conn, $config, $fields), $this->user, $in['name'], $in['version']));

            return ['rule' => $this->present($this->rule($id))];
        });
    }

    public function destroy(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($id): array {
            $this->rule($id);
            $this->rules()->delete($this->company, $this->conn, $id);

            return ['ok' => true];
        });
    }

    /** 拿一张真实的单子算一遍，什么都不改 */
    public function trial(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($r, $id): array {
            $rule = $this->rule($id);
            [$sys, $col] = [(int) $rule->system_id, (int) $rule->column_id];
            $rec = strtolower((string) $r->input('record_id'));
            $doc = $this->record($sys, $rec);
            if ($doc === null || (int) ($doc['column_id'] ?? 0) !== $col || ($doc['status'] ?? '') === 'deleted') {
                throw new \InvalidArgumentException('找不到这张单，请重新选');
            }
            [$rules, $fields] = $this->book()->load($this->conn, [$id => (int) $rule->version]);
            try {
                $want = CounterCalc::run($rules, $fields, $rec, (array) ($doc['root_values'] ?? []), $this->lines($sys, $rec))['amounts'];
                $this->book()->assertTargets($this->conn, $want, [], $fields, [], $rec);
            } catch (CounterRejected $e) {
                return ['message' => '这张单按规则不能提交：'.$e->getMessage(), 'items' => []];
            }
            $items = [];
            foreach ($want as $k => $n) {
                [, $f, $target] = explode(':', $k);
                $field = $fields[(int) $f];
                $doc = $this->record((int) $field->system_id, $target);
                $b = $this->t(CounterTables::BALANCES)->where(['field_id' => $f, 'record_id' => $target])->first();
                $now = $b !== null && (int) $b->seq > 0 && (int) $field->controlled === 1 ? (string) $b->value : (Dec::parse(($doc['root_values'] ?? [])[$field->code] ?? null) ?? '0');
                $after = Dec::add($now, $n);
                $bad = $this->beyond($field, $after, Dec::cmp($n, '0') < 0);
                $items[] = ['target_title' => $this->title((int) $field->system_id, (int) $field->column_id, $doc), 'field_label' => (string) $field->label, 'now' => Dec::show($now), 'delta' => Dec::show($n), 'after' => Dec::show($after),
                    'ok' => $bad === '' || $field->on_exceed === 'none', 'message' => $bad === '' ? '' : $bad.['block' => '，会拦住不让提交', 'warn' => '，会照常提交并提醒管理员', 'none' => ''][$field->on_exceed]];
            }

            return ['message' => $items === [] ? '这张单不符合规则的条件，或者数量是 0，不会加减' : '这只是照这张单算一遍，没有真的改数', 'items' => $items];
        });
    }

    public function enable(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($r, $id): array {
            $rule = $this->rule($id);
            if (CounterBook::mode($this->company) !== 'on') {
                throw new CounterRejected(CounterRejected::PAUSED, '自动加减正在维护，暂时不能启用规则');
            }
            $src = $this->form($rule);
            if ($src->isFlow) {
                throw new \InvalidArgumentException('流程表单暂不支持自动加减，后续开放');
            }
            // 停用期间表单可能改过：按现在的样子重新核对一遍
            [$config, $fields] = $this->config()->compile($src, CounterConfig::forPage($this->stored($rule), $this->fields($rule)), []);
            $given = [];
            if ($r->input('opening') === 'given') {
                $given = $this->given($rule, (array) $r->input('values', []));
            } elseif ($r->input('opening') !== 'current') {
                throw new \InvalidArgumentException('请选择起点用现在的数，还是重新填');
            }
            if ($r->boolean('preview')) {
                return $this->openings($rule);
            }
            $config = $this->config()->register($this->conn, $config, $fields);
            if ($config != $this->stored($rule)) {
                $this->rules()->update($this->conn, $id, $config, $this->user, null, (int) $rule->version);
            }
            $this->rules()->enable($this->company, $this->conn, $id, $this->user, $given);

            return ['rule' => $this->present($this->rule($id))];
        });
    }

    public function disable(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($id): array {
            $rule = $this->rule($id, false);   // 被改的表已经没了、不归他搭建，也要能停
            if ($rule->status === 'opening' && strtotime((string) $rule->updated_at) > time() - 600) {
                throw new CounterRejected(CounterRejected::CONFLICT, '这条规则正在启用，请稍后再试');
            }
            if (in_array($rule->status, ['enabled', 'broken', 'opening'], true)) {
                $this->rules()->disable($this->conn, $id, $this->user);
                app(CounterNotifier::class)->disabled($this->company, $id, (string) $rule->name, OrgDirectory::namesByUserIds($this->conn, [$this->user])[$this->user] ?? '', self::at(time()));
            }

            return ['rule' => $this->present($this->rule($id, false))];
        });
    }

    public function ledger(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            $rule = $this->rule((int) $r->query('rule_id'));
            $limit = min(100, max(1, (int) $r->query('limit', 50)));
            $before = (int) $r->query('before_id');
            $fields = $this->fields($rule);
            $rows = $this->t(CounterTables::LEDGER.' as l')->join(CounterTables::BALANCES.' as b', 'b.id', '=', 'l.balance_id')->whereIn('b.field_id', array_keys($fields))
                ->where(fn ($w) => $w->where('l.rule_id', $rule->id)->orWhere('l.rule_id', 0))->when($before > 0, fn ($q) => $q->where('l.id', '<', $before))
                ->orderByDesc('l.id')->limit($limit + 1)->get(['l.*', 'b.field_id', 'b.record_id'])->all();
            $more = count($rows) > $limit;
            $rows = array_slice($rows, 0, $limit);
            $docs = $this->t(CounterTables::DOCS)->whereIn('id', array_unique(array_column($rows, 'doc_id')))->get()->keyBy('id');
            $names = OrgDirectory::namesByUserIds($this->conn, array_column($rows, 'actor_id'));
            $items = [];
            foreach ($rows as $x) {
                $f = $fields[(int) $x->field_id];
                $d = $docs[$x->doc_id] ?? null;
                $src = $d === null ? null : $this->config()->form((int) $d->system_id, (int) $d->column_id);
                $items[] = ['id' => (int) $x->id, 'balance_id' => (int) $x->balance_id, 'at' => self::at((int) $x->created_ts),
                    'source' => $d === null ? null : ['record_id' => (string) $d->record_id, 'title' => $this->title((int) $d->system_id, (int) $d->column_id, $this->record((int) $d->system_id, (string) $d->record_id)), 'form_name' => $src->name ?? ''],
                    'actor_name' => $names[(int) $x->actor_id] ?? ((int) $x->actor_id > 0 ? '' : '系统'),
                    'target_title' => $this->title((int) $f->system_id, (int) $f->column_id, $this->record((int) $f->system_id, (string) $x->record_id)), 'field_label' => (string) $f->label,
                    'before' => Dec::show(Dec::sub((string) $x->after_value, (string) $x->delta)), 'delta' => Dec::show((string) $x->delta), 'after' => Dec::show((string) $x->after_value),
                    'reason_text' => self::REASONS[$x->reason] ?? '修改', 'note' => (string) $x->note, 'exceeded' => (bool) $x->exceeded];
            }

            return ['items' => $items, 'next_before_id' => $more ? (int) end($rows)->id : null];
        });
    }

    public function reviews(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            $rule = $this->rule((int) $r->query('rule_id'));
            $items = [];
            foreach ($this->reviewing($rule)->orderBy('id')->limit(100)->get() as $d) {
                $p = (array) json_decode((string) $d->plan, true);
                $holds = [];
                foreach ((array) ($p['holds'] ?? []) as $b => [$out, $in]) {
                    $x = $this->t(CounterTables::BALANCES.' as b')->join(CounterTables::FIELDS.' as f', 'f.id', '=', 'b.field_id')->where('b.id', $b)->first(['b.record_id', 'f.system_id', 'f.column_id', 'f.label']);
                    $may = $x !== null && in_array((int) $x->system_id, $this->designable, true);
                    $holds[] = ['target_title' => $may ? $this->title((int) $x->system_id, (int) $x->column_id, $this->record((int) $x->system_id, (string) $x->record_id)) : '', 'field_label' => (string) ($x->label ?? ''),
                        'amount' => Dec::show(Dec::sub((string) $in, (string) $out))];
                }
                $items[] = ['record_id' => (string) $d->record_id, 'title' => $this->title((int) $d->system_id, (int) $d->column_id, $this->record((int) $d->system_id, (string) $d->record_id)),
                    'actor_name' => OrgDirectory::namesByUserIds($this->conn, [(int) ($p['actor'] ?? 0)])[(int) ($p['actor'] ?? 0)] ?? '', 'since' => self::at($d->updated_at), 'message' => (string) $d->note, 'holds' => $holds];
            }

            return ['items' => $items];
        });
    }

    public function balance(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($id): array {
            [$b, $f] = $this->owned($id);

            return ['id' => (int) $b->id, 'title' => $this->title((int) $f->system_id, (int) $f->column_id, $this->record((int) $f->system_id, (string) $b->record_id)), 'field_label' => (string) $f->label,
                'value' => Dec::show((string) $b->value), 'seq' => (int) $b->seq];
        });
    }

    public function correct(Request $r, int $id): JsonResponse
    {
        return $this->run($r, function () use ($r, $id): array {
            $v = $r->validate(['reason' => 'required|string|max:200', 'seq' => 'required|integer|min:0', 'actual' => 'required']);
            $this->owned($id);
            $n = Dec::parse($v['actual']) ?? throw new \InvalidArgumentException('实际的数要填数字');
            $this->rules()->correct($this->company, $this->conn, $id, $n, trim($v['reason']), (int) $v['seq'], $this->user);

            return ['ok' => true];
        });
    }

    /** 核对。先只列出来；apply = true 时把表单上显示的数按账本刷新，账本和流水永远不在这里改 */
    public function reconcile(Request $r): JsonResponse
    {
        return $this->run($r, function () use ($r): array {
            $rule = $this->rule((int) $r->input('rule_id'));
            $items = [];
            $fix = [];
            foreach ($this->fields($rule) as $f) {
                $shown = $this->rules()->shown($this->company, $f);
                foreach (array_chunk(array_map('strval', array_keys($shown)), 500) as $ids) {
                    foreach ($this->t(CounterTables::BALANCES)->where('field_id', $f->id)->where('seq', '>', 0)->whereIn('record_id', $ids)->get() as $b) {
                        $n = Dec::parse($shown[$b->record_id]);
                        if ($n !== null && Dec::cmp($n, (string) $b->value) === 0) {
                            continue;
                        }
                        $fix[(int) $b->id] = ['field' => (int) $f->id, 'record' => (string) $b->record_id, 'value' => (string) $b->value, 'seq' => (int) $b->seq];
                        count($items) < 200 && $items[] = ['kind' => 'shown', 'title' => $this->title((int) $f->system_id, (int) $f->column_id, $this->record((int) $f->system_id, (string) $b->record_id)), 'field_label' => (string) $f->label,
                            'ledger' => Dec::show((string) $b->value), 'shown' => $n === null ? '' : Dec::show($n), 'message' => '表单上显示的数和账本不一样'];
                    }
                }
            }
            foreach (array_slice(CounterAudit::documents($this->company, $this->conn, $rule, fn (string $rec): ?array => $this->record((int) $rule->system_id, $rec), fn (string $rec): array => $this->lines((int) $rule->system_id, $rec)), 0, 200) as [$rec, $why]) {
                $items[] = ['kind' => 'document', 'title' => $this->title((int) $rule->system_id, (int) $rule->column_id, $this->record((int) $rule->system_id, $rec)), 'field_label' => '', 'ledger' => '', 'shown' => '', 'record_id' => $rec, 'message' => $why];
            }
            foreach (CounterAudit::check($this->conn) as $x) {
                $items[] = ['kind' => 'ledger', 'title' => '', 'field_label' => '', 'ledger' => '', 'shown' => '', 'message' => $x];
            }
            $r->boolean('apply') && $this->book()->show($this->company, $this->conn, $fix, true);

            return ['items' => $items, 'fixed' => $r->boolean('apply') ? count($fix) : 0];
        });
    }

    // ---- 内部 ----

    private function run(Request $r, \Closure $fn, bool $designer = true): JsonResponse
    {
        $this->company = (int) $r->headers->get('X-Company-Id', 0);
        $this->user = (int) $r->headers->get('X-User-Id', 0);
        $this->designable = array_values(array_filter(array_map('intval', explode(',', (string) $r->headers->get('X-Jdy2-Designable', '')))));
        $this->config = null;
        if ($this->company <= 0 || $this->user <= 0 || ($designer && $this->designable === [])) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => '没有设置自动加减的权限'], 403);
        }
        if (CounterBook::mode($this->company) === 'off') {
            return $designer ? response()->json(['code' => 'NOT_FOUND', 'message' => '自动加减没有开放'], 404) : response()->json(['active' => false]);
        }
        app(TenantConnectionManager::class)->configureMysql($this->company);
        try {
            return response()->json($fn(), 200, [], JSON_UNESCAPED_UNICODE);
        } catch (CounterRejected $e) {
            return $e->toResponse();
        } catch (CounterDenied $e) {
            return response()->json(['code' => $e->reason, 'message' => $e->getMessage()], 403);
        } catch (ValidationException $e) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $e->validator->errors()->first()], 422);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['code' => 'COUNTER_RULE_INVALID', 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('jdy2.counter.api_failed', ['company_id' => $this->company, 'path' => $r->path(), 'error' => get_class($e).': '.$e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return response()->json(['code' => 'COUNTER_UNAVAILABLE', 'message' => '自动加减暂时不可用，请稍后再试'], 503);
        } finally {
            DB::purge($this->conn);
        }
    }

    private ?CounterConfig $config = null;

    /** 自己新建规则要看套餐，口径和自动生成规则（docgen RuleQuota）一样：套餐里没写这一项的，免费版不行；问不到、企业不受限的不拦 */
    private function plan(): void
    {
        try {
            $ok = BillingGate::feature($this->company, 'f_docgen_custom', $this->user) ?? ((BillingClient::entitlements($this->company)['edition'] ?? null) !== 'FREE');
        } catch (BillingDenied) {
            $ok = false;
        }
        if (! $ok) {
            throw new CounterDenied('自己新建自动加减规则需要基础版或更高版本', 'FEATURE_NOT_IN_PLAN');
        }
    }

    private function config(): CounterConfig
    {
        return $this->config ??= new CounterConfig($this->company, $this->rules(), fn (int $s): bool => in_array($s, $this->designable, true));
    }

    private function rules(): CounterRules
    {
        return app(CounterRules::class);
    }

    private function book(): CounterBook
    {
        return app(CounterBook::class);
    }

    private function t(string $table): \Illuminate\Database\Query\Builder
    {
        return DB::connection($this->conn)->table($table);
    }

    private function may(int $systemId): void
    {
        if (! in_array($systemId, $this->designable, true)) {
            throw new CounterDenied('这张表单所在的系统不在你的搭建范围里');
        }
    }

    private function source(Request $r): CounterForm
    {
        [$sys, $col] = [(int) $r->input('system_id'), (int) $r->input('column_id')];
        $this->may($sys);

        return $this->config()->form($sys, $col) ?? throw new \InvalidArgumentException('找不到这张表单，请先保存表单设计');
    }

    private function form(object $rule): CounterForm
    {
        return $this->config()->form((int) $rule->system_id, (int) $rule->column_id) ?? throw new \InvalidArgumentException('这张表单已经不在了');
    }

    /** 规则；来源表和被改的表都要在他的搭建范围里 */
    private function rule(int $id, bool $targets = true): object
    {
        $rule = CounterTables::orNone(fn () => $this->t(CounterTables::RULES)->where('id', $id)->first(), null) ?? throw new \InvalidArgumentException('这条规则已经不在了，请刷新');
        $this->may((int) $rule->system_id);
        foreach ($targets ? $this->fields($rule) : [] as $f) {
            in_array((int) $f->system_id, $this->designable, true) || throw new CounterDenied('这条规则要改的表不在你的搭建范围里');
        }

        return $rule;
    }

    private function stored(object $rule): array
    {
        return (array) json_decode((string) $this->t(CounterTables::VERSIONS)->where('rule_id', $rule->id)->where('version', $rule->version)->value('config'), true);
    }

    /** @return array<int, object> */
    private function fields(object $rule): array
    {
        return $this->t(CounterTables::FIELDS)->whereIn('id', array_map(static fn (array $l): int => (int) $l['field_id'], (array) $this->stored($rule)['lines']))->get()->keyBy('id')->all();
    }

    /** @return array{0: object, 1: object} 余额、被改的数 */
    private function owned(int $balanceId): array
    {
        $b = CounterTables::orNone(fn () => $this->t(CounterTables::BALANCES)->where('id', $balanceId)->first(), null) ?? throw new \InvalidArgumentException('找不到这个数，请刷新再试');
        $f = $this->t(CounterTables::FIELDS)->where('id', $b->field_id)->first();
        $this->may((int) $f->system_id);

        return [$b, $f];
    }

    /** @return array{name: string, config: array<string, mixed>, limits: list<array<string, mixed>>, version: ?int} */
    private function input(Request $r): array
    {
        $r->validate(['name' => 'required|string|max:50', 'config' => 'required|array', 'limits' => 'sometimes|array|max:20', 'version' => 'sometimes|nullable|integer|min:1'],
            ['name.required' => '请给规则起个名字', 'name.max' => '名字最多 50 个字']);

        return ['name' => trim((string) $r->input('name')), 'config' => (array) $r->input('config'), 'limits' => array_values((array) $r->input('limits', [])), 'version' => $r->filled('version') ? (int) $r->input('version') : null];
    }

    private function present(object $rule): array
    {
        $c = $this->stored($rule);
        $fields = $this->fields($rule);
        $page = CounterConfig::forPage($c, $fields);
        $broken = $rule->status === 'broken' ? '规则出了问题' : '';
        try {
            $any = new CounterConfig($this->company, $this->rules(), static fn (int $s): bool => true);
            $any->compile($any->form((int) $rule->system_id, (int) $rule->column_id) ?? throw new \InvalidArgumentException('这张表单已经不在了'), $page, []);
        } catch (\InvalidArgumentException $e) {
            $broken = $e->getMessage();
        }
        // 要改的表不归他搭建：他能看到有这条规则、能停用，看不到改的是什么、上下限多少，也不说具体坏在哪
        $mine = array_filter($fields, fn (object $f): bool => in_array((int) $f->system_id, $this->designable, true));
        if (count($mine) < count($fields)) {
            foreach ((array) $c['lines'] as $i => $l) {
                isset($mine[(int) $l['field_id']]) || $page['lines'][$i]['field'] = CounterConfig::HIDDEN;
            }
            $broken === '' || $broken = '规则出了问题，请让能搭建两边表单的管理员处理';
        }
        $limits = array_map(static fn (object $f): array => ['field' => (string) $f->field, 'system_id' => (int) $f->system_id, 'column_id' => (int) $f->column_id, 'decimals' => (int) $f->decimals] + CounterConfig::limitOf($f), array_values($mine));

        return ['id' => (int) $rule->id, 'system_id' => (int) $rule->system_id, 'column_id' => (int) $rule->column_id, 'name' => (string) $rule->name, 'config' => $page, 'limits' => $limits,
            'status' => $broken !== '' && $rule->status === 'enabled' ? 'broken' : ($rule->status === 'opening' ? 'disabled' : (string) $rule->status), 'version' => (int) $rule->version, 'broken_reason' => $broken,
            'can_delete' => count($mine) === count($fields) && in_array($rule->status, ['draft', 'disabled', 'broken'], true) && ! $this->t(CounterTables::LEDGER)->where('rule_id', $rule->id)->exists(),
            'review_count' => $this->reviewing($rule)->count(), 'updated_at' => self::at($rule->updated_at)];
    }

    /** 给页面看的时间一律用业务时区；库里存的是服务自己的时区（默认 UTC），不能原样给 */
    private static function at(int|string|null $t): string
    {
        $t = is_string($t) ? strtotime($t) : $t;

        return $t ? (new \DateTimeImmutable('@'.$t))->setTimezone(new \DateTimeZone((string) config('jdy2_formula.timezone', 'Asia/Shanghai') ?: 'Asia/Shanghai'))->format('Y-m-d H:i:s') : '';
    }

    private function reviewing(object $rule): \Illuminate\Database\Query\Builder
    {
        return $this->t(CounterTables::DOCS)->where(['system_id' => $rule->system_id, 'column_id' => $rule->column_id, 'state' => 'review']);
    }

    private function beyond(object $f, string $after, bool $down): string
    {
        return match (true) {
            $down && $f->min_value !== null && Dec::cmp($after, (string) $f->min_value) < 0 => '会低于最低 '.Dec::show((string) $f->min_value),
            ! $down && $f->max_value !== null && Dec::cmp($after, (string) $f->max_value) > 0 => '会超过最高 '.Dec::show((string) $f->max_value),
            default => '',
        };
    }

    /** 启用前给人看的起点 */
    private function openings(object $rule): array
    {
        $items = [];
        $total = 0;
        foreach ($this->fields($rule) as $f) {
            $shown = $this->rules()->shown($this->company, $f);
            $total += count($shown);
            $shown = array_slice($shown, 0, self::PREVIEW - count($items), true);
            $have = (int) $f->controlled !== 1 || $shown === [] ? [] : $this->t(CounterTables::BALANCES)->where('field_id', $f->id)->where('seq', '>', 0)->whereIn('record_id', array_map('strval', array_keys($shown)))->pluck('value', 'record_id')->all();
            foreach ($shown as $rec => $v) {
                $n = isset($have[$rec]) ? (string) $have[$rec] : Dec::parse($v);
                $items[] = ['record_id' => (string) $rec, 'title' => $this->title((int) $f->system_id, (int) $f->column_id, $this->record((int) $f->system_id, (string) $rec)), 'field' => (string) $f->field, 'field_label' => (string) $f->label,
                    'now' => $n === null ? null : Dec::show($n)];
            }
        }

        return ['items' => $items, 'total' => $total];
    }

    /** 重新填的起点 @return array<string, string> 「数:记录」=> 数 */
    private function given(object $rule, array $values): array
    {
        $out = [];
        $by = [];
        foreach ($this->fields($rule) as $f) {
            $by[(string) $f->field][] = $f;
        }
        foreach ($values as $v) {
            $rec = strtolower(is_scalar($v['record_id'] ?? null) ? (string) $v['record_id'] : '');
            $n = Dec::parse($v['value'] ?? null);
            foreach (preg_match('/^[0-9a-f]{24}$/', $rec) === 1 ? ($by[is_scalar($v['field'] ?? null) ? (string) $v['field'] : ''] ?? []) : [] as $f) {
                if ($n === null || Dec::decimals($n) > (int) $f->decimals) {
                    throw new \InvalidArgumentException("「{$f->label}」的起点要填数字，最多 {$f->decimals} 位小数");
                }
                $out[$f->id.':'.$rec] = $n;
            }
        }

        return $out;
    }

    /** @var array<string, array<string, mixed>|null> */
    private array $seen = [];

    private function record(int $systemId, string $id): ?array
    {
        if (preg_match('/^[0-9a-f]{24}$/', $id) !== 1) {
            return null;
        }

        return $this->seen[$this->company.':'.$systemId.':'.$id] ??= app(TenantMongoWriter::class)->findOneById($this->db(), app(AppObjectNames::class)->mongoFormInstances($systemId), $id);
    }

    private function title(int $systemId, int $columnId, ?array $doc): string
    {
        if ($doc === null) {
            return '（记录已经不在了）';
        }
        $t = $this->config()->form($systemId, $columnId)?->title((array) ($doc['root_values'] ?? [])) ?? '';

        return $t !== '' ? $t : '记录 '.substr((string) ($doc['_id'] ?? ''), -6);
    }

    private function db(): string
    {
        return app(TenantConnectionManager::class)->tenantMysqlDatabaseName($this->company);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function lines(int $systemId, string $id): array
    {
        $out = [];
        foreach (app(TenantMongoWriter::class)->findLimitedSorted($this->db(), app(AppObjectNames::class)->mongoFormInstanceLines($systemId), ['instance_id' => new ObjectId($id)], ['subform_field_id' => 1, 'line_no' => 1],
            max(1, (int) config('forms.instance_list_max_lines', 20000))) as $l) {
            $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
        }

        return $out;
    }
}
