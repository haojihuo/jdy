<?php

namespace App\Pipeline;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPmSession;
use App\Pm\Llm;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * 后端代码：每个实体一次调用，产出 migration / model / controller / 业务测试；
 * routes/business.php 与 hardsys.json 由程序按规格生成（路由 ↔ 权限点一致性不交给模型）。
 * 模型只能写 ai-locked.json business.allowed 的位置（PipelineFiles 把关）。
 */
final class BackendWriter
{
    public function __construct(private readonly Llm $llm, private readonly ParallelRunner $parallel) {}

    /**
     * 全部实体（可指定子集）。返回 [entityKey => ['files' => [...], 'error' => ?string]]。
     *
     * @param  array<string, mixed>  $spec
     * @param  list<string>|null  $only
     * @return array<string, array{files: list<string>, error: ?string}>
     */
    public function entities(HsPmSession $s, string $root, array $spec, ?array $only = null, ?callable $onEntity = null): array
    {
        $entities = array_values(array_filter((array) $spec['entities'], fn (array $e): bool => $only === null || in_array($e['key'], $only, true)));
        $sessionId = $s->id;
        $tasks = [];
        foreach ($entities as $e) {
            $tasks[$e['key']] = static function () use ($sessionId, $root, $spec, $e): array {
                try {
                    $sess = HsPmSession::query()->findOrFail($sessionId);

                    return app(BackendWriter::class)->oneEntity($sess, $root, $spec, $e);
                } catch (Throwable $ex) {
                    return ['files' => [], 'error' => mb_substr($ex->getMessage(), 0, 500)];
                }
            };
        }
        $results = $this->parallel->run($tasks, fn (string $key): array => $this->oneEntity($s, $root, $spec, CodeSpec::entityByKey($spec, $key) ?? []), $onEntity);
        $s->refresh();

        return $results;
    }

    /** @param array<string, mixed> $spec  @param array<string, mixed> $entity  @return array{files: list<string>, error: ?string} */
    public function oneEntity(HsPmSession $s, string $root, array $spec, array $entity): array
    {
        try {
            $req = ChatRequest::of([ChatMessage::system(self::system()), ChatMessage::user($this->user($spec, $entity))])->with(self::opts());
            $j = $this->llm->json($s, 'backend_code', $req, 'primary', 'backend:'.$entity['key']);
            $files = $this->writeModelFiles($root, $j);
            $this->assertComplete($root, $entity, $files);

            return ['files' => $files, 'error' => null];
        } catch (Throwable $e) {
            return ['files' => [], 'error' => mb_substr($e->getMessage(), 0, 500)];
        }
    }

    /** 程序写的文件：routes/business.php、hardsys.json。 @param array<string, mixed> $spec  @return list<string> */
    public function scaffold(string $root, array $spec, PipelineFiles $files): array
    {
        $written = [];
        $uses = [];
        $lines = [];
        foreach ((array) $spec['entities'] as $e) {
            $uses[] = "use App\\Http\\Controllers\\Biz\\{$e['controller']};";
            $lines[] = "// {$e['name']}";
            foreach ((array) $e['endpoints'] as $ep) {
                $method = strtolower($ep['method']);
                $line = "Route::{$method}('{$ep['path']}', [{$e['controller']}::class, '{$ep['action']}'])";
                if (str_contains($ep['path'], '{id}')) {
                    $line .= "->whereNumber('id')";
                }
                $mw = [];
                if ($ep['permission'] !== null && $ep['method'] === 'GET' && $ep['action'] === 'index') {
                    $mw[] = "'hs.can:{$ep['permission']}'";
                }
                if ($ep['idempotent'] && $ep['method'] !== 'GET') {
                    $mw[] = "'hs.idempotent'";
                }
                if ($mw !== []) {
                    $line .= '->middleware(['.implode(', ', $mw).'])';
                }
                $lines[] = $line.';';
            }
            $lines[] = '';
        }
        sort($uses);
        $php = "<?php\n\n".implode("\n", array_unique($uses))."\nuse Illuminate\\Support\\Facades\\Route;\n\n"
            ."/* 程序按代码规格生成（已在 /api 前缀 + hs.identity 之内，见 base-kit routes/api.php）。控制器里仍要 Hs::authorize / scopeQuery。 */\n"
            .implode("\n", $lines)."\n";
        $written[] = $files->write($root, 'routes/business.php', $php);

        $manifest = [
            'name' => $spec['system']['name'], 'slug' => $spec['system']['slug'], 'version' => '1.0.0',
            'description' => "由写死系统流水线生成：{$spec['system']['name']}。",
            'resources' => ['cpus' => 1, 'memory_mb' => 2048, 'pids_limit' => 512],
            'permissions' => array_map(fn (array $p): array => ['key' => $p['key'], 'label' => $p['label'], 'default' => ['levels' => $p['default']['levels'], 'data_scope' => (object) (array) $p['default']['data_scope']]], (array) $spec['permissions']),
            'menus' => array_values(array_map(fn (array $m): array => array_filter($m, fn ($v): bool => $v !== null && $v !== ''), (array) $spec['menus'])),
        ];
        $written[] = $files->write($root, 'hardsys.json', json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n");

        return $written;
    }

    /** @return array<string, mixed> */
    public static function opts(): array
    {
        return ['maxTokens' => max(8000, (int) config('hardsys.pipeline.unit_max_tokens', 32000)), 'effort' => 'high'];
    }

    /** @param array<string, mixed> $j  @return list<string> */
    private function writeModelFiles(string $root, array $j): array
    {
        $files = app(PipelineFiles::class);
        $written = [];
        $skipped = [];
        foreach ((array) ($j['files'] ?? []) as $f) {
            if (! is_array($f) || ! is_string($f['path'] ?? null) || ! is_string($f['content'] ?? null)) {
                continue;
            }
            $rel = PipelineFiles::clean($f['path']);
            if ($rel === null || ! $files->mayWrite($rel) || strlen($f['content']) > 300_000) {
                $skipped[] = (string) $f['path'];

                continue;
            }
            $written[] = $files->write($root, $rel, $f['content']);
        }
        if ($written === []) {
            throw new RuntimeException('模型没有输出任何可写文件'.($skipped !== [] ? '；被拒绝的路径：'.implode(', ', $skipped) : ''));
        }

        return $written;
    }

    /** 控制器要有规格里的每个 action，模型 / 迁移文件要在 @param array<string, mixed> $entity  @param list<string> $written */
    private function assertComplete(string $root, array $entity, array $written): void
    {
        $ctrl = "app/Http/Controllers/Biz/{$entity['controller']}.php";
        $model = "app/Models/{$entity['model']}.php";
        $missing = [];
        foreach ([$ctrl, $model] as $need) {
            if (! in_array($need, $written, true)) {
                $missing[] = $need;
            }
        }
        if (! array_filter($written, fn (string $f): bool => str_starts_with($f, 'database/migrations/'))) {
            $missing[] = 'database/migrations/2*_*.php';
        }
        if ($missing !== []) {
            throw new RuntimeException('缺文件：'.implode(', ', $missing).'；已写：'.implode(', ', $written));
        }
        $src = (string) PipelineFiles::read($root, $ctrl);
        $noAction = [];
        foreach ((array) $entity['endpoints'] as $ep) {
            if (! preg_match('/function\s+'.preg_quote($ep['action'], '/').'\s*\(/', $src)) {
                $noAction[] = $ep['action'];
            }
        }
        if ($noAction !== []) {
            throw new RuntimeException("{$entity['controller']} 缺方法：".implode(', ', $noAction));
        }
    }

    /** system prompt（公开给 evals/code 用） */
    public static function system(): string
    {
        return <<<'SYS'
你是津点云「写死系统」的后端工程师，在 base-kit（Laravel 11，PHP 8.2）之上为一个实体写业务代码。只输出 JSON：{"files":[{"path":"app/Models/Xxx.php","content":"..."}]}，不要解释。
必须输出的文件（路径固定）：
1. database/migrations/2026_11_01_000001_create_{table}_tables.php（匿名类 Migration；建主表 + 日志表（有状态机时）；主表必须有：id、{业务字段}、dept_id(unsignedBigInteger nullable index)、created_by(unsignedBigInteger index)、version(unsignedInteger default 1)、timestamps；单据号列 unique）
2. app/Models/{Model}.php（use App\Hs\Concerns\OptimisticLock；public static string $scopeUserColumn = 'created_by'; public static string $scopeDeptColumn = 'dept_id'; $fillable 列全；$casts；枚举常量 + {field}_text 访问器 appends；状态机判断方法）
3. app/Http/Controllers/Biz/{Controller}.php（extends Illuminate\Routing\Controller；规格 endpoints 里的每个 action 一个 public 方法，方法名与 action 完全一致）
4. tests/Biz/{Model}FlowTest.php（extends Tests\TestCase，use RefreshDatabase；至少 3 个测试：主流程、数据范围越权 403、乐观锁 409 + 幂等回放）
只许写这些位置：app/Models/**、app/Http/Controllers/Biz/**、app/Http/Requests/**、app/Domain/**、database/migrations/2*_*.php、database/seeders/**、tests/Biz/**。路由（routes/business.php）与 hardsys.json 由程序生成，不要输出。
base-kit 精确签名（不要猜、不要自己造中间件 / 门面）：
- App\Hs\Hs（门面，static）：user(): Identity；can(string $perm): bool；authorize(string $perm): void（无权 403）；scope(string $perm): ?string（'self'|'dept'|'all'|null）；scopeQuery(Builder $q, string $perm): Builder（按数据范围过滤，用模型的 $scopeUserColumn / $scopeDeptColumn）；canAccess(object $row, string $perm): bool；audit(string $action, ?string $resource = null, array $detail = [], string $result = 'ok'): void；nextNo(string $prefix, ?string $date = null): string（返回形如 YH20261101-0001）；platform(): PlatformClient。
- App\Hs\Identity：readonly int $userId, int $companyId, string $name, string $level, array $deptIds, ?int $primaryDeptId；isSuperAdmin()、isAdmin()、inDept(int)。常量 LEVEL_SUPER='super_admin' LEVEL_ADMIN='admin' LEVEL_EMPLOYEE='employee'。
- App\Hs\HsException（throw 它，渲染成 {code,message}）：forbidden(string $message = '没有权限'): self（403）；notFound(string $message): self（404）；conflict(string $message): self（409 HS_CONFLICT）；invalid(string $message, array $detail = []): self（422 HS_INVALID）；notImplemented(string $message): self（501）；isNotImplemented(): bool。表单校验用 $request->validate()（失败自动 422 {code:'HS_INVALID', errors}）。
- App\Hs\Concerns\OptimisticLock（trait）：saveIfVersion(int $expected, array $attributes = []): void（版本不符抛 conflict 409；成功后 version+1）。
- 中间件（只在路由上用，程序已按规格挂好）：hs.can:{perm}（列表接口）、hs.idempotent（写接口，Idempotency-Key 回放）。控制器里仍然要 Hs::authorize / Hs::scopeQuery / Hs::canAccess 做二次判断。
- App\Hs\PlatformClient（Hs::platform()）：notify(array $userIds, string $title, string $content, array $opts = []): string；startApproval(string $flowKey, array $payload, int $applicantId): string；这两项现在回 501（HsException::isNotImplemented()），调用必须 try/catch 且不能让主流程失败（记 Log::info 即可）。
- 测试基类 Tests\TestCase：actingAsHs(int $userId, string $level = 'employee', array $deptIds = [], string $name = '测试用户', ?int $primaryDeptId = null): static；grant(int $userId, array $perms /* ['hazard.view' => 'dept'] */): static；请求用 getJson / postJson / putJson；审计表 hs_audit_logs（action 列）。
业务规则：
- 列表：Hs::scopeQuery(Model::query(), '{查看权限}') + 筛选（keyword 对标题类字段 like、枚举字段 whereIn(explode(','))）+ paginate(min(100, page_size 默认 20))，返回 {items,total,page,page_size}。
- 详情：findOrFail；Hs::canAccess 不通过 → HsException::forbidden。
- 新建：Hs::authorize；validate；DB::transaction；单据号 Hs::nextNo('{prefix}')；created_by = Hs::user()->userId，dept_id 默认 Hs::user()->primaryDeptId；user 类型字段同时存 {key}_id 与 {key}_name；写日志（有日志表）与 Hs::audit；201 返回模型。
- 修改：validate 含 'version' => ['required','integer']；Hs::canAccess 不通过 403；非可编辑状态 → HsException::invalid；saveIfVersion。
- 状态流转：Hs::authorize(该流转权限)；状态不在 from 里 → HsException::invalid；saveIfVersion 写 to 状态与相关字段；日志 + 审计。
- 不要 use 不存在的类；不要写 Policy / FormRequest 以外的新层；不要访问 auth()/Auth；不要 env()；不要 dd / dump / var_dump；不要留 TODO。
- 代码遵循 Laravel Pint 默认风格（PSR-12，短数组，单引号），每个文件以 <?php 开头、declare 不需要。
SYS;
    }

    /** @param array<string, mixed> $spec  @param array<string, mixed> $entity */
    private function user(array $spec, array $entity): string
    {
        $json = fn (mixed $v): string => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $perms = array_values(array_filter((array) $spec['permissions'], function (array $p) use ($entity): bool {
            foreach ((array) $entity['endpoints'] as $ep) {
                if (($ep['permission'] ?? null) === $p['key']) {
                    return true;
                }
            }

            return false;
        }));
        $parts = [
            "## 系统\n{$spec['system']['name']}（slug {$spec['system']['slug']}）",
            "## 本次任务：实体 {$entity['key']}（{$entity['name']}）\n".$json(array_diff_key($entity, array_flip(['pages']))),
            "## 涉及的权限点（含默认范围）\n".$json($perms),
            "## 角色（测试里用 grant 模拟）\n".$json($spec['roles']),
            "## 其它实体（只给你知道有哪些表，不要生成它们）\n".$json(array_map(fn (array $e): array => ['key' => $e['key'], 'table' => $e['table'], 'model' => $e['model']], array_filter((array) $spec['entities'], fn (array $e): bool => $e['key'] !== $entity['key']))),
        ];
        $samples = $this->samples();
        if ($samples !== '') {
            $parts[] = "## 范例（samples/safety：隐患上报 → 整改 → 复查；照这个风格与用法写，不要照抄业务）\n".$samples;
        }
        $parts[] = '## 迁移文件名用 database/migrations/2026_11_01_'.sprintf('%06d', (crc32($entity['key']) % 899999) + 100000)."_create_{$entity['table']}_tables.php";

        return implode("\n\n", $parts);
    }

    /** 样板节选（控制器前 120 行 + 模型 + 迁移 + 测试前 60 行），缺了就不给 */
    private function samples(): string
    {
        $dir = rtrim((string) config('hardsys.pipeline.samples_path'), '/').'/safety';
        $pick = [
            'app/Http/Controllers/Biz/HazardsController.php' => 130,
            'app/Models/Hazard.php' => 80,
            'database/migrations/2026_10_18_000001_create_hazards_tables.php' => 60,
            'tests/Biz/HazardFlowTest.php' => 70,
        ];
        $out = '';
        foreach ($pick as $rel => $lines) {
            $abs = "{$dir}/{$rel}";
            if (! is_file($abs)) {
                continue;
            }
            $content = implode("\n", array_slice(preg_split('/\R/', (string) file_get_contents($abs)) ?: [], 0, $lines));
            $out .= "\n### {$rel}\n```php\n".Str::limit($content, 9000, "\n// …")."\n```\n";
        }

        return $out;
    }
}
