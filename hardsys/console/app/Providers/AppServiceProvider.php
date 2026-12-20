<?php

namespace App\Providers;

use App\Billing\QuotaClient;
use App\Billing\UsageReporter;
use App\Deploy\DatabaseProvisioner;
use App\Deploy\DeployService;
use App\Deploy\WorkspaceInspector;
use App\Gateway\IdentitySigner;
use App\Gateway\PermissionResolver;
use App\Gateway\SessionService;
use App\Llm\LlmGateway;
use App\Llm\ModelOverrides;
use App\Llm\ModelRegistry;
use App\Llm\OpenAiCompatibleClient;
use App\Pipeline\PipelineFiles;
use App\Pipeline\Toolbox;
use App\Platform\PlatformProbe;
use App\Pm\Agent\PmAgent;
use App\Pm\Agent\PmTools;
use App\Pm\Agent\QuestionGate;
use App\Pm\Emitter;
use App\Pm\Llm;
use App\Pm\Plan\PlanWriter;
use App\Pm\PmOrchestrator;
use App\Pm\Requirements\RequirementsStore;
use App\Pm\Research\ReportWriter;
use App\Pm\Research\ResearchEngine;
use App\Pm\Research\SourceStore;
use App\Pm\Research\TermExtractor;
use App\Pm\UsageMeter;
use App\Research\Search\KimiFetcher;
use App\Research\Search\SearchHub;
use App\Sandbox\PodmanRunner;
use App\Sandbox\Process\ProcessRunner;
use App\Sandbox\Process\SymfonyProcessRunner;
use App\Sandbox\SandboxManager;
use App\Sandbox\SandboxRunner;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModelRegistry::class, fn () => new ModelRegistry(ModelOverrides::apply((array) config('models'))));
        $this->app->singleton(OpenAiCompatibleClient::class, fn ($app) => new OpenAiCompatibleClient($app->make(ModelRegistry::class)));
        $this->app->singleton(UsageReporter::class, fn () => new UsageReporter((array) config('hardsys.billing')));
        $this->app->singleton(QuotaClient::class, fn () => new QuotaClient((array) config('hardsys.billing')));
        $this->app->singleton(LlmGateway::class, fn ($app) => new LlmGateway($app->make(ModelRegistry::class), $app->make(OpenAiCompatibleClient::class), $app->make(UsageReporter::class), $app->make(QuotaClient::class)));

        $this->app->singleton(SearchHub::class, fn () => SearchHub::fromConfig());
        $this->app->singleton(KimiFetcher::class, fn () => KimiFetcher::fromConfig());

        $this->app->singleton(SandboxRunner::class, fn () => new PodmanRunner((array) config('hardsys.sandbox')));
        $this->app->singleton(SandboxManager::class, fn ($app) => new SandboxManager($app->make(SandboxRunner::class), (array) config('hardsys.sandbox')));

        // 第 1 批：平台探针、网关会话 / 签名、部署
        $this->app->singleton(PlatformProbe::class, fn () => new PlatformProbe((array) config('hardsys.platform')));
        $this->app->singleton(IdentitySigner::class, fn () => new IdentitySigner);
        $this->app->singleton(PermissionResolver::class, fn () => new PermissionResolver);
        $this->app->singleton(SessionService::class, fn ($app) => new SessionService((array) config('hardsys.gateway'), $app->make(PlatformProbe::class)));
        $this->app->singleton(DatabaseProvisioner::class, fn () => new DatabaseProvisioner((array) config('hardsys.deploy')));
        $this->app->singleton(WorkspaceInspector::class, fn () => new WorkspaceInspector((string) config('hardsys.deploy.workspaces_path')));
        $this->app->singleton(DeployService::class, fn ($app) => new DeployService(
            $app->make(SandboxManager::class),
            $app->make(PermissionResolver::class),
            $app->make(SessionService::class),
            $app->make(DatabaseProvisioner::class),
            $app->make(WorkspaceInspector::class),
        ));

        // 第 2 批：AI 产品经理（研究 / 需求清单 / agent / 计划书）
        $this->app->singleton(Emitter::class, fn () => new Emitter);
        $this->app->singleton(Llm::class, fn ($app) => new Llm($app->make(LlmGateway::class)));
        $this->app->singleton(SourceStore::class, fn ($app) => new SourceStore($app->make(KimiFetcher::class)));
        $this->app->singleton(RequirementsStore::class, fn () => new RequirementsStore);
        $this->app->singleton(TermExtractor::class, fn ($app) => new TermExtractor($app->make(LlmGateway::class)));
        $this->app->singleton(ResearchEngine::class, fn ($app) => new ResearchEngine($app->make(Llm::class), $app->make(SearchHub::class), $app->make(SourceStore::class), $app->make(Emitter::class)));
        $this->app->singleton(ReportWriter::class, fn ($app) => new ReportWriter($app->make(Llm::class), $app->make(Emitter::class)));
        $this->app->singleton(PmTools::class, fn ($app) => new PmTools(
            $app->make(SearchHub::class), $app->make(SourceStore::class), $app->make(ResearchEngine::class), $app->make(RequirementsStore::class),
            $app->make(PlatformProbe::class), $app->make(TermExtractor::class), $app->make(Emitter::class),
        ));
        $this->app->singleton(QuestionGate::class, fn ($app) => new QuestionGate($app->make(Llm::class)));
        $this->app->singleton(PmAgent::class, fn ($app) => new PmAgent($app->make(Llm::class), $app->make(PmTools::class), $app->make(QuestionGate::class), $app->make(RequirementsStore::class), $app->make(Emitter::class)));
        $this->app->singleton(PlanWriter::class, fn ($app) => new PlanWriter($app->make(Llm::class), $app->make(RequirementsStore::class), $app->make(Emitter::class)));
        $this->app->singleton(PmOrchestrator::class, fn ($app) => new PmOrchestrator(
            $app->make(TermExtractor::class), $app->make(ResearchEngine::class), $app->make(ReportWriter::class), $app->make(RequirementsStore::class),
            $app->make(PmAgent::class), $app->make(PlanWriter::class), $app->make(PlatformProbe::class), $app->make(Emitter::class),
        ));
        $this->app->singleton(UsageMeter::class, fn ($app) => new UsageMeter($app->make(QuotaClient::class)));

        // 第 4 批 a：代码生成流水线（其余 Pipeline\* 由容器按构造函数自动解析；Toolbox 的 ProcessRunner 单测可换假实现）
        $this->app->singleton(PipelineFiles::class, fn () => PipelineFiles::fromBaseKit((string) config('hardsys.pipeline.base_kit')));
        $this->app->singleton(Toolbox::class, fn ($app) => new Toolbox($app->bound(ProcessRunner::class) ? $app->make(ProcessRunner::class) : new SymfonyProcessRunner));
    }

    public function boot(): void
    {
        //
    }
}
