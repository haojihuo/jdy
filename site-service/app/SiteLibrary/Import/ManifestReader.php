<?php

namespace App\SiteLibrary\Import;

use App\Site\Config\Formats;

/**
 * 读一个风格目录（manifest.json + img/）并逐项校验（契约 §2–§4）。只读，不写任何东西。
 * 有一条错误就整个目录不导入：清单和图片必须是一整份对得上的。
 */
class ManifestReader
{
    private const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/';

    /** 同一张图最多进几套（契约 §2，2026-12-23 放宽） */
    private const MAX_SETS = 2;

    private const MAX_MANIFEST = 8 * 1024 * 1024;

    /** @var list<string> */
    private array $errors = [];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @return array{style: string, title: string, items: list<array<string, mixed>>, sets: list<array<string, mixed>>, errors: list<string>, warnings: list<string>}
     */
    public function read(string $dir): array
    {
        $this->errors = [];
        $this->warnings = [];
        $out = ['style' => '', 'title' => '', 'items' => [], 'sets' => []];
        $root = realpath($dir);
        if ($root === false || ! is_dir($root)) {
            return $out + ['errors' => ['目录不存在：'.$dir], 'warnings' => []];
        }
        $file = $root.'/manifest.json';
        if (! is_file($file) || is_link($file) || ! is_readable($file) || filesize($file) > self::MAX_MANIFEST) {
            return $out + ['errors' => ['读不到 manifest.json（或太大、是软链接）'], 'warnings' => []];
        }
        $m = json_decode((string) file_get_contents($file), true);
        if (! is_array($m)) {
            return $out + ['errors' => ['manifest.json 不是合法的 JSON'], 'warnings' => []];
        }
        $style = $m['style'] ?? null;
        if (! is_string($style) || preg_match('/^[a-z][a-z0-9]{1,20}$/', $style) !== 1) {
            return $out + ['errors' => ['style 只能是小写字母、数字'], 'warnings' => []];
        }
        $out['style'] = $style;
        $out['title'] = $this->text($m['title'] ?? null, 40, 'title') ?? '';
        $rawItems = $m['items'] ?? null;
        $rawSets = $m['sets'] ?? [];
        if (! is_array($rawItems) || ! array_is_list($rawItems) || $rawItems === []) {
            $this->errors[] = 'items 应为非空列表';
            $rawItems = [];
        }
        if (! is_array($rawSets) || ! array_is_list($rawSets)) {
            $this->errors[] = 'sets 应为列表';
            $rawSets = [];
        }
        $byId = [];
        foreach ($rawItems as $i => $raw) {
            $item = $this->item($root, $style, is_array($raw) ? $raw : [], 'items['.$i.']', $i);
            if ($item === null) {
                continue;
            }
            if (isset($byId[$item['id']])) {
                $this->errors[] = $item['id'].'：id 重复';

                continue;
            }
            $byId[$item['id']] = $item;
        }
        $owner = [];
        $seen = [];
        foreach ($rawSets as $i => $raw) {
            $set = $this->set($style, is_array($raw) ? $raw : [], 'sets['.$i.']', $i, $byId, $owner);
            if ($set === null) {
                continue;
            }
            if (isset($seen[$set['id']])) {
                $this->errors[] = $set['id'].'：套装 id 重复';

                continue;
            }
            $seen[$set['id']] = true;
            $out['sets'][] = $set;
        }
        $out['items'] = array_values($byId);
        $hash = [];
        foreach ($out['items'] as $it) {
            $h = $it['images']['pc']['hash'] ?? null;
            if ($h !== null && isset($hash[$h])) {
                $this->errors[] = $it['id'].'：图片和 '.$hash[$h].' 完全相同';
            }
            $hash[$h ?? ''] = $it['id'];
        }

        return $out + ['errors' => $this->errors, 'warnings' => $this->warnings];
    }

    /** @return array<string, mixed>|null */
    private function item(string $root, string $style, array $r, string $at, int $sort): ?array
    {
        $id = $this->id($r['id'] ?? null, $style, $at);
        if ($id === null) {
            return null;
        }
        $n = count($this->errors);
        $colors = $r['colors'] ?? null;
        if (! is_array($colors) || $colors === [] || count($colors) > 12 || array_filter($colors, static fn ($c): bool => ! is_string($c) || ! Formats::color($c)) !== []) {
            $this->errors[] = $id.'：colors 应为 1–12 个 #RRGGBB';
            $colors = [];
        }
        $item = [
            'id' => $id,
            'name' => $this->text($r['name'] ?? null, 80, $id.'：name'),
            'kind' => $this->oneOf($r['kind'] ?? null, ['banner', 'slide'], $id.'：kind'),
            'text' => $this->oneOf($r['text'] ?? null, ['light', 'dark'], $id.'：text'),
            'align' => $this->oneOf($r['align'] ?? null, ['left', 'center'], $id.'：align'),
            'overlay' => $this->int($r['overlay'] ?? null, 0, 80, $id.'：overlay'),
            // 电脑端横幅上下取景，可不写（居中）
            'focus_y' => array_key_exists('focus_y', $r) ? $this->int($r['focus_y'], 0, 100, $id.'：focus_y') : 50,
            'colors' => array_values(array_map(static fn ($c): string => strtolower((string) $c), $colors)),
            'industries' => $this->industries($r['industries'] ?? null, $id),
            'alt' => $this->text($r['alt'] ?? null, 80, $id.'：alt'),
            'source' => $this->source($r['source'] ?? null, $id),
            'images' => $this->images($root, $id),
            'sort' => $sort,
        ];

        return count($this->errors) === $n ? $item : null;
    }

    /**
     * @param  array<string, array<string, mixed>>  $items
     * @param  array<string, list<string>>  $owner  图片 id => 已经用了它的套装
     * @return array<string, mixed>|null
     */
    private function set(string $style, array $r, string $at, int $sort, array $items, array &$owner): ?array
    {
        $id = $this->id($r['id'] ?? null, $style, $at);
        if ($id === null) {
            return null;
        }
        $n = count($this->errors);
        $ids = $r['items'] ?? null;
        if (! is_array($ids) || ! array_is_list($ids) || count($ids) < 2 || count($ids) > 6 || array_filter($ids, static fn ($x): bool => ! is_string($x)) !== []) {
            $this->errors[] = $id.'：items 应为 2–6 个图片 id（首屏最多 6 张）';
            $ids = [];
        } elseif (count($ids) !== 3) {
            $this->warnings[] = $id.'：契约是每套 3 张，这套 '.count($ids).' 张';
        }
        foreach (array_count_values($ids) as $x => $times) {
            $x = (string) $x;
            if ($times > 1) {
                $this->errors[] = $id.'：图片 '.mb_substr($x, 0, 64).' 在这一套里出现了 '.$times.' 次（同一套里不能重复）';
            }
            if (! isset($items[$x])) {
                $this->errors[] = $id.'：引用的图片 '.mb_substr($x, 0, 64).' 不在清单里（或那张图没通过检查）';
            } elseif (count($owner[$x] ?? []) >= self::MAX_SETS) {
                $this->errors[] = $id.'：图片 '.$x.' 已经在 '.implode('、', $owner[$x]).' 里（一张图最多进 '.self::MAX_SETS.' 套）';
            }
            $owner[$x][] = $id;
        }
        $set = [
            'id' => $id,
            'name' => $this->text($r['name'] ?? null, 80, $id.'：name'),
            'items' => $ids,
            'industries' => $this->industries($r['industries'] ?? null, $id),
            'height' => $this->int($r['height'] ?? null, 300, 800, $id.'：height'),
            'interval' => $this->int($r['interval'] ?? null, 3, 10, $id.'：interval'),
            'sort' => $sort,
        ];

        return count($this->errors) === $n ? $set : null;
    }

    private function id(mixed $v, string $style, string $at): ?string
    {
        if (! is_string($v) || strlen($v) > 50 || preg_match(self::ID, $v) !== 1 || ! str_starts_with($v, $style.'-')) {
            $this->errors[] = $at.'：id 应为「'.$style.'-」开头的小写字母、数字、横线（最多 50 位）';

            return null;
        }

        return $v;
    }

    private function text(mixed $v, int $max, string $at): ?string
    {
        $s = is_string($v) ? trim(Formats::stripControl($v)) : '';
        if ($s === '' || mb_strlen($s) > $max || preg_match('/[<>]/', $s) === 1) {
            $this->errors[] = $at.' 应为 1–'.$max.' 个字，不带尖括号';

            return null;
        }

        return $s;
    }

    /** @param list<string> $all */
    private function oneOf(mixed $v, array $all, string $at): ?string
    {
        if (! is_string($v) || ! in_array($v, $all, true)) {
            $this->errors[] = $at.' 只能是 '.implode(' / ', $all);

            return null;
        }

        return $v;
    }

    private function int(mixed $v, int $min, int $max, string $at): ?int
    {
        if (is_float($v) && floor($v) === $v) {
            $v = (int) $v;
        }
        if (! is_int($v) || $v < $min || $v > $max) {
            $this->errors[] = $at." 应为 {$min}–{$max} 的整数";

            return null;
        }

        return $v;
    }

    /** @return list<string> */
    private function industries(mixed $v, string $at): array
    {
        $vocab = (array) config('site_library.industries');
        if (! is_array($v) || $v === [] || array_filter($v, static fn ($x): bool => ! in_array($x, $vocab, true)) !== []) {
            $this->errors[] = $at.'：industries 只能用约定的行业词：'.implode('、', $vocab);

            return [];
        }

        return array_values(array_unique($v));
    }

    /** @return array<string, string> */
    private function source(mixed $v, string $id): array
    {
        $v = is_array($v) ? $v : [];
        $type = $this->oneOf($v['type'] ?? null, ['own', 'cc0', 'pd'], $id.'：source.type');
        $out = ['type' => (string) $type];
        foreach (['page', 'file', 'author', 'license', 'license_url', 'sha256', 'fetched_at'] as $k) {
            $s = $v[$k] ?? '';
            $out[$k] = is_string($s) ? mb_substr(trim(Formats::stripControl($s)), 0, 1000) : '';
        }
        if (in_array($type, ['cc0', 'pd'], true)) {
            foreach (['page', 'file', 'license_url'] as $k) {
                if (! Formats::httpUrl($out[$k])) {
                    $this->errors[] = $id.'：source.'.$k.' 要写 http(s) 地址（开源照片必须能查到来源和许可）';
                }
            }
            foreach (['license', 'fetched_at'] as $k) {
                if ($out[$k] === '') {
                    $this->errors[] = $id.'：source.'.$k.' 必填';
                }
            }
            if (preg_match('/^[a-f0-9]{64}$/', $out['sha256']) !== 1) {
                $this->errors[] = $id.'：source.sha256 应为 64 位小写十六进制';
            }
            if ($out['author'] === '') {
                $this->warnings[] = $id.'：没写作者';
            }
        } else {
            foreach (['page', 'file', 'license_url'] as $k) {
                // 自制图可以空着；写了非网址的（比如脚本名）照存，但不会当链接用
                if ($out[$k] !== '' && preg_match('/[<>"\']/', $out[$k]) === 1) {
                    $this->errors[] = $id.'：source.'.$k.' 含不允许的字符';
                }
            }
        }

        return $out;
    }

    /** @return array<string, array{path: string, hash: string, bytes: int, w: int, h: int}> */
    private function images(string $root, string $id): array
    {
        $out = [];
        foreach ((array) config('site_library.images') as $size => $spec) {
            $path = $root.'/img/'.$id.'-'.$size.'.webp';
            $label = $id.'-'.$size.'.webp';
            if (is_link($path) || ! is_file($path) || realpath($path) !== $path) {
                $this->errors[] = $label.'：文件不存在（或是软链接）';

                continue;
            }
            $bytes = (int) filesize($path);
            if ($bytes <= 0 || $bytes > $spec['max']) {
                $this->errors[] = $label.'：'.round($bytes / 1024).'KB，超过上限 '.round($spec['max'] / 1024).'KB';

                continue;
            }
            $data = (string) file_get_contents($path);
            $riff = strlen($data) >= 16 && str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' ? unpack('V', substr($data, 4, 4))[1] + 8 : 0;
            $info = $riff === strlen($data) ? @getimagesizefromstring($data) : false;
            if ($info === false || $info[2] !== IMAGETYPE_WEBP) {
                $this->errors[] = $label.'：不是完整的 WebP 图片';

                continue;
            }
            if ($info[0] !== $spec['w'] || $info[1] !== $spec['h']) {
                $this->errors[] = "{$label}：{$info[0]}×{$info[1]}，应为 {$spec['w']}×{$spec['h']}";

                continue;
            }
            $im = function_exists('imagecreatefromstring') ? @imagecreatefromstring($data) : null;
            if ($im === false) {
                $this->errors[] = $label.'：图片解不开';

                continue;
            }
            unset($im);
            $out[$size] = ['path' => $path, 'hash' => substr(hash('sha256', $data), 0, 16), 'bytes' => $bytes, 'w' => $info[0], 'h' => $info[1]];
        }

        return $out;
    }
}
