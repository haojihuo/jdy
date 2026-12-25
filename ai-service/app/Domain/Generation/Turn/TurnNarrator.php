<?php

namespace App\Domain\Generation\Turn;

use App\Domain\Generation\Stage;
use App\Models\AiGenSession;

/**
 * 按会话事实写出来的系统叙述。
 *
 * 深度思考分两种：需要判断的（为什么问这几题、目录为什么这样拆）由模型在 JSON 最前面
 * 吐 thinking；不需要判断的（阶段切换、确认、进度）就是这里的模板 —— 不烧 token，
 * 也不会把「用户已确认」这种确定的事实说错。
 *
 * 文案全部集中在这一个类里，产品改口径只动这里。
 */
final class TurnNarrator
{
    // ---------- 状态行 ----------

    public const UNDERSTANDING = '正在理解您的需求…';

    public const CALLING_EXPERT = '正在调用专家分析';

    public const NO_EXPERT = '没有完全匹配的行业专家，按通用方式理解';

    public const READING_ATTACHMENTS = '正在读取附件…';

    public const REVIEWING = '正在复核需求是否已经明确';

    public const PLANNING_OUTLINE = '正在规划目录';

    public const OUTLINE_PLANNED = '目录规划完成';

    public const ANALYZING_INSTRUCTION = '正在分析您的修改意见';

    public static function expertDone(AiGenSession $session): string
    {
        $routing = is_array($session->routing_json) ? $session->routing_json : [];
        $name = trim((string) ($routing['expert_name'] ?? $session->expert?->name ?? ''));

        if ($name === '') {
            return '调用专家能力分析完成';
        }

        $confidence = $routing['confidence'] ?? null;
        $percent = is_numeric($confidence) ? (int) round((float) $confidence * 100) : null;

        return $percent !== null && $percent > 0
            ? sprintf('调用专家能力分析完成（%s，置信度 %d%%）', $name, $percent)
            : sprintf('调用专家能力分析完成（%s）', $name);
    }

    // ---------- 深度思考（系统生成） ----------

    /** 提交答案后：先复述用户答了什么，再说要判断什么 */
    public static function answersReceived(int $answered, string $digest, int $customCount = 0, int $adopted = 0): string
    {
        // F5（HK5 H2）：说「别再问了 / 按推荐来」时题是系统按推荐答案代填的，不能说成「用户已回答 N 题」
        $own = max(0, $answered - $adopted);
        $text = match (true) {
            $adopted > 0 && $own > 0 => sprintf('您自己选了 %d 题，其余 %d 题按推荐答案先填上了', $own, $adopted),
            $adopted > 0 => sprintf('%d 题用的都是推荐答案（您没有逐题改选）', $adopted),
            $answered > 0 => sprintf('您已回答 %d 题', $answered),
            default => '您没有改动任何选项，沿用了推荐答案',
        };

        if ($customCount > 0) {
            $text .= sprintf('，其中 %d 题是自己填写的', $customCount);
        }

        if (trim($digest) !== '') {
            $text .= '：'.mb_substr(trim($digest), 0, 400);
        }

        return $text.'。接下来看这些信息够不够规划目录，不够的地方再向客户确认。';
    }

    public static function requirementsClear(): string
    {
        return '需求已经清楚，开始规划目录。';
    }

    /** @param array<int, string> $points */
    public static function requirementsUnclear(array $points): string
    {
        $where = $points === [] ? '个别细节' : implode('、', array_slice($points, 0, 3));

        return sprintf('我已经了解您的需求了，但在%s处可能还不明确，需要再跟您确认一下。', $where);
    }

    public static function outlineConfirmed(int $forms, int $modules, int $flowForms = 0): string
    {
        $text = sprintf('您已确认目录，共 %d 张表单', $forms);

        if ($flowForms > 0) {
            $text .= sprintf('（其中 %d 张带审批）', $flowForms);
        }

        if ($modules > 0) {
            $text .= sprintf('、%d 个模块', $modules);
        }

        return $text.'，现在开始并行生成每张表单的字段。';
    }

    public static function stageStarting(Stage $stage): string
    {
        return match ($stage) {
            Stage::Fields => '您已确认，现在开始生成表单。',
            Stage::Relations => '表单已就绪，开始打通表单之间的关联。',
            Stage::Artifacts => '关联已建立，正在配置审批流、打印模板与报表。',
            Stage::Precheck => '所有内容已生成，开始逐项自检。',
            Stage::Import => '准备发布到系统。',
            default => '正在'.$stage->label().'。',
        };
    }

    public static function stageStatus(Stage $stage): string
    {
        return match ($stage) {
            Stage::Fields => '正在生成表单字段',
            Stage::Relations => '正在打通表单关联',
            Stage::Artifacts => '正在配置审批流与打印模板',
            Stage::Precheck => '正在自检',
            Stage::Import => '正在发布',
            default => '正在'.$stage->label(),
        };
    }

    public static function stageDoneStatus(Stage $stage): string
    {
        return match ($stage) {
            Stage::Fields => '表单字段生成完成',
            Stage::Relations => '表单关联已打通',
            Stage::Artifacts => '审批流与打印模板配置完成',
            Stage::Precheck => '自检完成',
            Stage::Import => '发布完成',
            default => $stage->label().'完成',
        };
    }

    public static function fieldsDone(int $done, int $failed): string
    {
        return $failed > 0
            ? sprintf('%d 张表单已生成，%d 张需要补跑。', $done, $failed)
            : sprintf('%d 张表单已全部生成。', $done);
    }

    public static function precheckResult(bool $passed, int $issues): string
    {
        return $passed
            ? '自检通过。'
            : sprintf('自检发现 %d 处待修，我会标出来，你也可以直接让我修。', $issues);
    }

    public static function chatReceived(string $text): string
    {
        $short = mb_substr(trim($text), 0, 60);

        return sprintf('客户提出了「%s」，我需要分析客户想要干什么、影响哪些表单，再决定是直接改还是先给方案。', $short);
    }

    /** @param array<int, string> $names */
    public static function expertsInvited(array $names): string
    {
        return sprintf('这句话涉及新的领域，我请了「%s」加入，一起来看怎么改。', implode('」「', $names));
    }

    public static function proposalAnswered(int $answered): string
    {
        return sprintf('客户回答了方案里的 %d 个问题，我按他的选择把方案重新理一遍，再落成具体改动。', $answered);
    }

    public static function proposalRefined(string $text): string
    {
        $short = mb_substr(trim($text), 0, 60);

        return sprintf('客户对方案提了意见：「%s」。我需要判断这是要调整方案的哪一部分，还是在说别的事。', $short);
    }

    /** 对话回合结束时那条状态行的收尾文案 */
    /** chatDoneStatus 认得的结果类型（对话入口认状态行时也用） */
    public const DONE_KINDS = ['edit', 'proposal', 'question', 'clarify', 'action', 'accepted', 'accept_failed', 'rejected'];

    /**
     * 同一种结果类型下更具体的说法（ChatService 返回的 status_hint）：
     * 「做不到」「认账」也是 clarify / question，但状态行不能写「说具体一点」。
     */
    public const DONE_HINTS = ['cannot', 'not_done', 'explained', 'own_up', 'undone', 'redone', 'undo_confirm', 'nothing_to_undo', 'outline_edit', 'publish_status'];

    public static function chatDoneStatus(string $kind, string $hint = ''): string
    {
        $specific = match ($hint) {
            'cannot' => '这一项对话里还做不了，已说明替代办法',
            // F8（复测 F7）：改动那一步失败、改为照实说明平台能力时，状态行照实说「没改成」，不说「对话里还做不了」
            'not_done' => '这次没改成，系统没有变化，已说明原因和可以怎么做',
            'explained' => '已说明',
            'own_up' => '已说明上一步改了什么，等您决定要不要撤回',
            'undone' => '已撤回上一步的改动',
            'redone' => '已恢复刚才撤回的改动',
            'undo_confirm' => '撤回前请您确认',
            'nothing_to_undo' => '最近没有可以撤回的改动',
            'outline_edit' => '目录已更新',
            'publish_status' => '已查看发布状态',
            default => null,
        };

        if ($specific !== null) {
            return $specific;
        }

        return match ($kind) {
            'edit' => '已按您的要求修改',
            'proposal' => '方案已拟好，请您确认',
            'question' => '已回答',
            'clarify' => '还需要您说得更具体一点',
            'action' => '已整理好要执行的操作，请您确认',
            'accepted' => '方案已执行',
            'accept_failed' => '方案执行时遇到问题',
            'rejected' => '已放下这版方案',
            default => '处理完成',
        };
    }

    // ---------- AI 说的话 ----------

    public const OUTLINE_READY = '目录排好了，您看看有没有漏的。';

    public const FOLLOW_UP_READY = '还有几处需要和您确认一下，选完后我就开始规划目录。';

    /** @param  bool  $published  已经发布过的系统（改完补跑）：不说「可以发布了」，说要点同步（复测 N8） */
    public static function pipelineDone(int $forms, int $flows, int $prints, bool $passed, bool $published = false, bool $half = false): string
    {
        $text = sprintf('已生成 %d 张表单', $forms);

        if ($flows > 0) {
            $text .= sprintf('、%d 条审批流', $flows);
        }

        if ($prints > 0) {
            $text .= sprintf('、%d 个打印模板', $prints);
        }

        if ($published) {
            return $text.($passed ? '，自检已通过。' : '，自检发现几处待修，请看右侧提示。').'正在用的系统还没变，点「同步到系统」才会更新。';
        }

        if ($half) {
            return $text.($passed ? '，自检已通过。系统上次只建好了一部分，点「继续发布」接着做，已经建好的不会重复建。' : '，自检发现几处待修，请看右侧提示。改好后再点「继续发布」。');
        }

        return $text.($passed ? '，自检已通过，可以发布了。' : '，自检发现几处待修，请看右侧提示。');
    }

    /** 改完一句话之后自动重查一遍：系统早就生成过了，不再报一遍「已生成几张表单」 */
    public static function recheckDone(bool $passed): string
    {
        return $passed ? '重新检查过了，没有问题。' : '重新检查发现几处待修，请看右侧提示。';
    }

    public static function publishDone(int $forms, int $flows, int $prints = 0): string
    {
        $text = sprintf('已发布到系统：%d 张表单', $forms);

        if ($flows > 0) {
            $text .= sprintf('、%d 条审批流', $flows);
        }

        if ($prints > 0) {
            $text .= sprintf('、%d 个打印模板', $prints);
        }

        return $text.'。';
    }
}
