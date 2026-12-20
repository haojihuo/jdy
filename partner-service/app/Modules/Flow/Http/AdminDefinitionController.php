<?php

namespace App\Modules\Flow\Http;

use App\Modules\Eligibility\Metrics\MetricCatalog;
use App\Modules\Eligibility\Services\RuleEvaluator;
use App\Modules\Eligibility\Services\ThresholdService;
use App\Modules\Flow\Definition\FormSchema;
use App\Modules\Flow\Definition\NodeTypes;
use App\Modules\Flow\Services\DefinitionService;
use App\Modules\Flow\Support\Api;
use App\Modules\Flow\Support\Ctx;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 平台端流程 / 表单 / 门槛配置（P2 §7.2；中间件 partner.admin） */
class AdminDefinitionController extends FlowController
{
    public function __construct(private readonly DefinitionService $defs) {}

    public function nodeTypes(): JsonResponse
    {
        return Api::ok([
            'node_types' => NodeTypes::TYPES, 'default_out' => NodeTypes::DEFAULT_OUT, 'purposes' => NodeTypes::PURPOSES,
            'actions' => NodeTypes::ACTIONS, 'fee_kinds' => NodeTypes::FEE_KINDS, 'form_field_types' => FormSchema::TYPES,
        ]);
    }

    // ---- 流程 ----
    public function flows(): JsonResponse
    {
        return Api::ok($this->defs->listFlows());
    }

    public function createFlow(Request $r): JsonResponse
    {
        $in = $r->validate(['flow_code' => 'required|string|max:48', 'name' => 'required|string|max:100', 'purpose' => 'required|string|max:16', 'remark' => 'nullable|string|max:255',
            // 「复制流程」（R3 P1-9）：copy_from 可以是 {flow_code, version?} 或直接一个流程编码；不带 version 时优先取草稿，再取最新版本
            'copy_from' => 'nullable', 'copy_from.flow_code' => 'sometimes|string|max:48', 'copy_from.version' => 'nullable|integer|min:1']);
        $src = $in['copy_from'] ?? null;
        if (is_string($src) && $src !== '') {
            $src = ['flow_code' => $src];
        }
        if (is_array($src) && ! empty($src['flow_code'])) {
            [$in['graph'], $in['settings']] = $this->defs->sourceDefinition((string) $src['flow_code'], isset($src['version']) ? (int) $src['version'] : null);
            $in['copied_from'] = ['flow_code' => (string) $src['flow_code'], 'version' => $src['version'] ?? null];
        }
        unset($in['copy_from']);

        return Api::ok($this->defs->createFlow($in, Ctx::userId($r), Ctx::ip($r)), 'ok', 201);
    }

    public function draft(Request $r, string $code): JsonResponse
    {
        return Api::ok($this->defs->draft($code, Ctx::userId($r)));
    }

    public function saveDraft(Request $r, string $code): JsonResponse
    {
        $in = $r->validate(['graph' => 'required|array', 'settings' => 'nullable|array', 'name' => 'nullable|string|max:100', 'updated_at' => 'nullable|string']);

        return Api::ok($this->defs->saveDraft($code, $in, Ctx::userId($r), Ctx::ip($r)));
    }

    public function validateDraft(string $code): JsonResponse
    {
        return Api::ok($this->defs->validate($code));
    }

    public function publish(Request $r, string $code): JsonResponse
    {
        return Api::ok($this->defs->publish($code, Ctx::userId($r), Ctx::ip($r)));
    }

    public function versions(string $code): JsonResponse
    {
        return Api::ok($this->defs->versions($code));
    }

    public function version(string $code, int $version): JsonResponse
    {
        return Api::ok($this->defs->version($code, $version));
    }

    public function copyVersion(Request $r, string $code, int $version): JsonResponse
    {
        return Api::ok($this->defs->copyVersion($code, $version, Ctx::userId($r), Ctx::ip($r)));
    }

    public function archive(Request $r, string $code, int $version): JsonResponse
    {
        return Api::ok($this->defs->archive($code, $version, Ctx::userId($r), Ctx::ip($r)));
    }

    public function dryRun(Request $r, string $code): JsonResponse
    {
        $in = $r->validate(['vars' => 'nullable|array', 'choices' => 'nullable|array', 'version' => 'nullable|integer']);

        return Api::ok($this->defs->dryRun($code, (array) ($in['vars'] ?? []), (array) ($in['choices'] ?? []), $in['version'] ?? null));
    }

    public function bindings(): JsonResponse
    {
        return Api::ok($this->defs->bindings());
    }

    public function saveBindings(Request $r): JsonResponse
    {
        $in = $r->validate(['items' => 'present|array', 'items.*.role_type_code' => 'required|string|max:32', 'items.*.plan_code' => 'nullable|string|max:32',
            'items.*.purpose' => 'required|string|max:16', 'items.*.flow_code' => 'nullable|string|max:48']);

        return Api::ok($this->defs->saveBindings($in['items'], Ctx::userId($r), Ctx::ip($r)));
    }

    // ---- 表单 ----
    public function forms(): JsonResponse
    {
        return Api::ok($this->defs->forms());
    }

    public function createForm(Request $r): JsonResponse
    {
        $in = $r->validate(['code' => 'required|string|max:48', 'name' => 'required|string|max:100', 'form_schema' => 'nullable|array', 'field_schema' => 'nullable|array']);

        return Api::ok($this->defs->createForm($in, Ctx::userId($r), Ctx::ip($r)), 'ok', 201);
    }

    public function formDraft(string $code): JsonResponse
    {
        return Api::ok($this->defs->formDraft($code));
    }

    public function saveFormDraft(Request $r, string $code): JsonResponse
    {
        $in = $r->validate(['form_schema' => 'nullable|array', 'field_schema' => 'nullable|array', 'name' => 'nullable|string|max:100']);

        return Api::ok($this->defs->saveFormDraft($code, $in, Ctx::userId($r), Ctx::ip($r)));
    }

    public function publishForm(Request $r, string $code): JsonResponse
    {
        return Api::ok($this->defs->publishForm($code, Ctx::userId($r), Ctx::ip($r)));
    }

    // ---- 指标与门槛 ----
    public function metrics(): JsonResponse
    {
        return Api::ok(MetricCatalog::describe());
    }

    public function thresholds(): JsonResponse
    {
        return Api::ok([
            'sets' => DB::table('pe_threshold_sets')->orderBy('code')->get()->map(fn ($s) => ThresholdService::present($s))->all(),
            'bindings' => DB::table('pe_threshold_bindings')->orderBy('role_type_code')->orderBy('plan_code')->get()->map(fn ($b) => (array) $b)->all(),
        ]);
    }

    /**
     * GET condition-sets：门槛组下拉（J 包套餐配置页用，字段 code / name / purpose / status）。
     * 门槛组本身不分用途；purpose 取它已挂载的用途（多个用逗号，未挂载为 onboard），status = ACTIVE / DISABLED。
     */
    public function conditionSets(): JsonResponse
    {
        $bind = DB::table('pe_threshold_bindings')->get()->groupBy('set_code');

        return Api::ok(DB::table('pe_threshold_sets')->orderBy('code')->get()->map(fn ($s) => [
            'code' => $s->code, 'name' => $s->name,
            'purpose' => isset($bind[$s->code]) ? implode(',', array_values(array_unique($bind[$s->code]->pluck('purpose')->all()))) : 'onboard',
            'status' => $s->status, 'block_apply' => (bool) $s->block_apply, 'updated_at' => $s->updated_at,
        ])->all());
    }

    public function saveThreshold(Request $r, ThresholdService $th): JsonResponse
    {
        $in = $r->validate(['code' => 'required|string|max:48|regex:/^[A-Z][A-Z0-9_]+$/', 'name' => 'required|string|max:100', 'rule_tree' => 'required|array',
            'block_apply' => 'nullable|boolean', 'reapply_cooldown_days' => 'nullable|integer|min:0|max:3650', 'guide_overrides' => 'nullable|array',
            'status' => 'nullable|in:ACTIVE,DISABLED', 'remark' => 'nullable|string|max:255']);

        return Api::ok(ThresholdService::present($th->saveSet($in, Ctx::userId($r), Ctx::ip($r))));
    }

    public function bindThreshold(Request $r, ThresholdService $th): JsonResponse
    {
        $in = $r->validate(['role_type_code' => 'required|string|max:32', 'plan_code' => 'nullable|string|max:32', 'purpose' => 'nullable|string|max:16', 'set_code' => 'nullable|string|max:48']);
        $th->bind($in['role_type_code'], (string) ($in['plan_code'] ?? ''), (string) ($in['purpose'] ?? 'onboard'), $in['set_code'] ?? null, Ctx::userId($r), Ctx::ip($r));

        return Api::ok(['saved' => true]);
    }

    /** POST thresholds/preview {rule_tree | set_code, company_id, force}：拿某家企业试算 */
    public function previewThreshold(Request $r, RuleEvaluator $ev): JsonResponse
    {
        $in = $r->validate(['rule_tree' => 'nullable|array', 'set_code' => 'nullable|string|max:48', 'company_id' => 'required|integer|min:1', 'force' => 'nullable|boolean']);
        $tree = $in['rule_tree'] ?? null;
        $over = [];
        if ($tree === null) {
            $s = DB::table('pe_threshold_sets')->where('code', (string) ($in['set_code'] ?? ''))->first() ?? throw FlowException::notFound('门槛组不存在');
            $tree = J::dec($s->rule_tree);
            $over = J::dec($s->guide_overrides);
        }
        $errs = RuleEvaluator::validateTree($tree);
        if ($errs !== []) {
            throw FlowException::invalid(['rule_tree' => $errs]);
        }

        return Api::ok($ev->evaluate($tree, (int) $in['company_id'], (bool) ($in['force'] ?? false), null, $over));
    }
}
