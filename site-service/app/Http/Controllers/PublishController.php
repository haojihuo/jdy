<?php

namespace App\Http\Controllers;

use App\Site\Models\SiteVersion;
use App\Site\Publish\Publisher;
use App\Site\Support\SiteException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：发布前检查 / 发布 / 版本 / 回滚 / 撤回（S1-接口 §8） */
class PublishController extends Controller
{
    public function __construct(private readonly Publisher $publisher) {}

    public function check(Request $request): JsonResponse
    {
        return $this->ok($this->publisher->check($this->site($request), $this->actor($request)));
    }

    public function publish(Request $request): JsonResponse
    {
        $request->validate(['note' => 'sometimes|nullable|string|max:200']);
        $v = $this->publisher->publish($this->site($request), $this->actor($request), (string) $request->input('note', ''));
        $site = $this->site($request)->refresh();

        return $this->ok(['version' => $v->summary(), 'site' => SiteController::present($site)], 201);
    }

    public function versions(Request $request): JsonResponse
    {
        $site = $this->site($request);
        $list = SiteVersion::query()->where('site_id', $site->id)->orderByDesc('version')->limit(min(100, max(1, (int) $request->query('limit', 50))))->get();

        return $this->ok(['items' => $list->map(fn (SiteVersion $v) => $v->summary())->all()]);
    }

    public function version(Request $request, int $v): JsonResponse
    {
        $ver = SiteVersion::query()->where('site_id', $this->site($request)->id)->where('version', $v)->first() ?? throw new SiteException(404, 'SITE_VERSION_NOT_FOUND', '版本不存在');

        return $this->ok(['version' => $ver->summary(), 'config' => $ver->siteConfig()]);
    }

    public function rollback(Request $request, int $v): JsonResponse
    {
        $ver = $this->publisher->rollback($this->site($request), $v, $this->actor($request));

        return $this->ok(['version' => $ver->summary(), 'site' => SiteController::present($this->site($request)->refresh())]);
    }

    public function unpublish(Request $request): JsonResponse
    {
        $site = $this->publisher->unpublish($this->site($request), $this->actor($request));

        return $this->ok(['site' => SiteController::present($site)]);
    }
}
