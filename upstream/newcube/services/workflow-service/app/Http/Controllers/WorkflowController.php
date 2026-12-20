<?php

namespace App\Http\Controllers;

use App\Domain\Workflow\WorkflowDefinitionService;
use Illuminate\Http\Request;

class WorkflowController extends Controller
{
    public function __construct(
        private readonly WorkflowDefinitionService $workflows
    ) {}

    public function index()
    {
        return response()->json(['data' => $this->workflows->listDefinitions()]);
    }

    public function store(Request $request)
    {
        return response()->json($this->workflows->saveDefinition($request->all()));
    }

    public function startInstance(Request $request)
    {
        return response()->json($this->workflows->startInstance($request->all()));
    }
}
