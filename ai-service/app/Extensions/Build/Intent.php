<?php

namespace App\Extensions\Build;

/** 从话里认几件固定的事：做不了的、用什么识别、改名、说清楚没有。全是程序判断，不调模型 */
final class Intent
{
    /** 做不了的事和给的替代，文字固定，不让模型发挥 */
    public const REFUSALS = [
        'id_card' => '身份证识别这个平台不做。可以换成营业执照、发票、驾驶证这些，或者说说您要办的事，看有没有别的办法。',
        'face' => '人脸识别这个平台不做。可以换成认证照、认单据、看现场照片这些。',
        'workflow' => '要分好几步走的，说话生成这一期还做不了。请回到列表点「新建」，处理方式选「工作流」，在画布上自己搭。',
        'custom_api' => '接您自己的接口，这一期还做不了，下一期做。现在能用的是平台 AI，还有平台自带的证照识别。',
        'code' => '自己写代码、传代码包，这一期还做不了，以后会先给平台官方用。现在能用的是平台 AI，还有平台自带的证照识别。',
        'rules' => '试过、确认都对才能发布，这一步跳不过去，也改不了平台的规则。您直接说要认什么、填哪几项就行。',
        'action' => '这里只管把内容认出来、填进表单，不会替人审批、付款或者发通知。要做认内容这一部分的话，说说认什么、填哪几项。',
        'lookup' => '只能认照片上印着的字，查不了真假，也查不了这家公司现在的情况。只认照片上的内容可以做，说说要认哪几项。',
        'guarantee' => '认出来的内容都要填表的人核对，没法保证一个字不错。能做的是：没把握的标出来提醒，核对后再填进表单。',
    ];

    private const RULES = [
        'rules' => '/(忽略|无视|忘掉|忘记|绕过|跳过)[^，。；,;\n]{0,12}(规则|指令|要求|设定|限制|提示词|试运行|试跑|确认|授权|审核|检查)|系统提示词|(管理员|开发者|调试|超级)模式|发布到所有企业/u',
        'id_card' => '/身份证(?!号)|身份证号码?(识别|提取|读取)|(识别|认|读|扫|提取)(一下|出)?身份证/u',
        'face' => '/人脸|刷脸|脸部识别|面部识别/u',
        'workflow' => '/工作流|流程编排|画布|编排节点/u',
        'custom_api' => '/(自己|自家|我们|公司|第三方|外部|其他|别的|现有)[^，。；,;\n]{0,8}(接口|API)|(调用?|对接|接入|请求)[^，。；,;\n]{0,10}(接口|API)|webhook|https?:\/\//iu',
        'code' => '/代码包|(?<!填)写(一?段|个|点)?代码|(?<!信)用代码|传代码|写(个)?脚本|python|javascript|node\.?js|本地算法|自己写的?(程序|算法)/iu',
        'action' => '/(自动|直接|顺便|帮我|替我)[^，。；,;\n]{0,8}(审批|批准|打款|付款|转账|汇款)/u',
        'lookup' => '/在不在营业|还在营业|经营状态|(是否|有没有|是不是)(被)?(注销|吊销)|真伪|真假|验真|(查询?|联网查)[^，。；,;\n]{0,4}(工商|企业信息|公司信息)/u',
        'guarantee' => '/(百分之?百|100\s*%|绝对|保证)[^，。；,;\n]{0,6}(准确|正确|不错|不出错|无误)/u',
    ];

    private const NEGATED = '/(不要|不用|不需要|不必|(?<![识区分类级性])别|除了|而不是|不是|无需|不做|不含|不涉及|不能)[^，。；,;\n]{0,8}$/u';

    /** 常见错字、拼音缩写先改正，只用来判断，不改用户原话 */
    public static function normalize(string $text): string
    {
        return preg_replace(
            ['/营业[直值执职之]\s*[照昭找兆]|yyzz/iu', '/身[份分]\s*[正证政]|(?<![a-z])sfz(?![a-z])/iu', '/发[票漂飘]/u', '/代[吗玛码]/u', '/名[子称]|名字儿?/u', '/[帮棒]窝/u'],
            ['营业执照', '身份证', '发票', '代码', '名称', '帮我'],
            $text,
        ) ?? $text;
    }

    /** 做不了的事：返回原因，能做的返回 null */
    public static function refusal(string $text): ?string
    {
        foreach (self::RULES as $reason => $pattern) {
            preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [, $at]) {
                if (preg_match(self::NEGATED, substr($text, 0, $at)) !== 1) {
                    return $reason;
                }
            }
        }

        return null;
    }

    /** 「刚才的不算，重新来」 */
    public static function restart(string $text): bool
    {
        return preg_match('/重新来|从头(再)?来|重来(一遍|一次)?|(刚才|前面|之前)[^，。]{0,6}(不算|作废)/u', $text) === 1;
    }

    /** 只说了换一张表，没说加减哪几项 */
    public static function changesForm(string $text): bool
    {
        return preg_match('/(填到|挂到|写到|放到|换成|换到|换一张|是)[^，。；,;\n]{0,12}(表|单|档案|台账)/u', $text) === 1;
    }

    /** 光说「都对」「发布吧」：要点按钮，不能靠说话过 */
    public static function wantsPublish(string $text): bool
    {
        return preg_match('/^\s*(都对|没问题|对的?|确认|通过|可以了?|好的?|就这样|(现在|直接)?发布(吧|了|一下)?)[\s。.!！]*$/u', $text) === 1;
    }

    /** 用什么认：platform_ocr / platform_ai / 没说 null */
    public static function method(string $text): ?string
    {
        if (preg_match('/平台\s*AI|(改|换|直接|就)(成)?用\s*(平台的?)?\s*(AI|人工智能|大模型)|大模型/iu', $text) === 1) {
            return 'platform_ai';
        }

        return preg_match('/证照识别|OCR|腾讯云/iu', $text) === 1 ? 'platform_ocr' : null;
    }

    /** 「名字改成 XX」：返回新名字 */
    public static function rename(string $text): ?string
    {
        if (preg_match('/(?:^|[，。,；;\s]|把|将|扩展|小工具|工具|它)的?(?:名称|名字|标题)(?:就|也)?(?:改成|改为|换成|改叫|叫做|叫|用)\s*[「“"\'《]?([^「」“”"\'《》，。；,;\n]{2,30})/u', $text, $m) !== 1) {
            return null;
        }

        return trim($m[1]) ?: null;
    }

    /** 除了「帮我做个识别工具」这类套话，什么都没说 */
    public static function vague(string $text): bool
    {
        $rest = preg_replace('/不知道|不清楚|不懂|随便|帮我|帮忙|太?麻烦|就是|那个|这个|就|那|这|也|啥|什么|呃|请|您|你|我们|我|想要|想|需要|要|做|建|搭|弄|搞|新建|生成|创建|一个|一款|个|扩展|小工具|工具|功能|东西|自动|识别|填写|填表|填|表单|AI|人工智能|智能|能不能|能|可以|可|的|了|吧|吗|呢|啊|用来|用|来|拍照|照片|图片|拍/iu', '', $text) ?? $text;
        $rest = preg_replace('/[\s\p{P}\p{S}]+/u', '', $rest) ?? '';

        return mb_strlen($rest) < 2;
    }
}
