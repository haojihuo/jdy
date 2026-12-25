<?php

namespace App\SiteTemplate;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Models\Site;
use App\Site\SiteService;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use Illuminate\Support\Facades\DB;

/**
 * 换模板、换回（契约 74 §6）。只动样子：主题、颜色字体、导航页脚和区块的变体；文字、图片、页面、区块一个不增不减。
 * 保存走 SiteService::saveConfig，校验、版本冲突、来源权限和平时编辑一样。只改草稿。
 */
class TemplateSwitcher
{
    private const LOOK = ['primary', 'accent', 'font'];

    public function __construct(
        private readonly SiteService $sites,
        private readonly ThemeRegistry $themes,
        private readonly SectionRegistry $sections,
        private readonly TemplateCatalog $catalog,
    ) {}

    /**
     * 算出换成 $key 以后的配置，不保存。
     *
     * @param  string  $colors  template 用模板的颜色字体 / mine 保留现在的
     * @return array{config: array<string, mixed>, before: array<string, mixed>, changes: list<string>}
     */
    public function plan(array $config, string $key, string $colors): array
    {
        $to = $this->catalog->pick($key);
        $from = $this->themes->get((string) ($config['theme'] ?? ''));
        $before = ['theme' => (string) ($config['theme'] ?? ''), 'look' => [], 'slots' => [], 'sections' => []];
        $changes = ['版式、标题样式和动画换成「'.$to['name'].'」'];

        $config['theme'] = $key;
        $brand = (array) ($config['brand'] ?? []);
        $before['look'] = array_intersect_key($brand, array_flip(self::LOOK));
        if ($colors === 'template') {
            $brand = array_diff_key($brand, array_flip(self::LOOK));
        } elseif (isset($brand['font']) && ! in_array($brand['font'], (array) ($to['customizable']['font']['enum'] ?? []), true)) {
            unset($brand['font']);
        }
        $config['brand'] = $brand;
        if ($before['look'] !== array_intersect_key($brand, array_flip(self::LOOK))) {
            $changes[] = '你自己改过的颜色和标题字体，换成模板的';
        }

        foreach (['header' => 'nav', 'footer' => 'footer'] as $slot => $def) {
            $v = $this->variant((array) ($config[$slot] ?? []), $to['defaults'][$def] ?? null, $def);
            if ($v !== null) {
                $before['slots'][$slot] = ['type' => $config[$slot]['type'], 'from' => $config[$slot]['variant'] ?? null, 'to' => $v];
                $config[$slot]['variant'] = $v;
                $changes[] = $slot === 'header' ? '导航的样子' : '页脚的样子';
            }
        }
        $n = 0;
        foreach ((array) ($config['pages'] ?? []) as $i => $p) {
            foreach ((array) ($p['sections'] ?? []) as $j => $s) {
                $type = (string) ($s['type'] ?? '');
                $v = $type === 'text_image' ? null : $this->variant((array) $s, $to['defaults'][$type] ?? null, $type);
                if ($v === null || ($type === 'hero' && ! self::heroFits((array) $s, $v))) {
                    continue;
                }
                $before['sections'][] = ['page' => $p['key'], 'id' => $s['id'], 'type' => $type, 'from' => $s['variant'], 'to' => $v];
                $config['pages'][$i]['sections'][$j]['variant'] = $v;
                $n++;
            }
        }
        if ($n > 0) {
            $changes[] = $n.' 个区块的排列方式';
        }
        if ($from !== null && ($from['dark'] ?? false) !== $to['dark']) {
            $changes[] = $to['dark'] ? '整站变成深色底' : '整站变成浅色底';
        }

        return ['config' => $config, 'before' => $before, 'changes' => $changes];
    }

    /** 要换成的变体；不用换、没有这种变体、不是这种区块（比如合作伙伴的）→ null */
    private function variant(array $sec, mixed $want, string $type): ?string
    {
        if (! is_string($want) || ($sec['type'] ?? '') !== $type || ($sec['variant'] ?? '') === $want) {
            return null;
        }

        return in_array($want, (array) ($this->sections->get($type)['variants'] ?? []), true) ? $want : null;
    }

    /** 首屏：视频不动；只有一张时不改成轮播，多张时不改成单图（会少显示内容） */
    private static function heroFits(array $s, string $v): bool
    {
        $n = count((array) ($s['props']['slides'] ?? []));

        return ($s['variant'] ?? '') !== 'video' && (($v === 'carousel' && $n > 1) || ($v === 'single' && $n <= 1));
    }

    public function use(Site $site, SiteActor $actor, string $key, string $colors, ?int $revision): Site
    {
        return DB::transaction(function () use ($site, $actor, $key, $colors, $revision): Site {
            $locked = $this->lock($site, $revision);
            $from = (string) $locked->theme;
            if ($from === $key) {
                throw new SiteException(409, 'SITE_TEMPLATE_SAME', '现在用的就是这套模板');
            }
            $p = $this->plan($this->sites->config($locked), $key, $colors);
            $saved = $this->sites->saveConfig($locked, $actor, $p['config'], (int) $locked->revision);
            DB::table('site_template_switches')->insert([
                'site_id' => $saved->id, 'company_id' => $saved->company_id, 'from_theme' => $from, 'to_theme' => $key,
                'before' => json_encode($p['before'], JSON_UNESCAPED_UNICODE), 'actor_type' => $actor->type, 'created_by' => $actor->userId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $keep = DB::table('site_template_switches')->where('site_id', $saved->id)->orderByDesc('id')->limit(20)->pluck('id');
            DB::table('site_template_switches')->where('site_id', $saved->id)->where('from_theme', '!=', '')->where('id', '<', (int) $keep->min())->delete();
            SiteAudit::record($actor, 'template_use', $saved, ['from' => $from, 'to' => $key, 'colors' => $colors, 'revision' => $saved->revision]);

            return $saved;
        });
    }

    /** 能换回的那一次：没换回过、换成的就是现在这套、原来那套还能用 */
    public function last(Site $site): ?object
    {
        $row = DB::table('site_template_switches')->where('site_id', $site->id)->where('from_theme', '!=', '')
            ->whereNull('undone_at')->where('to_theme', $site->theme)->orderByDesc('id')->first();

        return $row !== null && $this->themes->usable((string) $row->from_theme) ? $row : null;
    }

    /** 只还原样子：换模板以后改过的文字、加减的区块都保留 */
    public function undo(Site $site, SiteActor $actor, ?int $revision): Site
    {
        return DB::transaction(function () use ($site, $actor, $revision): Site {
            $locked = $this->lock($site, $revision);
            $row = $this->last($locked) ?? throw new SiteException(409, 'SITE_TEMPLATE_NO_UNDO', '没有可以换回的模板');
            $before = (array) json_decode((string) $row->before, true);
            $config = $this->sites->config($locked);
            $config['theme'] = (string) $row->from_theme;
            $config['brand'] = array_diff_key((array) ($config['brand'] ?? []), array_flip(self::LOOK)) + (array) ($before['look'] ?? []);
            foreach ((array) ($before['slots'] ?? []) as $slot => $b) {
                if (($config[$slot]['type'] ?? '') === $b['type'] && ($config[$slot]['variant'] ?? '') === $b['to']) {
                    $config[$slot]['variant'] = $b['from'];
                }
            }
            $was = [];
            foreach ((array) ($before['sections'] ?? []) as $b) {
                $was[$b['page'].'/'.$b['id']] = $b;
            }
            foreach ($config['pages'] as $i => $p) {
                foreach ($p['sections'] as $j => $s) {
                    $b = $was[$p['key'].'/'.$s['id']] ?? null;
                    if ($b !== null && $s['type'] === $b['type'] && $s['variant'] === $b['to']) {
                        $config['pages'][$i]['sections'][$j]['variant'] = $b['from'];
                    }
                }
            }
            $saved = $this->sites->saveConfig($locked, $actor, $config, (int) $locked->revision);
            DB::table('site_template_switches')->where('id', $row->id)->update(['undone_at' => now(), 'updated_at' => now()]);
            SiteAudit::record($actor, 'template_undo', $saved, ['from' => $row->to_theme, 'to' => $row->from_theme, 'revision' => $saved->revision]);

            return $saved;
        });
    }

    private function lock(Site $site, ?int $revision): Site
    {
        /** @var Site $locked */
        $locked = Site::query()->lockForUpdate()->findOrFail($site->id);
        if ($revision !== null && $revision !== (int) $locked->revision) {
            throw SiteException::conflict((int) $locked->revision);
        }

        return $locked;
    }
}
