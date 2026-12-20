<?php

/**
 * jdy2 overlay 新增文件（第四波 Z2，表单校验规则）。值来自 forms-service .env，config:cache 之后照样生效。
 */
return [
    // 总开关（G5）：false 时规则接口 404、提交时不校验。默认开。
    'enabled' => filter_var(env('FORMS_RULES_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // 一张表单最多几条规则
    'max_rules_per_form' => (int) env('FORMS_RULES_MAX_PER_FORM', 50),

    // 自定义正则：最长字符数、单次匹配的回溯上限（pcre.backtrack_limit，超过即视为不通过并记日志）
    'regex_max_length' => 200,
    'regex_backtrack_limit' => (int) env('FORMS_RULES_REGEX_BACKTRACK_LIMIT', 10000),
    // 被校验的文本超过这个长度就不跑自定义正则（直接判不符合），进一步限制最坏耗时
    'regex_subject_max_length' => 2000,

    // 唯一规则加锁：等锁秒数（拿不到返回 409 FORM_RULE_BUSY，让用户重试）
    'unique_lock_wait_seconds' => (int) env('FORMS_RULES_LOCK_WAIT', 5),

    // 唯一规则查重时，最多取多少条候选记录做精确比对（正则粗筛后的结果）
    'unique_candidate_limit' => 200,

    // 只能看一部分数据的人，提交时和看不到的记录重复（或试过又没存成），每人每张表单在一段时间内最多几次。
    // 用完以后这段时间里带「不能重复」字段的提交都会被拒，不管到底有没有重复。0 = 不限
    'unseen_duplicate_limit' => (int) env('FORMS_RULES_UNSEEN_DUP_LIMIT', 30),
    'unseen_duplicate_window_seconds' => (int) env('FORMS_RULES_UNSEEN_DUP_WINDOW', 3600),
];
