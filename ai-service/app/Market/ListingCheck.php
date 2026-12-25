<?php

namespace App\Market;

use App\Extensions\ExtException;
use App\Extensions\SecretScanner;
use App\Extensions\Wording;
use Illuminate\Support\Arr;

/** 上架打包前再查一遍：小工具里写的每一处文字都会跟着到别的企业，里面不能有密钥。比搭建页打字的框多拦一样：平台自己的限时签名地址 */
final class ListingCheck
{
    /**
     * 哪几项里像是有密钥。只回我们自己的栏目名，不带内容。
     *
     * @param  array<string, mixed>  $out  ToolPorter::export 的结果，也就是真正要带走的那一份
     * @return list<string>
     */
    public static function badParts(array $out): array
    {
        $def = (array) ($out['definition'] ?? []);
        $logic = (array) ($def['logic'] ?? []);
        $flow = (array) ($logic['workflow'] ?? []);
        $parts = ['名字' => $out['name'] ?? '', '说明' => $out['description'] ?? '', '任务说明' => array_diff_key($logic, ['workflow' => 1, 'examples' => 1])];
        foreach (array_values((array) ($logic['examples'] ?? [])) as $i => $e) {
            $parts['第 '.($i + 1).' 条示例'] = $e;
        }
        foreach (['inputs' => '输入字段', 'outputs' => '输出字段'] as $side => $called) {
            foreach (array_values((array) ($def[$side] ?? [])) as $i => $p) {
                $p = (array) $p;
                $at = '第 '.($i + 1).' 个'.$called.'的';
                $parts += [$at.'字段名称' => $p['label'] ?? '', $at.'填写说明' => array_diff_key($p, ['key' => 1, 'type' => 1, 'label' => 1, 'default' => 1, 'enum' => 1, 'options' => 1, 'item' => 1, 'columns' => 1]),
                    $at.'默认值' => $p['default'] ?? '', $at.'选项' => [$p['enum'] ?? [], $p['options'] ?? []], $at.'列' => [$p['item'] ?? [], $p['columns'] ?? []]];
            }
        }
        foreach (array_values((array) ($flow['nodes'] ?? [])) as $i => $n) {
            $n = (array) $n;
            $at = '工作流第 '.($i + 1).' 步的';
            $config = (array) ($n['config'] ?? []);
            $parts += [$at.'名字' => [$n['name'] ?? '', $n['label'] ?? ''], $at.'任务说明' => array_diff_key($config, ['examples' => 1]), $at.'示例' => $config['examples'] ?? [],
                // 自己定义的输出项、判断条件、变量这些
                $at.'其他设置' => array_diff_key($n, ['id' => 1, 'type' => 1, 'config' => 1, 'name' => 1, 'label' => 1])];
        }
        // 上面没点到的（连线上的条件、以后新加的设置、读写声明里另写的名称）
        $labels = array_column(array_filter([...(array) ($def['inputs'] ?? []), ...(array) ($def['outputs'] ?? [])], 'is_array'), 'label');
        $parts['其他设置'] = [array_diff_key($def, ['inputs' => 1, 'outputs' => 1, 'logic' => 1]), array_diff_key($flow, ['nodes' => 1]),
            array_diff(array_filter(Arr::flatten([$out['reads'] ?? [], $out['writes'] ?? []]), 'is_string'), $labels)];

        return array_keys(array_filter($parts, static fn (mixed $v): bool => array_filter(Arr::flatten([$v]), static fn (mixed $s): bool => is_string($s) && (SecretScanner::hit($s) || SecretScanner::inWords($s))) !== []));
    }

    /**
     * 这句话会进打包记录和安装服务的日志：只写编号和哪一项，名字也不写（名字本身可能就是那一串）。
     * 最多列 5 处：安装服务只留前 300 个字，列多了「怎么办」那半句会被截掉。
     *
     * @param  list<string>  $parts
     */
    public static function say(int $id, array $parts): string
    {
        $shown = array_slice($parts, 0, 5);
        // 页面上改不了、或者看不出在哪的几处，说一句怎么办
        $how = array_keys(array_filter([
            '默认值在页面上改不了，请把那个字段删掉重新加' => preg_grep('/的默认值$/u', $shown),
            '步骤里的示例在页面上改不了，请把那一步删掉重新加' => preg_grep('/步的示例$/u', $shown),
            '「其他设置」指步骤里的输出项、判断条件和变量，请打开看一遍' => preg_grep('/其他设置$/u', $shown),
        ]));

        return Wording::of('AI 小工具')."（编号 {$id}）的「".implode('」「', $shown).'」'.(count($parts) > 5 ? '等 '.count($parts).' 处' : '').'里像是带了密钥或密码。请删掉，'
            // 名字和说明改了就算数，别的要发布了才会带走
            .(array_diff($parts, ['名字', '说明']) === [] ? '再来上架' : '改完要先发布，再来上架')
            .(str_contains(implode('', $parts), '工作流') ? '（工作流从「开始」算第 1 步）' : '').'。'
            .($how === [] ? '' : implode('；', $how).'。').ExtException::SPACE_IT;
    }
}
