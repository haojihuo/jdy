<?php

namespace Tests\Feature\SiteTemplate;

use App\Site\Catalog\ThemeRegistry;
use App\SiteLibrary\Models\LibraryItem;

trait TemplateSupport
{
    /** 示例内容用到的平台素材：测试库里放同名的假记录 */
    protected function fakeLibrary(): void
    {
        $all = '';
        foreach ($this->templates() as $key) {
            $all .= file_get_contents(resource_path("themes/{$key}/demo.json"));
        }
        preg_match_all('/lib:([a-z0-9]+-\d+)/', $all, $m);
        foreach (array_unique($m[1]) as $id) {
            $files = [];
            foreach (['pc' => [1920, 800], 'm' => [1080, 1200], 'thumb' => [480, 200], 'pc1280' => [1280, 533], 'm720' => [720, 800], 'm480' => [480, 533]] as $size => [$w, $h]) {
                $files[$size] = ['file' => "{$id}-{$size}.0123456789abcdef.webp", 'w' => $w, 'h' => $h, 'bytes' => 1000];
            }
            LibraryItem::query()->create(['id' => $id, 'style' => explode('-', $id)[0], 'style_title' => '测试', 'name' => $id, 'kind' => 'photo', 'text' => 'light', 'align' => 'left', 'overlay' => 30, 'focus_y' => 50, 'colors' => ['#030911', '#102e4c', '#2f4e6e'], 'bg' => ['pc' => '#030812', 'm' => '#03060b', 't' => '#040913', 'lo' => '#01040a', 'hi' => '#196990', 'clo' => '#02040b', 'chi' => '#f7ffff'], 'color_tags' => '', 'industry_tags' => '', 'alt' => $id, 'files' => $files, 'source' => [], 'status' => LibraryItem::LISTED]);
        }
    }

    /** @return list<string> */
    protected function templates(): array
    {
        return array_keys(array_filter(app(ThemeRegistry::class)->all(), fn ($t) => $t['template'] ?? false));
    }

    /** 客户现在能选的（不含等换照片的） @return list<string> */
    protected function offered(): array
    {
        return array_values(array_diff($this->templates(), \App\SiteTemplate\TemplateCatalog::WAITING));
    }
}
