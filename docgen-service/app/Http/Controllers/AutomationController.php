<?php

namespace App\Http\Controllers;

use App\Docgen\Auto\Automation;
use App\Docgen\Auto\GapLog;
use App\Docgen\Auto\PlanGate;
use App\Docgen\Auto\SubmitScanner;
use App\Docgen\Generate\Planner;
use App\Docgen\Notify\RuleNotifier;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 自动化：给设置页用的开关和上限，以及试运行。只有企业管理员、并且对来源表单有设计权限的人能用。
 */
class AutomationController extends Controller
{
    /** 设置页要原样告诉设置人的话 */
    public const NOTICES = [
        '规则由系统执行：提交后系统会读取整张单来判断条件、生成单据，不管提交人自己能看到多少。',
        '生成的单据记在你选的那个人名下，即使他自己没有目标表单的新建权限也会生成。',
        '套餐到期（或降级）以后，自己新建的规则会一起停，只发通知的也停；续费以后，新提交的单子接着执行，停着期间的通知不补发。',
        '「生成时的时间」和「加 N 天」都按提交的时间算，不按系统执行的时间。',
        '通知里引用的字段，没有权限查看这张单的人收到时会显示「（无权查看）」；点开链接仍按他自己的权限。',
    ];

    public function __construct(
        private readonly CompanyClient $company,
        private readonly Planner $planner,
        private readonly RuleNotifier $notifier,
        private readonly PlanGate $plan,
    ) {}

    public function meta(Request $request): JsonResponse
    {
        if ($request->attributes->get('is_admin') !== true) {
            return self::adminOnly();
        }

        $state = GapLog::state((int) $request->attributes->get('company_id'));
        $waiting = SubmitScanner::waiting();
        $queueMax = (int) config('docgen.submit_queue_max');
        $expired = $this->plan->ownStopped((int) $request->attributes->get('company_id'));

        return response()->json([
            // 后端已经支持的新功能，页面据此决定显不显示
            'features' => ['fixed_target', 'now_add_days', 'recipient_access', 'confirm_chain', 'retry_all', 'row_changed', 'plan_state'],
            'enabled' => Automation::enabledFor((int) $request->attributes->get('company_id')),
            // on 在执行 / paused 暂停（提交的单子先记着，恢复后补做）/ off 关闭（期间的提交不会补做）；message 是给设置人看的话
            'state' => $state['state'],
            'state_message' => $state['message'],
            'gap' => $state['gap'],
            'max_depth' => (int) config('docgen.submit_max_depth'),
            'limits' => [
                'root_max_docs' => (int) config('docgen.submit_root_max_docs'),
                'batch_root_max_docs' => (int) config('docgen.submit_batch_root_max_docs'),
                'queue_max' => $queueMax,
                'retry_all_max' => (int) config('docgen.retry_all_max'),
                'share_hourly_max' => (int) config('docgen.share_hourly_max'),
            ],
            'queue' => [
                'waiting' => $waiting, 'full' => $waiting >= $queueMax,
                'message' => $waiting >= $queueMax ? "排队等着执行的已经有 {$waiting} 条，后面提交的先等着，前面做完会自动接着做，不用重新提交" : '',
            ],
            // stopped = 套餐到期或降级，自己新建的规则都停着
            'plan' => ['stopped' => $expired, 'message' => $expired ? '套餐已到期（或已降级），自己新建的自动化规则都停着，只发通知的也停。续费以后，新提交的单子接着执行，停着期间的通知不补发' : ''],
            'notify' => [
                'title_max' => 50, 'content_max' => 500, 'max_users' => 100, 'max_depts' => 20, 'max_fields' => 10,
                'max_recipients' => (int) config('docgen.notify_max_recipients'),
                'roles' => [['value' => 'super_admin', 'label' => '超级管理员'], ['value' => 'admin', 'label' => '管理员']],
            ],
            'notices' => self::NOTICES,
        ]);
    }

    /** 试运行：拿一张真实的单子看规则会做什么。不建单、不发通知、不留任何记录。 */
    public function dryRun(Request $request, int $id): JsonResponse
    {
        if ($request->attributes->get('is_admin') !== true) {
            return self::adminOnly();
        }
        $data = $request->validate(['record_id' => ['required', 'string', 'size:24', 'regex:/^[0-9a-fA-F]+$/']]);
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
        }
        $userId = (int) $request->attributes->get('user_id');
        try {
            return $this->company->strictly(fn (): JsonResponse => $this->tryOut($rule, $data['record_id'], $userId));
        } catch (PlatformUnavailable|ConnectionException) {
            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => PlatformUnavailable::MESSAGE.'，请稍后再试'], 503);
        }
    }

    private function tryOut(DgRule $rule, string $recordId, int $userId): JsonResponse
    {
        if (! $this->company->canDesign($userId, (int) $rule->source_system_id, (int) $rule->source_column_id)) {
            return self::noDesign();
        }
        if (! Automation::enabledFor((int) $rule->company_id)) {
            return self::off();
        }
        if (! RuleConfig::onSubmit($rule->config)) {
            return response()->json(['code' => 'DOCGEN_DRY_RUN_UNSUPPORTED', 'message' => '只有「表单提交后」的规则可以试运行'], 422);
        }

        // 整个包在一个一定回滚的事务里：下面的代码只读，万一哪天有人在里面加了写库，也写不进去
        DB::beginTransaction();
        try {
            $plan = $this->planner->dryRun($rule, $recordId, $userId);
            $notify = $plan === null ? null : $this->notifyPreview($rule, $plan);
        } finally {
            DB::rollBack();
        }
        if ($plan === null) {
            return response()->json(['code' => 'DOCGEN_RECORD_NOT_FOUND', 'message' => '这张单不存在、已删除，或者你没有权限查看'], 404);
        }

        return response()->json([
            'dry_run' => true,
            'outcome' => $plan['outcome'],
            'message' => $plan['message'],
            'record_title' => $plan['title'],
            'items' => array_map(static fn (array $i): array => [
                'key' => $i['key'], 'row_no' => $i['row_no'], 'status' => $i['status'], 'problems' => $i['problems'], 'summary' => $i['summary'],
            ], $plan['items']),
            'notify' => $notify,
        ]);
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>|null
     */
    private function notifyPreview(DgRule $rule, array $plan): ?array
    {
        if (! RuleConfig::notify($rule->config)['enabled'] || ! isset($plan['src'], $plan['detail']) || $plan['outcome'] !== Planner::GO) {
            return null;
        }
        $found = $this->notifier->recipients($rule, $plan['src'], $plan['detail']);
        $users = $found['users'] ?? [];
        // 点开的是哪张：和真发时一样，选了「生成的单据」但不止一张时，打开的是来源单
        $made = array_values(array_filter($plan['items'], static fn (array $i): bool => in_array($i['status'], [Planner::NEW, Planner::DONE], true)));
        $wantsTarget = RuleConfig::notify($rule->config)['link'] === 'target' && RuleConfig::generates($rule->config);
        $toTarget = $wantsTarget && count($made) === 1;
        $seen = $this->notifier->whoCanOpen($rule, $plan['src'], $plan['detail'], $users, $toTarget ? (int) $made[0]['actor_user_id'] : null);
        $texts = [];
        $list = [];
        foreach ($seen['people'] as $userId => $can) {
            $clear = $can['source'] !== false;
            $list[] = ['user_id' => $userId, 'name' => $users[$userId] !== '' ? $users[$userId] : $this->company->memberName($userId),
                'can_view_source' => $can['source'], 'can_view_link' => $can['link']]
                + ($texts[(int) $clear] ??= $this->notifier->render($rule, $plan['src'], $plan['detail'], $clear));
        }
        $notes = [$found === null ? '暂时查不到收件人，请稍后再试' : ($found['note'] === '' && $users === [] ? '没有找到收件人' : $found['note'])];
        if ($wantsTarget && ! $toTarget) {
            $notes[] = '这次会生成 '.count($made).' 张，通知点开的是来源单';
        }
        if ($seen['checked'] < count($users)) {
            $notes[] = '收件人共 '.count($users).' 个，只检查了其中 '.$seen['checked'].' 个能不能看到单子，其余的请自己核对发布权限';
        }

        return $this->notifier->render($rule, $plan['src'], $plan['detail'], true) + [
            'recipients' => $list, 'recipient_count' => count($users),
            'link' => $toTarget ? 'target' : 'source',
            'checked_count' => $seen['checked'], 'blocked_count' => $seen['blocked_count'], 'blocked' => $seen['blocked'],
            'note' => implode('；', array_filter($notes, static fn (string $n): bool => $n !== '')),
        ];
    }

    private static function adminOnly(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以设置自动化'], 403);
    }

    public static function noDesign(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_NO_DESIGN', 'message' => '你没有这张表单的设计权限，不能查看或设置它的自动化'], 403);
    }

    public static function off(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_AUTOMATION_OFF', 'message' => '「表单提交后」和「发通知」还没有开放'], 422);
    }
}
