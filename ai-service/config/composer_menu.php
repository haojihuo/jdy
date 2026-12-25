<?php

/*
 * 工作台输入框打「/」出来的菜单。加一项能力只改这里，电脑和手机的界面不用动。
 *
 * groups   分组，按这里的顺序显示。source 是 list 的直接列 items；experts / tools 的条目由 CapabilityMenu 现查。
 * items    每项：
 *   action   点了以后做什么。界面只认这几种（两端都实现了）：
 *            insert       往输入框放一段话，text 里的 | 是光标停的地方；mention=true 放完接着弹出选人
 *            open         打开页面：page = systems（系统列表）/ session（工作台会话，编号由程序填）/ guide（教程）
 *            create       新建一个空白系统并打开
 *            focus        跳到工作台里的位置：target = issues（自检清单）
 *            publish      打开发布确认框（要用户自己点确认，不会直接发布）
 *            dock         打开「资料与设置」的某一页：section
 *            upload / voice   选附件 / 开始说话
 *   needs    要满足的条件，写法见 CapabilityMenu::CHECKS。不满足时 hide=true 的不出现，其余的变灰并写明原因
 *   cost     会用 AI 点数的写明怎么用；不写 = 不花点数
 *   start    还没建系统时（手机端第一页）也给
 *   clients  只在某一端有的写 ['pc'] 或 ['h5']，不写 = 两端都有
 */
return [
    'groups' => [
        [
            'key' => 'actions', 'title' => '常用动作', 'source' => 'list',
            'items' => [
                ['id' => 'modify_form', 'title' => '改某张表单', 'desc' => '说清楚改哪张、改什么', 'keywords' => '修改 字段 单据', 'action' => ['type' => 'insert', 'text' => '把「|」这张表单'], 'needs' => ['write', 'has_forms'], 'cost' => '发送后按用量扣点'],
                ['id' => 'set_approver', 'title' => '指定审批人', 'desc' => '用 @ 选人，写进审批流', 'keywords' => '审批 流程 抄送 艾特', 'action' => ['type' => 'insert', 'text' => '让 @|', 'mention' => true], 'needs' => ['write', 'can_say'], 'cost' => '发送后按用量扣点', 'start' => true],
                ['id' => 'issues', 'title' => '查看自检', 'desc' => '看看还有哪些地方要改', 'keywords' => '检查 问题 错误', 'action' => ['type' => 'focus', 'target' => 'issues'], 'needs' => ['has_issues']],
                ['id' => 'publish', 'title' => '发布或继续发布', 'desc' => '打开发布确认，您点了确认才会发布', 'keywords' => '上线 同步 更新', 'action' => ['type' => 'publish'], 'needs' => ['write', 'publishable'], 'cost' => '勾选「生成演示数据」才扣点'],
                ['id' => 'upload', 'title' => '上传附件', 'desc' => '图片、表格、文档都可以', 'keywords' => '文件 图片 表格', 'action' => ['type' => 'upload'], 'needs' => ['write', 'attachments'], 'cost' => '识别内容按用量扣点', 'clients' => ['pc']],
                ['id' => 'voice', 'title' => '语音输入', 'desc' => '说话转成文字', 'keywords' => '说话 录音 麦克风', 'action' => ['type' => 'voice'], 'needs' => ['speech'], 'cost' => '用套餐里的语音时长，不扣 AI 点数', 'start' => true],
                ['id' => 'new_system', 'title' => '新建系统', 'desc' => '另开一个空白工作台，这里的内容不受影响', 'keywords' => '创建 新的', 'action' => ['type' => 'create'], 'needs' => ['write']],
                ['id' => 'resume', 'title' => '继续上次没做完的', 'desc' => '', 'keywords' => '历史 接着 未完成', 'action' => ['type' => 'open', 'page' => 'session'], 'needs' => ['unfinished'], 'hide' => true, 'start' => true],
                ['id' => 'memory', 'title' => '记忆库', 'desc' => '看看 AI 记住了哪些要求', 'keywords' => '记住 偏好', 'action' => ['type' => 'dock', 'section' => 'memory'], 'needs' => [], 'clients' => ['pc']],
                ['id' => 'guide', 'title' => '看教程', 'desc' => '平台使用教程', 'keywords' => '帮助 怎么用', 'action' => ['type' => 'open', 'page' => 'guide'], 'needs' => ['guide'], 'hide' => true, 'clients' => ['pc']],
            ],
        ],
        [
            'key' => 'experts', 'title' => '选专家', 'source' => 'experts',
            'hint' => '选了以后，AI 按这位专家的行业经验来问和搭。选专家本身不扣点。',
        ],
        [
            'key' => 'tools', 'title' => 'AI 小工具', 'source' => 'tools',
            'hint' => '把小工具挂到表单上，填表时点一下就能识别或生成内容。',
            'clients' => ['pc'],
        ],
    ],
];
