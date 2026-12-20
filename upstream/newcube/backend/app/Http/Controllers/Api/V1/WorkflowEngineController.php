<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\FlowEngine\WorkflowDefinitionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 流程引擎网关控制器。
 * 封装流程定义与实例启动接口，确保 local/remote 返回契约一致。
 */
class WorkflowEngineController extends Controller
{
    /**
     * 注入流程定义服务实例。
     */
    public function __construct(
        private readonly WorkflowDefinitionService $workflows
    ) {}

    /**
     * 获取流程定义列表。
     */
    public function index()
    {
        // remote 模式下由 workflow-service 提供流程定义数据。
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.workflow_url').'/api/v1/flows/definitions');

            return response()->json($r->json(), $r->status());
        }

        return response()->json(['data' => $this->workflows->listDefinitions()]);
    }

    /**
     * 保存流程定义。
     */
    public function store(Request $request)
    {
        // 控制器仅编排调用，具体流程定义合法性由流程领域层负责。
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.workflow_url').'/api/v1/flows/definitions', $request->all());

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->workflows->saveDefinition($request->all()));
    }

    /**
     * 启动流程实例。
     */
    public function startInstance(Request $request)
    {
        // 启动流程实例与定义管理分离，维持清晰职责边界。
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.workflow_url').'/api/v1/flows/instances', $request->all());

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->workflows->startInstance($request->all()));
    }
}
