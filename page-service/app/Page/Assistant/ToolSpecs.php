<?php

namespace App\Page\Assistant;

/** 助手能调的工具，发给模型的那份说明（OpenAI function 的写法）。名字和 docs/assistant-api.md 里 step 事件的 tool 一致。 */
final class ToolSpecs
{
    /** @return list<array<string, mixed>> */
    public static function all(bool $canShoot): array
    {
        $tools = [
            self::fn('list_sources', '看这个系统里有哪些表单和数据流可以读。开工先调这个，不要凭名字猜。', []),
            self::fn('get_fields', '看一张表单或一个数据流有哪些字段（字段名、中文名、类型，下拉字段带选项）。写清单之前必须先看，清单里只能写这里列出来的字段名。', [
                'kind' => ['type' => 'string', 'enum' => ['form', 'flow'], 'description' => 'form = 表单，flow = 数据流'],
                'id' => ['type' => 'integer', 'description' => '表单的栏目号，或者数据流号（list_sources 里给的）'],
            ], ['kind', 'id']),
            self::fn('sample_rows', '看几行真实数据（最多 5 行），用来弄清字段里实际装的是什么（选项的写法、日期的样子、有没有空值）。企业没开外部 AI 授权时看不了，只能按字段结构做。', [
                'kind' => ['type' => 'string', 'enum' => ['form', 'flow']],
                'id' => ['type' => 'integer'],
                'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要看的字段名；不写就看前面十几个'],
                'limit' => ['type' => 'integer', 'description' => '几行，1～5，默认 3'],
            ], ['kind', 'id']),
            self::fn('ask_user', '问用户一个问题，然后停下来等回答。只在拿不准、而且猜错了要返工的时候问：不确定用哪张表、不确定是看个人的还是全员的、要求有歧义。一次只问一件事，尽量给选项。能自己从系统里看出来的不要问。', [
                'question' => ['type' => 'string', 'description' => '问题，一句话，用用户听得懂的话，不出现字段名、栏目号'],
                'options' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '给用户点的选项，2～5 个，每个十几个字以内'],
                'allow_text' => ['type' => 'boolean', 'description' => '让不让用户自己打字回答，默认 true'],
            ], ['question']),
            self::fn('propose_plan', '把方案交给用户确认，然后停下来等。新做页面、或者要读新的表单 / 数据流之前必须先过这一步；只改界面不用。用户可能直接确认，也可能提修改意见（那就改了再交一次）。', [
                'title' => ['type' => 'string', 'description' => '页面叫什么'],
                'summary' => ['type' => 'string', 'description' => '一两句话说这个页面给谁看、看什么'],
                'blocks' => ['type' => 'array', 'description' => '页面从上到下有哪几块', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string', 'description' => '这一块叫什么，比如「数字卡片」「各区域隐患柱状图」'],
                        'desc' => ['type' => 'string', 'description' => '放什么、怎么算，一句话'],
                        'sources' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '用到下面哪几个数据源（key）'],
                    ],
                    'required' => ['title', 'desc'],
                ]],
                'sources' => ['type' => 'array', 'description' => '要读哪些数据', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'key' => ['type' => 'string', 'description' => '数据源的名字（小写字母开头）'],
                        'kind' => ['type' => 'string', 'enum' => ['form', 'flow']],
                        'id' => ['type' => 'integer', 'description' => '表单的栏目号或数据流号'],
                        'fields' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要读的字段名'],
                        'scope' => ['type' => 'string', 'description' => '读哪些记录，用人话说，比如「全部已提交的隐患」「只有我自己上报的」'],
                        'personal' => ['type' => 'boolean', 'description' => '是不是每个人只看到自己的（用了 $me 条件）'],
                    ],
                    'required' => ['key', 'kind', 'id', 'scope', 'personal'],
                ]],
                'notes' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => '要提醒用户的事：做不到的、换了做法的、谁打开都能看到这些数据之类'],
            ], ['title', 'summary', 'blocks', 'sources']),
            self::fn('save_manifest', '定下页面的数据清单（整份）。服务器马上检查，有错会告诉你哪里错。清单是页面的权限边界：页面只能读清单里写了的数据源和字段。读新的表单 / 数据流要先有用户确认过的方案。动作（actions）这一期没有，不要写。', [
                'manifest' => ['type' => 'object', 'description' => '完整的清单对象，形如 {"sources": [...]}，写法见系统提示里的页面开发说明'],
            ], ['manifest']),
            self::fn('write_page', '写页面源码（整份 Vue 单文件，覆盖原来的）。第一次写、或者要大改时用；小改请用 edit_page。写完要 build。', [
                'source' => ['type' => 'string', 'description' => '完整的 .vue 源码'],
            ], ['source']),
            self::fn('edit_page', '局部修改页面源码：把 old 换成 new。old 必须和源码里的文字一模一样（含空格、换行），而且只出现一次——不唯一就多带几行上下文。可以一次改多处，按顺序做，有一处对不上就整个不改。改完要 build。', [
                'edits' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'old' => ['type' => 'string', 'description' => '源码里现有的一段'],
                        'new' => ['type' => 'string', 'description' => '换成什么（空字符串 = 删掉）'],
                    ],
                    'required' => ['old', 'new'],
                ]],
            ], ['edits']),
            self::fn('read_page', '看现在的页面源码（带行号）。编译报错说第几行、或者要改之前看一眼时用。', [
                'from_line' => ['type' => 'integer', 'description' => '从第几行，默认 1'],
                'to_line' => ['type' => 'integer', 'description' => '到第几行，默认到结尾'],
            ]),
            self::fn('build', '检查清单、自检并编译现在的草稿。有错原样告诉你（第几行、什么问题）；通过了就存成页面的一个新版本，用户马上能预览。', []),
        ];
        if ($canShoot) {
            $tools[] = self::fn('screenshot', '给刚编译通过的那一版拍一张预览图（1440 宽），连同程序检查的结果（控制台报错、图片没出来、横向溢出、NaN / undefined、空白的图表）一起给你看。一轮任务最多看 2 次，交付之前至少看 1 次。', []);
        }
        $tools[] = self::fn('done', '做完了，交给用户。必须是草稿已经编译通过之后。只是存成草稿版本，发布由用户自己点。', [
            'summary' => ['type' => 'string', 'description' => '两三句话告诉用户：做了什么、读了哪些数据、有什么没做到或要注意的。用人话，不要字段名'],
        ], ['summary']);

        return $tools;
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    private static function fn(string $name, string $description, array $properties, array $required = []): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => $name,
                'description' => $description,
                'parameters' => ['type' => 'object', 'properties' => $properties, 'required' => $required],
            ],
        ];
    }
}
