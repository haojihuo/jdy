<?php

namespace App\SiteLibrary\Http;

use App\Http\Controllers\Controller;
use App\Site\Support\SiteException;
use App\SiteLibrary\ColorFamily;
use App\SiteLibrary\LibraryCatalog;
use App\SiteLibrary\Models\LibraryItem;
use App\SiteLibrary\Models\LibrarySet;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 企业端：平台素材库（只读；登录、管理员、已开通官网的要求与 GET /assets 相同） */
class LibraryController extends Controller
{
    public function __construct(private readonly LibraryCatalog $catalog) {}

    /** 筛选项与数量 */
    public function facets(): JsonResponse
    {
        $styles = $industries = $colors = [];
        $total = ['items' => 0, 'sets' => 0];
        foreach (['items' => $this->listed(), 'sets' => $this->listedSets()] as $kind => $q) {
            foreach ($q->toBase()->get(['style', 'style_title', 'industry_tags', 'color_tags']) as $r) {
                $total[$kind]++;
                $styles[$r->style] ??= ['key' => $r->style, 'title' => $r->style_title, 'items' => 0, 'sets' => 0];
                $styles[$r->style][$kind]++;
                foreach (LibraryCatalog::tags($r->industry_tags) as $t) {
                    $industries[$t] ??= ['key' => $t, 'title' => $t, 'items' => 0, 'sets' => 0];
                    $industries[$t][$kind]++;
                }
                foreach (LibraryCatalog::tags($r->color_tags) as $t) {
                    $colors[$t] ??= ['key' => $t, 'title' => ColorFamily::NAMES[$t] ?? $t, 'items' => 0, 'sets' => 0];
                    $colors[$t][$kind]++;
                }
            }
        }
        $sort = static function (array $order, array $got): array {
            $out = [];
            foreach ($order as $k) {
                if (isset($got[$k])) {
                    $out[] = $got[$k];
                }
            }

            return $out;
        };

        return $this->ok([
            'total' => $total,
            'styles' => array_values($styles),
            'industries' => $sort((array) config('site_library.industries'), $industries),
            'colors' => $sort(array_keys(ColorFamily::NAMES), $colors),
        ]);
    }

    public function items(Request $request): JsonResponse
    {
        $q = $this->filter($this->listed(), $request);
        if (in_array($request->query('kind'), ['banner', 'slide'], true)) {
            $q->where('kind', $request->query('kind'));
        }
        $p = $q->orderBy('style')->orderBy('sort')->orderBy('id')->paginate($this->perPage($request, 24), ['*'], 'page', $this->page($request));

        return $this->ok(['items' => collect($p->items())->map(fn (LibraryItem $i) => $this->present($i))->all(), 'total' => $p->total(), 'page' => $p->currentPage(), 'per_page' => $p->perPage()]);
    }

    public function sets(Request $request): JsonResponse
    {
        $p = $this->filter($this->listedSets(), $request)->orderBy('style')->orderBy('sort')->orderBy('id')->paginate($this->perPage($request, 12), ['*'], 'page', $this->page($request));
        $ids = array_merge([], ...collect($p->items())->map(fn (LibrarySet $s) => $s->items)->all());
        $byId = LibraryItem::query()->whereIn('id', $ids)->get()->keyBy('id');
        $sets = [];
        foreach ($p->items() as $s) {
            /** @var LibrarySet $s */
            $sets[] = [
                'id' => $s->id, 'name' => $s->name, 'style' => $s->style, 'style_title' => $s->style_title, 'text' => $s->text,
                'industries' => LibraryCatalog::tags($s->industry_tags), 'height' => $s->height, 'interval' => $s->interval,
                'items' => array_values(array_filter(array_map(fn (string $id) => isset($byId[$id]) ? $this->present($byId[$id]) : null, $s->items))),
            ];
        }

        return $this->ok(['items' => $sets, 'total' => $p->total(), 'page' => $p->currentPage(), 'per_page' => $p->perPage()]);
    }

    /** 一张图的详情：带来源与许可。下架的也能查（官网上还在用的图要能查到许可） */
    public function show(string $id): JsonResponse
    {
        $i = $this->catalog->get($id) ?? throw new SiteException(404, 'SITE_LIBRARY_NOT_FOUND', '平台素材不存在');

        return $this->ok(['item' => $this->present($i) + ['source' => $i->source]]);
    }

    /** 编辑器显示已选图片的缩略图：?ids=a,b（最多 100 个；含下架的） */
    public function resolve(Request $request): JsonResponse
    {
        $raw = $request->query('ids', '');
        $ids = array_values(array_unique(array_filter(explode(',', is_string($raw) ? mb_substr($raw, 0, 8000) : ''), static fn (string $s): bool => LibraryCatalog::idOf('lib:'.$s) !== null)));

        return $this->ok(['items' => LibraryItem::query()->whereIn('id', array_slice($ids, 0, 100))->get()->map(fn (LibraryItem $i) => $this->present($i))->all()]);
    }

    private function listed(): Builder
    {
        return LibraryItem::query()->where('status', LibraryItem::LISTED);
    }

    /** 可选的套装：自己没下架，而且里面的图都在架（有一张下架或已彻底删除，用到它的每一套都不出现） */
    private function listedSets(): Builder
    {
        $listed = array_flip($this->listed()->pluck('id')->all());
        $bad = [];
        foreach (LibrarySet::query()->where('status', LibraryItem::LISTED)->get(['id', 'items']) as $s) {
            foreach ($s->items as $id) {
                if (! isset($listed[$id])) {
                    $bad[] = $s->id;
                    break;
                }
            }
        }

        return LibrarySet::query()->where('status', LibraryItem::LISTED)->when($bad !== [], fn ($q) => $q->whereNotIn('id', $bad));
    }

    private function filter(Builder $q, Request $r): Builder
    {
        $get = static fn (string $k): string => is_string($r->query($k)) ? trim((string) $r->query($k)) : '';
        if (preg_match('/^[a-z][a-z0-9]{1,20}$/', $get('style')) === 1) {
            $q->where('style', $get('style'));
        }
        if (in_array($get('industry'), (array) config('site_library.industries'), true)) {
            $q->where('industry_tags', 'like', '%|'.$get('industry').'|%');
        }
        if (isset(ColorFamily::NAMES[$get('color')])) {
            $q->where('color_tags', 'like', '%|'.$get('color').'|%');
        }
        if (in_array($get('text'), ['light', 'dark'], true)) {
            $q->where('text', $get('text'));
        }
        if ($get('q') !== '') {
            $like = '%'.addcslashes(mb_substr($get('q'), 0, 40), '%_\\').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('style_title', 'like', $like)->orWhere('id', 'like', $like));
        }

        return $q;
    }

    private function page(Request $r): int
    {
        return min(10000, max(1, (int) $r->query('page', 1)));
    }

    private function perPage(Request $r, int $default): int
    {
        return min(60, max(1, (int) $r->query('per_page', $default)));
    }

    /** @return array<string, mixed> */
    private function present(LibraryItem $i): array
    {
        return [
            'id' => $i->id, 'ref' => 'lib:'.$i->id, 'name' => $i->name, 'style' => $i->style, 'style_title' => $i->style_title, 'kind' => $i->kind,
            'text' => $i->text, 'align' => $i->align, 'overlay' => $i->overlay, 'focus_y' => $i->focus_y ?? 50, 'colors' => $i->colors, 'industries' => LibraryCatalog::tags($i->industry_tags),
            'alt' => $i->alt, 'retired' => $i->status !== LibraryItem::LISTED,
            'urls' => ['pc' => $this->catalog->url($i, 'pc'), 'm' => $this->catalog->url($i, 'm'), 'thumb' => $this->catalog->url($i, 'thumb')],
            'license' => ['type' => $i->source['type'] ?? '', 'name' => $i->source['license'] ?? ''],
        ];
    }
}
