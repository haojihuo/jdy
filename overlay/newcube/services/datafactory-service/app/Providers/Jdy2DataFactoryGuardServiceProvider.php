<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2DataFactoryServiceGuard;
use App\Http\Middleware\Jdy2DesignScopeGuard;
use App\Models\DfDataSource;
use App\Models\DfExternalConnection;
use App\Models\DfFileImportJob;
use App\Models\DfFlow;
use App\Support\Jdy2FlowRunHealer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Psr\Http\Message\RequestInterface;

/**
 * jdy2 审计修复（D 包）给 datafactory-service 的 overlay 新增文件，providers.php 加一行锚点（patches.d/40-dataplane.mjs）。
 *
 *  1. Jdy2DataFactoryServiceGuard 挂到 api 组（服务侧的第二道，不依赖网关）：
 *     - Z-041 /internal/* 要求服务间口令（先带后验，INTERNAL_TOKEN_ENFORCE 默认关，只记日志）；
 *     - Z-020 / Z-082 / Z-151 带 {flowId} 的路由先核对数据流属于当前企业，带 {logId} 的再核对运行记录属于这个数据流；
 *     - Z-154 探针、数据源调试接口缺省一律 404（DF_DEBUG_ROUTES_ENABLED，和内部口令无关）；Z-152 直传文件分支关闭；Z-151 草稿体积上限；
 *     - Z-043 连接测试 / 保存限速。
 *     Jdy2DesignScopeGuard 排在它后面：网关透传来的请求按可搭建范围管（XL，规则见 App\Support\Jdy2DesignScope）。
 *  2. 出站请求统一补头（Z-044 配合、Z-131）：调 forms / company / oss 时带 X-Internal-Service-Token、
 *     当前操作人 X-User-Id；调 oss 时带当前企业 X-Company-Id（oss 侧据此校验文件归属）。
 *     为什么用全局请求中间件：上游几个 client 各写各的 Http::timeout()->get()，逐个打锚点太脆。
 *  3. Z-084 运行心跳：物化过程中每次查库 / 出站请求顺手刷新运行记录的 updated_at 并续运行锁（见 Jdy2FlowRunHealer）。
 *  4. Z-153 定时任务「同步到外部 cron 服务」模式会把用户的登录凭据转发出去；没有显式允许就强制关掉这个模式，
 *     退回本服务自己的调度器（服务器现在就是这么跑的，见 server/20-df-schedule.sh）。
 *
 * 配置在 config/jdy2_df.php，值来自 datafactory-service 的 .env（都不写就是下面的缺省值）：
 *   INTERNAL_SERVICE_TOKEN=…  INTERNAL_TOKEN_ENFORCE=false            契约 2.1
 *   DF_EXTERNAL_HOST_GUARD=enforce       enforce / log / off；外部数据库连接的主机校验（回环、内网、链路本地一律不许连）
 *   DF_EXTERNAL_HOST_ALLOWLIST=          逗号分隔的主机名 / IP / CIDR，命中就放行（确有内网数据源时填）
 *   DF_EXTERNAL_MIN_PORT=1024            低于这个端口号的不许连
 *   DF_EXTERNAL_CONNECT_TIMEOUT=5        连接超时（秒）
 *   DF_SCHEDULE_MIN_MINUTES=5            定时刷新的最小间隔（分钟）
 *   DF_FORMULA_MAX_LENGTH=4000  DF_FORMULA_MAX_DEPTH=32             公式长度 / 括号嵌套深度上限
 *   DF_RUN_STALE_SECONDS=900             运行记录多久没有心跳就视为进程已死；0 = 不自愈
 *   DF_DRAFT_MAX_KB=2048                 画布草稿体积上限
 *   DF_CONNECTION_TEST_PER_MINUTE=20     每人每分钟连接测试 / 保存次数
 *   DF_CRON_SYNC_ALLOW_USER_TOKEN=false  true 才允许 CRON_SYNC_ENABLED 模式（会转发用户 token）
 *   BUSINESS_TIMEZONE=Asia/Shanghai      公式里 NOW()、cron 表达式按这个时区（Z-113）
 */
class Jdy2DataFactoryGuardServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 配置在 config/jdy2_df.php（框架自动加载，config:cache 后也有效）。
        // 万一 overlay 只叠了一半、文件没到位：各处读配置都带缺省值，这里补一个空数组，不会因为缺文件 500。
        if (! is_array($this->app['config']->get('jdy2_df'))) {
            $this->app['config']->set('jdy2_df', []);
        }

        // Z-153：同步模式下保存定时会把用户的 Authorization 原样发给外部 cron 服务。没有显式允许就关掉同步模式，
        // bootstrap/app.php 的调度器读的是同一个配置项，关掉后由本服务的 data-factory:run-schedules 接手，不会两边都不跑。
        if ((bool) $this->app['config']->get('datafactory.cron.sync_enabled', false)
            && ! (bool) $this->app['config']->get('jdy2_df.cron_sync_allow_user_token', false)) {
            $this->app['config']->set('datafactory.cron.sync_enabled', false);
            $this->app['config']->set('jdy2_df.cron_sync_forced_off', true);
        }
    }

    public function boot(): void
    {
        if ((bool) config('jdy2_df.cron_sync_forced_off', false)) {
            Log::warning('jdy2.datafactory.cron_sync_forced_off', [
                'reason' => 'CRON_SYNC_ENABLED 模式会转发用户登录凭据（Z-153）；如确需开启，设 DF_CRON_SYNC_ALLOW_USER_TOKEN=true',
            ]);
        }

        Route::pushMiddlewareToGroup('api', Jdy2DataFactoryServiceGuard::class);
        Route::pushMiddlewareToGroup('api', Jdy2DesignScopeGuard::class);
        self::scopeLists();
        self::rememberCreator();

        Http::globalRequestMiddleware(static function (RequestInterface $request): RequestInterface {
            Jdy2FlowRunHealer::beat();

            return self::decorateOutgoing($request);
        });

        // 物化过程主要是查库和写库，每条语句顺手喂一次心跳（内部按 30 秒节流，不是每条都写）
        DB::listen(static function (): void {
            Jdy2FlowRunHealer::beat();
        });
    }

    /** XL（RG-2）：三个列表只给范围内的。能看到哪些由 Jdy2DesignScopeGuard 算好放在请求上；别的查询不受影响 */
    private static function scopeLists(): void
    {
        foreach ([DfFlow::class, DfDataSource::class, DfExternalConnection::class] as $model) {
            $model::addGlobalScope('jdy2_design_scope', static function (Builder $query) use ($model): void {
                $visible = app()->bound('request') ? request()->attributes->get(Jdy2DesignScopeGuard::VISIBLE) : null;
                if (is_array($visible) && isset($visible[$model])) {
                    $from = preg_split('/\s+as\s+/i', (string) $query->getQuery()->from);
                    $query->whereIn(end($from).'.id', $visible[$model]);
                }
            });
        }
    }

    /** XL（RG-2）：上游建流、建连接、传文件时没记是谁建的；没用到任何表单的东西要靠它判断归谁管 */
    private static function rememberCreator(): void
    {
        foreach ([DfFlow::class, DfDataSource::class, DfExternalConnection::class, DfFileImportJob::class] as $model) {
            $model::creating(static function ($row): void {
                if ((int) $row->created_by > 0 || ! app()->bound('request')) {
                    return;
                }
                $userId = (int) (request()->headers->get('X-Operator-Id') ?: request()->headers->get('X-User-Id', 0));
                if ($userId > 0) {
                    $row->created_by = $userId;
                }
            });
        }
    }

    /**
     * 发往 forms / company / oss 的请求补上内部口令和当前操作人；发往 oss 的再补当前企业。只补不改。
     */
    private static function decorateOutgoing(RequestInterface $request): RequestInterface
    {
        try {
            $target = self::authority($request->getUri()->getScheme(), $request->getUri()->getHost(), $request->getUri()->getPort());
            if ($target === '') {
                return $request;
            }
            $oss = self::authorityOfUrl((string) config('datafactory.oss_url'));
            $isOss = $oss !== '' && $target === $oss;
            $isPeer = $isOss
                || $target === self::authorityOfUrl((string) config('datafactory.cron.server_base_url')) && self::isInternalHost($request->getUri()->getHost()) // XL（RG-3）：消息中心只认平台服务建的数据工厂任务
                || $target === self::authorityOfUrl((string) config('datafactory.forms_url'))
                || $target === self::authorityOfUrl((string) config('datafactory.company_url'));
            if (! $isPeer) {
                return $request;
            }

            $token = (string) config('jdy2_df.internal_token', '');
            if ($token !== '' && ! $request->hasHeader('X-Internal-Service-Token')) {
                $request = $request->withHeader('X-Internal-Service-Token', $token);
            }

            if (app()->bound('request') && ! app()->runningInConsole()) {
                $current = request();
                // 网关透传的是 X-User-Id；数据工厂自己的审计头是 X-Operator-Id，两个都认
                $userId = (int) ($current->headers->get('X-User-Id') ?: $current->headers->get('X-Operator-Id', 0));
                if ($userId > 0 && ! $request->hasHeader('X-User-Id')) {
                    $request = $request->withHeader('X-User-Id', (string) $userId);
                }
                $companyId = (int) $current->headers->get('X-Company-Id', 0);
                if ($isOss && $companyId > 0 && ! $request->hasHeader('X-Company-Id')) {
                    $request = $request->withHeader('X-Company-Id', (string) $companyId);
                }
            }
        } catch (\Throwable) {
            // 补头失败不能影响请求本身；下游的校验会兜住
        }

        return $request;
    }

    private static function isInternalHost(string $host): bool
    {
        return $host === 'localhost' || (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false);
    }

    private static function authorityOfUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['host'])) {
            return '';
        }

        return self::authority((string) ($parts['scheme'] ?? 'http'), (string) $parts['host'], isset($parts['port']) ? (int) $parts['port'] : null);
    }

    private static function authority(string $scheme, string $host, ?int $port): string
    {
        if ($host === '') {
            return '';
        }
        $scheme = strtolower($scheme) === 'https' ? 'https' : 'http';
        $port ??= $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.strtolower($host).':'.$port;
    }
}
