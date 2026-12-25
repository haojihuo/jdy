<?php

namespace App\SiteLibrary;

use App\Site\Config\Formats;
use App\SiteLibrary\Models\LibraryItem;

/**
 * 平台素材的查询与地址（渲染、校验、接口共用）。引用写法 `lib:<id>`：
 * 只有库里真实存在的 id 才认；对外地址只由库里登记的文件名拼成，引用里的内容不会进地址。
 * 下架（retired）的照样能查到——已经用上的官网不能坏图，只是不再出现在选择列表里。
 */
class LibraryCatalog
{
    /** @var array<string, ?LibraryItem> */
    private array $memo = [];

    /** `lib:<id>` → id；写法不对 → null */
    public static function idOf(mixed $ref): ?string
    {
        return is_string($ref) && Formats::library($ref) ? substr(trim($ref), 4) : null;
    }

    public function get(string $id): ?LibraryItem
    {
        if (! array_key_exists($id, $this->memo)) {
            $this->memo[$id] = Formats::library('lib:'.$id) ? LibraryItem::query()->find($id) : null;
        }

        return $this->memo[$id];
    }

    public function byRef(mixed $ref): ?LibraryItem
    {
        $id = self::idOf($ref);

        return $id === null ? null : $this->get($id);
    }

    public function exists(string $ref): bool
    {
        return $this->byRef($ref) !== null;
    }

    /** $size：pc / m / thumb */
    public function url(LibraryItem $item, string $size): ?string
    {
        $file = (string) ($item->files[$size]['file'] ?? '');

        return preg_match('/^[a-z0-9][a-z0-9-]{1,70}\.[a-f0-9]{16}\.webp$/', $file) === 1 ? config('site_library.url_prefix').'/'.$file : null;
    }

    /**
     * 按尺寸取图：pc（横图 1280 / 1920）、m（竖图 480 / 720 / 1080）。小尺寸由 site:library-sizes 生成，没生成过的就只有原图。
     *
     * @return array{pc: string, m: string}
     */
    public function srcsets(LibraryItem $item): array
    {
        $out = [];
        foreach (['pc' => ['pc1280' => 1280, 'pc' => 1920], 'm' => ['m480' => 480, 'm720' => 720, 'm' => 1080], 'phone' => ['m480' => 480, 'm720' => 720]] as $kind => $sizes) {
            $set = [];
            foreach ($sizes as $size => $w) {
                $u = $this->url($item, $size);
                if ($u !== null) {
                    $set[] = $u.' '.$w.'w';
                }
            }
            if ($set !== []) {
                $out[$kind] = implode(', ', $set);
            }
        }

        return $out;
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    /** 配置里有没有用到平台素材或深色字：只有用到的官网才加那份样式（没用到的官网输出一字不变） */
    public static function used(array $config): bool
    {
        $json = (string) json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return preg_match('/"lib:[a-z0-9][a-z0-9-]{1,62}"|"text_color":"dark"/', $json) === 1;
    }

    /** @return list<string> `|a|b|` → [a, b] */
    public static function tags(string $s): array
    {
        return array_values(array_filter(explode('|', $s), static fn (string $x): bool => $x !== ''));
    }
}
