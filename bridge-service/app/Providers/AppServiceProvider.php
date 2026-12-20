<?php

namespace App\Providers;

use App\Bridge\AssertionCodec;
use App\Bridge\CompanyClient;
use App\Bridge\OrgSyncService;
use App\Bridge\PeerHmac;
use App\Bridge\RoleMapper;
use App\Bridge\TenantOnboarding;
use App\Bridge\TenantPlanService;
use App\Bridge\TenantResolver;
use App\Bridge\TicketService;
use App\Bridge\UsersClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AssertionCodec::class, fn (): AssertionCodec => new AssertionCodec(
            (string) config('bridge.assertion_secret'),
            (int) config('bridge.assertion.ttl'),
            (int) config('bridge.assertion.max_lifetime'),
            (int) config('bridge.assertion.leeway'),
        ));
        $this->app->singleton(PeerHmac::class, fn (): PeerHmac => new PeerHmac(
            (array) config('bridge.hmac'),
            (string) config('bridge.peer_code'),
            (string) config('bridge.hmac_secret'),
            (string) config('bridge.outbound_secret'),
            (string) config('bridge.public_prefix'),
        ));
        $this->app->singleton(UsersClient::class, fn (): UsersClient => new UsersClient(
            (string) config('bridge.users_url'),
            (string) config('bridge.internal_token'),
            (int) config('bridge.http_timeout'),
        ));
        $this->app->singleton(CompanyClient::class, fn (): CompanyClient => new CompanyClient(
            (string) config('bridge.company_url'),
            (int) config('bridge.http_timeout'),
            (string) config('bridge.internal_token'),
        ));
        $this->app->singleton(RoleMapper::class, fn (): RoleMapper => new RoleMapper(
            (array) config('bridge.role_map'),
            (bool) config('bridge.allow_super_admin'),
        ));
        $this->app->singleton(TenantResolver::class, fn ($app): TenantResolver => new TenantResolver(
            $app->make(CompanyClient::class),
            (bool) config('bridge.auto_link_tenant'),
            (array) config('bridge.auto_link_company_ids', []),
            (array) config('bridge.platform_company_ids', []),
        ));
        $this->app->singleton(OrgSyncService::class, fn ($app): OrgSyncService => new OrgSyncService(
            $app->make(CompanyClient::class),
            $app->make(TenantResolver::class),
            $app->make(RoleMapper::class),
            (string) config('bridge.leave_action', 'remove'),
            (bool) config('bridge.dept_merge_root', true),
            $app->make(UsersClient::class),
        ));
        $this->app->singleton(TenantPlanService::class, fn (): TenantPlanService => new TenantPlanService(
            (bool) config('bridge.plan_lock_on_none', true),
            (int) config('bridge.plan_missing_lock_days', 3),
        ));
        $this->app->singleton(TicketService::class, fn (): TicketService => new TicketService((int) config('bridge.ticket_ttl')));
        $this->app->singleton(TenantOnboarding::class, fn ($app): TenantOnboarding => new TenantOnboarding(
            $app->make(CompanyClient::class),
            $app->make(UsersClient::class),
            $app->make(RoleMapper::class),
            $app->make(TenantResolver::class),
            (string) config('bridge.internal_token'),
            ((int) config('bridge.provision_plan_id', 0)) > 0 ? (int) config('bridge.provision_plan_id') : null,
            (string) config('bridge.provision_code_prefix', 'YH-'),
        ));
    }

    /*
     * Keep every comment inside boot() ASCII-only (audit Z-052).
     * A push with a broken encoding once turned the Chinese line comments here into garbage that swallowed
     * the line breaks, so the RateLimiter::for() calls ended up inside a comment and every throttled route
     * answered 500 "Rate limiter [sso] is not defined" while php -l still passed.
     */
    public function boot(): void
    {
        /* sso: landing / redeem / outbound are triggered by people; limit by real client IP
           (nginx forwards X-Forwarded-For, trustProxies contains 127.0.0.1). */
        RateLimiter::for('sso', fn (Request $r) => Limit::perMinute(30)->by('sso:'.$r->ip()));
        /* peer: webhook calls from the peer system; its dispatcher sends at most 200 events per minute. */
        RateLimiter::for('peer', fn (Request $r) => Limit::perMinute(600)->by('peer:'.$r->ip()));
        /* admin: troubleshooting endpoints reachable through /bridge-api/, guarded by one static token (audit Z-096). */
        RateLimiter::for('admin', fn (Request $r) => Limit::perMinute(60)->by('admin:'.$r->ip()));
        /* internal: called by the gateway on this host (all from 127.0.0.1), so the limit is generous. */
        RateLimiter::for('internal', fn (Request $r) => Limit::perMinute(3000)->by('internal:'.$r->ip()));
    }
}
