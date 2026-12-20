<?php

namespace App\Http\Controllers;

use App\Site\PageService;
use App\Site\SiteService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：页面与区块实例（S1-接口 §8）。每次回 {revision, …} */
class PageController extends Controller
{
    public function __construct(private readonly PageService $pages, private readonly SiteService $sites) {}

    public function index(Request $request): JsonResponse
    {
        $site = $this->site($request);

        return $this->ok(['revision' => (int) $site->revision, 'items' => $this->sites->config($site)['pages']]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate(['key' => 'required|string|max:32', 'title' => 'required|string|max:60']);
        [$site, $page] = $this->pages->addPage($this->site($request), $this->actor($request), $request->only(['key', 'title', 'path', 'template', 'visible', 'seo', 'sections']), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision, 'page' => $page], 201);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        [$site, $page] = $this->pages->updatePage($this->site($request), $this->actor($request), $key, $request->only(['title', 'path', 'visible', 'seo', 'template', 'banner']), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision, 'page' => $page]);
    }

    public function destroy(Request $request, string $key): JsonResponse
    {
        $site = $this->pages->deletePage($this->site($request), $this->actor($request), $key, $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision]);
    }

    public function order(Request $request): JsonResponse
    {
        $request->validate(['keys' => 'required|array|max:60', 'keys.*' => 'string|max:32']);
        $site = $this->pages->reorderPages($this->site($request), $this->actor($request), array_values((array) $request->input('keys')), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision]);
    }

    public function addSection(Request $request, string $key): JsonResponse
    {
        $request->validate(['type' => 'required|string|max:41']);
        [$site, $sec] = $this->pages->addSection($this->site($request), $this->actor($request), $key, $request->only(['type', 'variant', 'props', 'visible', 'source', 'after']), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision, 'section' => $sec], 201);
    }

    public function updateSection(Request $request, string $key, string $id): JsonResponse
    {
        [$site, $sec] = $this->pages->updateSection($this->site($request), $this->actor($request), $key, $id, $request->only(['variant', 'props', 'visible', 'source']), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision, 'section' => $sec]);
    }

    public function destroySection(Request $request, string $key, string $id): JsonResponse
    {
        $site = $this->pages->deleteSection($this->site($request), $this->actor($request), $key, $id, $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision]);
    }

    public function orderSections(Request $request, string $key): JsonResponse
    {
        $request->validate(['ids' => 'required|array|max:60', 'ids.*' => 'string|max:24']);
        $site = $this->pages->reorderSections($this->site($request), $this->actor($request), $key, array_values((array) $request->input('ids')), $this->revision($request));

        return $this->ok(['revision' => (int) $site->revision]);
    }
}
