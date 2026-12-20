<?php

namespace App\Http\Controllers;

use App\Domain\Rules\RuleEvaluationService;
use Illuminate\Http\Request;

class RulesController extends Controller
{
    public function __construct(
        private readonly RuleEvaluationService $rules
    ) {}

    public function evaluate(Request $request)
    {
        $data = $request->validate([
            'context' => 'required|array',
            'rules' => 'required|array',
            'rules.*.field' => 'required|string',
            'rules.*.op' => 'required|string',
            'rules.*.value' => 'nullable',
        ]);

        return response()->json(
            $this->rules->evaluate($data['context'], $data['rules'])
        );
    }
}
