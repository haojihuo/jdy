<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 通知的默认文案与链接格式。
 *
 * 优先级：pt_notify_templates（平台可改）> 调用方 vars 里的 title / content > 这里的默认文案。
 * 收件箱接口（server/crontab-patches/partner-notify-files）要求标题和正文都不为空、链接以 / 开头，否则 400；
 * 以前 flow.*、coop.* 等事件既没有模板也没带文案，落库的标题是事件码、正文为空，全部发送失败。
 */
final class NotifyDefaults
{
    /**
     * @param array<string, mixed> $v
     * @return array{0: string, 1: string} [标题, 正文]
     */
    public static function text(string $event, array $v): array
    {
        $s = static fn (string $k, string $or = ''): string => isset($v[$k]) && is_scalar($v[$k]) && trim((string) $v[$k]) !== '' ? trim((string) $v[$k]) : $or;
        $company = $s('company_name', '企业客户');
        $partner = $s('partner_name', '服务商');
        $node = $s('node', '当前步骤');
        $due = $s('due_at') !== '' ? '，请在 '.$s('due_at').' 前处理' : '，请尽快处理';
        $why = $s('reason') !== '' ? '原因：'.$s('reason').'。' : '';
        $purpose = $s('purpose') !== '' ? '「'.$s('purpose').'」' : '';
        $no = $s('instance_no') !== '' ? '（申请号 '.$s('instance_no').'）' : '';
        $endReason = static fn (): string => self::dict('end_reason', $s('reason_code'));

        return match ($event) {
            'flow.approved' => ['合作伙伴申请已通过', "你的{$purpose}申请已通过{$no}。"],
            'flow.rejected' => ['合作伙伴申请未通过', "你的{$purpose}申请未通过{$no}。{$why}"],
            'flow.withdrawn' => ['合作伙伴申请已撤回', "你的{$purpose}申请已撤回{$no}。"],
            'flow.terminated' => ['合作伙伴申请已终止', "你的{$purpose}申请已被平台终止{$no}。{$why}"],
            'flow.expired' => ['合作伙伴申请已过期关闭', "你的{$purpose}申请已关闭{$no}。{$why}"],
            'flow.discarded' => ['合作伙伴申请已放弃', "你的{$purpose}申请已放弃{$no}。{$why}"],
            'flow.remind' => ['申请待办理：'.$node, "「{$node}」还没有办理{$due}{$no}。{$why}"],
            'flow.review_remind' => ['伙伴申请待审核：'.$node, "「{$node}」还没有审核{$due}{$no}。"],

            'coop.request_received' => ['收到新的合作申请', "{$company}向你发起了合作申请{$due}。"],
            'coop.response_reminder' => ['合作申请即将超时', "有合作申请还没有答复{$due}。"],
            'coop.response_overdue' => ['合作申请已超时未答复', '有合作申请超过答复时限，会影响你的响应评分，请尽快处理。'],
            'coop.info_supplied' => ['企业已补充合作信息', "企业已补充你需要的信息{$due}。"],
            'coop.accepted' => ['服务商已接受合作', "{$partner}已接受你的合作申请。"],
            'coop.rejected' => ['服务商未接受合作', "{$partner}未接受你的合作申请。".self::because(self::dict('reject_reason', $s('reason_code')))],
            'coop.need_info' => ['服务商需要你补充信息', "{$partner}需要你补充信息".($s('question') !== '' ? '：'.$s('question') : '，请到合作详情查看。')],
            'coop.confirmed' => ['企业已确认合作', "{$company}已确认与你的合作。"],
            'coop.declined' => ['企业未确认合作', "{$company}没有确认与你的合作。"],
            'coop.partner_applied' => ['服务商提交了合作申请', "{$partner}向你提交了合作申请，请确认。"],
            'coop.ended' => ['合作已结束', ($s('partner_name') !== '' ? "与{$partner}的合作已结束。" : '一项合作已结束。').self::because($endReason())],
            'coop.closed_by_system' => ['合作申请已关闭', '你的合作申请已由系统关闭。'.self::because($endReason())],
            'coop.expired' => ['合作申请已过期', $s('partner_name') !== '' ? "{$partner}没有在有效期内答复，合作申请已过期。" : '有合作申请超过有效期没有答复，已自动关闭。'],
            'coop.disputed' => ['合作进入争议处理', '对方对合作发起了争议，平台会介入处理，请到合作详情查看。'],
            'coop.dispute_resolved' => ['合作争议已处理', '平台裁决：'.(['partner_fault' => '服务商责任', 'company_fault' => '企业责任', 'no_fault' => '双方无责'][$s('result')] ?? '已处理').'，请到合作详情查看。'],
            'coop.frozen' => ['合作已冻结', '一项合作已被冻结。'.$why],
            'coop.partner_exiting' => ['服务商正在退出', "{$partner}正在退出合作伙伴计划，请及时处理与其进行中的合作。"],
            'coop.outreach_received' => ['收到服务商的合作意向', "{$partner}向你发来合作意向，请查看。"],
            'coop.outreach_intent' => ['企业对你的邀约有意向', "{$company}对你的邀约有意向".($s('protect_until') !== '' ? '，跟进保护期至 '.$s('protect_until') : '').'，请尽快联系。'],
            'coop.outreach_declined' => ['企业谢绝了你的邀约', '有企业谢绝了你的合作邀约。'],
            'coop.new_lead_assigned' => ['新客线索待首次联系', "平台分配了新客线索「{$company}」{$due}，超时会被收回。"],
            'coop.new_lead_recalled' => ['新客线索已收回', '一条新客线索超时未联系，已被平台收回。'],
            'coop.lead_assigned' => ['平台为你分配了线索', '平台为你分配了一条需求线索，请到需求公海查看并跟进。'],
            'coop.claim_released' => ['认领的线索已释放', '你认领的线索超时未跟进，已释放回公海。'],
            'coop.profile_review_result' => $s('result') === 'approved'
                ? ['伙伴主页审核已通过', '你的伙伴主页已审核通过并更新展示。']
                : ['伙伴主页审核未通过', '你的伙伴主页未通过审核。'.self::because(self::join($v['reasons'] ?? [])).'请修改后重新提交。'],
            'coop.directory_status_changed' => ! empty($v['listed'])
                ? ['已进入服务商名录', '你的企业已在服务商名录中展示。']
                : ['已从服务商名录下架', '你的企业暂时不在服务商名录中展示。'.self::because(self::join($v['reasons'] ?? []))],
            'coop.qualification_expiring' => ['资质即将到期', '「'.$s('name', '资质证书').'」将于 '.$s('valid_to', '近期').' 到期，到期后会从名录下架，请及时更新。'],
            'coop.report_result' => ['平台已处理对你的举报', '平台核实后的处理：'.self::reportResult($s('result_code')).($s('days') !== '' ? '，时长 '.$s('days').' 天' : '').'。'],
            'coop.report_handled' => ['你的举报已处理', $s('result_code') === 'REJECT' ? '平台核实后认为举报不成立，感谢反馈。' : '平台已核实并处理你的举报，感谢反馈。'],
            'coop.email_verify' => ['验证合作联系邮箱', '请登录后打开以下地址完成邮箱验证：'.$s('link')],
            'chat.unread' => ['有未读的合作消息', $s('from', '对方').'给你发了消息，请查看。'],
            default => ['合作伙伴通知', '你有一条新的合作伙伴通知，请点击查看。'],
        };
    }

    /**
     * 外发箱里的一行 → 能发出去的 [标题, 正文]。2026-12-12 以前落库的行标题可能是事件码、正文为空，发送前补上默认文案。
     *
     * @return array{0: string, 1: string}
     */
    public static function complete(object $row): array
    {
        $title = trim((string) $row->title);
        $content = trim((string) ($row->content ?? ''));
        if ($title === (string) $row->event) {
            $title = '';
        }
        if ($title === '' && $content === '') {
            return self::text((string) $row->event, json_decode((string) ($row->vars ?? ''), true) ?: []);
        }

        return [$title !== '' ? $title : $content, $content !== '' ? $content : $title];
    }

    /**
     * 统一成站内绝对路径。旧写法用前端路由名（partner-center_memberships?id=1、partner-join?no=…），
     * 路由名里的 _ 对应路径的 /。站外地址、带空白或反斜杠的一律丢掉（宁可没有跳转，也不让整条通知发不出去）。
     */
    public static function link(?string $link): string
    {
        $link = trim((string) $link);
        if ($link === '') {
            return '';
        }
        if ($link[0] !== '/') {
            if (! preg_match('/^([a-z][a-z0-9\-]*(?:_[a-z0-9\-]+)*)([?#].*)?$/', $link, $m)) {
                return '';
            }
            $link = '/'.str_replace('_', '/', $m[1]).($m[2] ?? '');
        }

        return strlen($link) > 500 || str_starts_with($link, '//') || preg_match('/[\x00-\x20\x7f\\\\]/', $link) ? '' : $link;
    }

    private static function because(string $reason): string
    {
        // rtrim 按字节削，会切坏结尾的汉字，所以按字去；坏编码时 preg 返回 null，原样用
        return $reason === '' ? '' : '原因：'.(preg_replace('/。+\z/u', '', $reason) ?? $reason).'。';
    }

    private static function join(mixed $reasons): string
    {
        return implode('；', array_filter(array_map(static fn ($r) => is_scalar($r) ? trim((string) $r) : '', (array) $reasons)));
    }

    private static function reportResult(string $code): string
    {
        return ['WARN' => '警告', 'DEDUCT' => '扣分', 'NO_OUTREACH' => '暂停主动邀约', 'DELIST' => '名录下架', 'EXPEL_PROPOSAL' => '提请清退'][$code] ?? '已处理';
    }

    private static function dict(string $kind, string $code): string
    {
        if ($code === '') {
            return '';
        }
        try {
            return (string) (DB::table('pd_dicts')->where('kind', $kind)->where('code', $code)->value('name') ?? '');
        } catch (Throwable) {
            return '';
        }
    }
}
