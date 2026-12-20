<?php

namespace App\SitePartnerKit;

/**
 * 工作台「新建」的起始文件：blank = 最小可用包（不含截图，提交前要上传）；example = 示例包（Starter/example-*，与
 * product/site-handoff/Q2-example/ 同内容），manifest 里的 key / name 换成服务商填的。
 */
final class StarterKit
{
    /** @return array<string, string> path => bytes */
    public static function files(string $kind, string $key, string $name, bool $example): array
    {
        if ($example) {
            $dir = __DIR__.'/Starter/example-'.($kind === 'theme' ? 'theme' : 'section');
            $files = [];
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = substr($f->getPathname(), strlen($dir) + 1);
                $files[str_replace(DIRECTORY_SEPARATOR, '/', $rel)] = (string) file_get_contents($f->getPathname());
            }
            $m = json_decode($files['manifest.json'], true);
            $m['key'] = $key;
            $m['name'] = $name;
            $files['manifest.json'] = self::json($m);
            ksort($files);

            return $files;
        }
        if ($kind === 'theme') {
            return [
                'manifest.json' => self::json([
                    'format' => 1, 'kind' => 'theme', 'key' => $key, 'name' => $name, 'description' => '', 'version' => '1.0.0',
                    'base' => 'steady-blue', 'dark' => false, 'industry' => [], 'tags' => [],
                    'tokens' => ['--p' => '#1F5FBF', '--a' => '#F29B30'],
                    'customizable' => [
                        'primary' => ['title' => '主色', 'var' => '--p', 'default' => '#1F5FBF', 'format' => 'color'],
                        'accent' => ['title' => '辅色', 'var' => '--a', 'default' => '#F29B30', 'format' => 'color'],
                    ],
                    'defaults' => (object) [],
                ]),
                'style.css' => "/* 主题样式（整站生效）。规则见《服务商开发指南》§5 */\n.btn { border-radius: var(--r, 4px); }\n",
            ];
        }

        return [
            'manifest.json' => self::json([
                'format' => 1, 'kind' => 'section', 'key' => $key, 'name' => $name, 'description' => '', 'version' => '1.0.0',
                'category' => '其他', 'tags' => [], 'variants' => [['key' => 'default', 'name' => '默认']],
                'collection' => false, 'behaviors' => [], 'themes' => ['steady-blue', 'tech-dark', 'clean-white'],
            ]),
            'schema.json' => self::json([
                'type' => 'object',
                'properties' => [
                    'title' => ['type' => 'string', 'title' => '标题', 'maxLength' => 40, 'default' => '标题'],
                    'text' => ['type' => 'string', 'title' => '说明', 'format' => 'textarea', 'maxLength' => 300],
                ],
                'required' => ['title'],
            ]),
            'templates/default.mustache' => "<div class=\"wrap\">\n  <h2 class=\"t\">{{props.title}}</h2>\n  {{#props.text}}<p class=\"d\">{{nl2br:props.text}}</p>{{/props.text}}\n</div>\n",
            'style.css' => "/* 选择器自动加作用域；& = 区块根 */\n.wrap { max-width: 1100px; margin: 0 auto; padding: 48px 20px; }\n.t { color: var(--p); }\n.d { color: var(--tx2, #5b6472); line-height: 1.8; }\n",
            'fixture.json' => self::json(['props' => ['title' => '示例标题', 'text' => "一段示例说明\n第二行"]]),
        ];
    }

    private static function json(mixed $v): string
    {
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }
}
