<?php

namespace App\Page\Assistant;

use App\Models\AssistEvent;
use App\Models\Page;
use App\Models\PageVersion;

/**
 * 拼给模型的话。
 *   系统提示 = 角色和流程（resources/assistant/system.md）+ 页面开发说明（docs/sdk.md，**每次现读**：
 *              SDK、组件库改了，助手下一次请求就按新的写）+ 两个范例（resources/assistant/examples.md）。
 *              系统提示里不放会变的东西（时间、页面内容），这样各家的缓存用得上。
 *   一轮任务的第一条用户消息 = 这是哪个页面、页面现在的清单和源码、前面说过什么、这一次的要求。
 */
final class Prompt
{
    private ?string $system = null;

    public function system(): string
    {
        if ($this->system !== null) {
            return $this->system;
        }
        $dir = rtrim((string) config('assistant.prompt_dir'), '/\\');
        $role = (string) @file_get_contents($dir.'/system.md');
        $sdk = (string) @file_get_contents((string) config('assistant.sdk_doc'));
        $examples = (string) @file_get_contents($dir.'/examples.md');
        if (trim($role) === '' || trim($sdk) === '') {
            throw new RunStop('INTERNAL', '页面助手的说明文件不全，干不了活。', false);
        }

        return $this->system = trim($role)
            ."\n\n---\n\n# 页面开发说明（数据清单、SDK、组件库）\n\n下面这份说明是给写页面的人看的，你写清单和代码都照它来。里面提到的 HTTP 接口你不用管（你用工具）。\n\n"
            .trim($sdk)
            ."\n\n---\n\n# 范例\n\n".trim($examples);
    }

    /**
     * 一轮任务的第一条用户消息。
     *
     * @param  array<string, mixed>|null  $manifest  助手开工时手上的清单草稿（页面当前版本的，或者上一轮没做完留下的）
     * @param  string  $draftNote  草稿的来历，空 = 就是页面当前版本
     */
    public function opening(Page $page, ?PageVersion $current, ?array $manifest, ?string $source, string $draftNote, string $history, string $text): string
    {
        $lines = [
            '【页面】',
            "名称：{$page->name}",
            "所在系统：系统 {$page->system_id}（数据源只能用这个系统里的）",
            '状态：'.($page->status === Page::PUBLISHED ? '已发布' : '没发布').($current ? "，现在的草稿是第 {$current->version_no} 版" : '，还没有内容（新页面）'),
            '',
        ];
        if (is_array($manifest)) {
            $lines[] = '【页面现在的数据清单】'.$draftNote;
            $lines[] = '```json';
            $lines[] = (string) json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            $lines[] = '```';
            $lines[] = '';
        }
        if (is_string($source) && $source !== '') {
            $lines[] = '【页面现在的源码】'.($draftNote !== '' ? $draftNote : ($current !== null && $current->build_status !== PageVersion::OK ? '（这一版没有编译通过）' : ''));
            $lines[] = '```vue';
            $lines[] = $source;
            $lines[] = '```';
            $lines[] = '';
        }
        if ($history !== '') {
            $lines[] = '【前面的对话（供参考）】';
            $lines[] = $history;
            $lines[] = '';
        }
        $lines[] = '【这一次的要求】';
        $lines[] = $text;

        return implode("\n", $lines);
    }

    /**
     * 前面几轮说过什么：用户的话和助手交付时的说明，最近几条。
     *
     * @param  iterable<AssistEvent>  $events  按 seq 从小到大
     */
    public static function history(iterable $events): string
    {
        $lines = [];
        foreach ($events as $e) {
            $p = $e->payload ?? [];
            if ($e->type === 'user_message') {
                $lines[] = '用户：'.mb_substr((string) ($p['text'] ?? ''), 0, 400);
            } elseif ($e->type === 'done') {
                $lines[] = '助手（交付）：'.mb_substr((string) ($p['summary'] ?? ''), 0, 400);
            } elseif ($e->type === 'error') {
                $lines[] = '（上一轮没做完：'.mb_substr((string) ($p['message'] ?? ''), 0, 120).'）';
            }
        }

        return implode("\n", array_slice($lines, -12));
    }
}
