<?php

namespace App\SiteLibrary;

/**
 * 首屏衬底的颜色：平台素材自己的底色（导入时从图上取，不用清单里的 colors，那个不一定是底色）。
 * 导航、手机端文字下面垫这个颜色，既看不出边界，又保证文字对比度不低于 4.5（按图上最不利的纯黑、纯白像素算）。
 * 电脑端文字后面只在需要时才垫：导入时记下文字区最暗、最亮的小块，渲染时按实际字色和遮罩算出刚好够的浓度，本来就够的不垫。
 */
class HeroTone
{
    private const DARK_TEXT = [31, 41, 55];   // 与 library.css 的 #1f2937 一致

    private const LIGHT_TEXT = [255, 255, 255];

    /**
     * 取底色：电脑版取横幅裁切后顶上那一条的左半边（导航所在），手机版取上半部（文字所在）。
     *
     * 另外记电脑版文字区（左半边）的底色 t 和最暗、最亮的小块 lo、hi。
     *
     * 居中排版的文字区在画面中间，另记 clo、chi；底色仍用左边空白处的 t，中间多半压着图形，取出来的颜色会显出一块。
     *
     * @return array{pc: string, m: string, t: string, lo: string, hi: string, clo: string, chi: string}|null 图读不出来 → null（渲染时退回清单颜色）
     */
    public static function sample(string $pc, string $m, int $focusY): ?array
    {
        $a = self::median($pc, static fn (int $w, int $h): array => [0, (int) round(($h - $w * 520 / 1920) * $focusY / 100), (int) ($w * .45), (int) ($w * 110 / 1920)]);
        $b = self::median($m, static fn (int $w, int $h): array => [0, 0, $w, (int) ($h * .45)]);

        // 文字区：屏宽 1366、1920、2560（横幅加高到 691）时文字框在图上的位置，框高按两行标题、三行副标题加按钮
        $t = self::extremes($pc, static function (int $w, int $h) use ($focusY): array {
            $boxes = [];
            foreach ([[1366, 520, 137, 657, 130, 310], [1920, 520, 414, 926, 130, 310], [2560, 691, 734, 1254, 206, 330]] as [$view, $tall, $x1, $x2, $y, $high]) {
                $scale = max($view / $w, $tall / $h);
                $cut = ($h * $scale - $tall) * $focusY / 100;
                $boxes[] = [(int) ($x1 / $view * $w), (int) (($cut + $y) / $scale), (int) (($x2 - $x1) / $view * $w), (int) ($high / $scale)];
                // 宽屏上图是放大的，照图上 5 像素取块会把小亮斑、小暗斑平均掉：再按屏幕上 5 像素取，横竖各错开三分之一块。
                // 标题、副标题写满（40、120 字）又没有按钮时，2560 宽下字最低到 526；再往下没有字，不为它加深
                for ($i = 0; $view >= 1920 && $i < 9; $i++) {
                    [$dx, $dy] = [$i % 3, intdiv($i, 3)];
                    $cols = intdiv($x2 - $x1, 5) - min(1, $dx);
                    $rows = intdiv(min($high, 320), 5) - min(1, $dy);
                    $boxes[] = [(int) round(($x1 + $dx * 5 / 3) / $scale), (int) round(($cut + $y + $dy * 5 / 3) / $scale), (int) round($cols * 5 / $scale), (int) round($rows * 5 / $scale), $cols, $rows];
                }
            }

            return $boxes;
        });

        // 居中排版的文字区：标题最宽 820，上下位置同上
        $c = self::extremes($pc, static function (int $w, int $h) use ($focusY): array {
            $boxes = [];
            foreach ([[1366, 520, 130, 310], [1920, 520, 130, 310], [2560, 691, 206, 330]] as [$view, $tall, $y, $high]) {
                $scale = max($view / $w, $tall / $h);
                $cut = ($h * $scale - $tall) * $focusY / 100;
                $boxes[] = [(int) (($view / 2 - 410) / $view * $w), (int) (($cut + $y) / $scale), (int) (820 / $view * $w), (int) ($high / $scale)];
            }

            return $boxes;
        });

        return $a !== null && $b !== null && $t !== null && $c !== null ? ['pc' => $a, 'm' => $b] + $t + ['clo' => $c['lo'], 'chi' => $c['hi']] : null;
    }

    /**
     * @param  array{pc: string, m: string, t?: string, lo?: string, hi?: string, clo?: string, chi?: string}  $bg
     * @param  bool  $dark  这张用深色字
     * @param  int  $overlay  首屏遮罩 0–80
     * @param  bool  $center  首屏是居中排版
     * @return array{nav: string, text: string, desk: ?string} rgba()；nav 垫在遮罩下面，text（手机）、desk（电脑，不需要就是 null）垫在遮罩上面
     */
    public static function scrims(array $bg, bool $dark, int $overlay, bool $center = false): array
    {
        $to = $dark ? 255 : 0;
        $o = max(0, min(80, $overlay)) / 100;
        $lift = static fn (string $hex): array => array_map(static fn (int $v): float => $v * (1 - $o) + $to * $o, self::rgb($hex));
        $shown = $lift($bg['m']);
        $worst = ($center ? 'c' : '').($dark ? 'lo' : 'hi');

        return [
            'nav' => self::scrim(self::rgb($bg['pc']), $dark, 255 - $to),
            'text' => self::scrim($shown, $dark, (255 - $to) * (1 - $o) + $to * $o),
            'desk' => isset($bg['t'], $bg[$worst]) ? self::desk($lift($bg['t']), $dark, $lift($bg[$worst])) : null,
        ];
    }

    /**
     * 电脑端文字衬底：从 0 往上加，刚好够就停。
     *
     * @param  array<int, float>  $c
     * @param  array<int, float>  $worst  文字区最不利的小块（已经算上遮罩）
     */
    private static function desk(array $c, bool $dark, array $worst): ?string
    {
        // 副标题：白字有 10% 透明，按实际显示的颜色算
        $ok = static fn (array $b): bool => self::contrast($dark ? self::DARK_TEXT : array_map(static fn ($v): float => 229.5 + $v * .1, $b), $b) >= 4.8;
        if ($ok($worst)) {
            return null;
        }
        $to = $dark ? 255 : 0;
        for ($i = 0; $i < 40 && self::contrast($dark ? self::DARK_TEXT : self::LIGHT_TEXT, $c) < 6.6; $i++) {
            $c = array_map(static fn ($v): float => $v + ($to - $v) * .06, $c);
        }
        for ($a = .04; $a < 1; $a += .02) {
            if ($ok(array_map(static fn ($v, $w): float => $v * $a + $w * (1 - $a), $c, $worst))) {
                break;
            }
        }

        return sprintf('rgba(%d,%d,%d,%.2F)', round($c[0]), round($c[1]), round($c[2]), min(1, $a));
    }

    /** @param array<int, int|float> $c  底色；$worst 图上最不利的灰度 */
    private static function scrim(array $c, bool $dark, float $worst): string
    {
        $text = $dark ? self::DARK_TEXT : self::LIGHT_TEXT;
        $to = $dark ? 255 : 0;
        // 底色本身不够深 / 不够浅：朝黑 / 白靠，够了就停
        for ($i = 0; $i < 40 && self::contrast($text, $c) < 6.6; $i++) {
            $c = array_map(static fn ($v): float => $v + ($to - $v) * .06, $c);
        }
        // 副标题有一点透明，所以按 5.6 留余量
        for ($a = .6; $a < 1; $a += .02) {
            if (self::contrast($text, array_map(static fn ($v): float => $v * $a + $worst * (1 - $a), $c)) >= 5.6) {
                break;
            }
        }

        return sprintf('rgba(%d,%d,%d,%.2F)', round($c[0]), round($c[1]), round($c[2]), min(1, $a));
    }

    /**
     * @param  array<int, int|float>  $a
     * @param  array<int, int|float>  $b
     */
    public static function contrast(array $a, array $b): float
    {
        $l = static function (array $c): float {
            $f = static fn (float $v): float => ($v /= 255) <= .04045 ? $v / 12.92 : (($v + .055) / 1.055) ** 2.4;

            return .2126 * $f((float) $c[0]) + .7152 * $f((float) $c[1]) + .0722 * $f((float) $c[2]);
        };
        [$x, $y] = [$l($a), $l($b)];

        return (max($x, $y) + .05) / (min($x, $y) + .05);
    }

    /** @return array<int, int> */
    private static function rgb(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /**
     * 几块区域合起来的中位颜色，和最暗、最亮的小块（每块约 5×5 像素取平均，单个噪点不算）。
     * 区域是 [x, y, 宽, 高]；后面再带列数、行数的只用来找最暗、最亮，不参与中位颜色。
     *
     * @return array{t: string, lo: string, hi: string}|null
     */
    private static function extremes(string $file, \Closure $boxes): ?array
    {
        $src = is_file($file) ? @imagecreatefromwebp($file) : false;
        if ($src === false) {
            return null;
        }
        $ch = [[], [], []];
        $lo = $hi = null;
        foreach ($boxes(imagesx($src), imagesy($src)) as $box) {
            [$x, $y, $w, $h] = $box;
            $cols = $box[4] ?? max(1, intdiv($w, 5));
            $rows = $box[5] ?? max(1, intdiv($h, 5));
            $d = imagecreatetruecolor($cols, $rows);
            imagecopyresampled($d, $src, 0, 0, $x, $y, $cols, $rows, $w, $h);
            for ($i = 0; $i < $cols * $rows; $i++) {
                $v = imagecolorat($d, $i % $cols, intdiv($i, $cols));
                $c = [$v >> 16 & 255, $v >> 8 & 255, $v & 255];
                $l = self::contrast($c, [0, 0, 0]);   // 与黑色的对比度随亮度单调上升
                $lo = $lo === null || $l < $lo[0] ? [$l, $c] : $lo;
                $hi = $hi === null || $l > $hi[0] ? [$l, $c] : $hi;
                foreach (isset($box[4]) ? [] : $c as $k => $p) {
                    $ch[$k][] = $p;
                }
            }
        }
        $hex = static fn (array $c): string => vsprintf('#%02x%02x%02x', $c);

        return ['t' => $hex(array_map(static function (array $v): int {
            sort($v);

            return $v[intdiv(count($v), 2)];
        }, $ch)), 'lo' => $hex($lo[1]), 'hi' => $hex($hi[1])];
    }

    /** 一块区域的中位颜色（少量图形、纹理不影响） */
    private static function median(string $file, \Closure $box): ?string
    {
        $src = is_file($file) ? @imagecreatefromwebp($file) : false;
        if ($src === false) {
            return null;
        }
        [$x, $y, $w, $h] = $box(imagesx($src), imagesy($src));
        $d = imagecreatetruecolor(24, 24);
        imagecopyresampled($d, $src, 0, 0, max(0, $x), max(0, $y), 24, 24, max(1, $w), max(1, $h));
        $ch = [[], [], []];
        for ($i = 0; $i < 576; $i++) {
            $c = imagecolorat($d, $i % 24, intdiv($i, 24));
            $ch[0][] = $c >> 16 & 255;
            $ch[1][] = $c >> 8 & 255;
            $ch[2][] = $c & 255;
        }

        return '#'.implode('', array_map(static function (array $v): string {
            sort($v);

            return sprintf('%02x', $v[288]);
        }, $ch));
    }
}
