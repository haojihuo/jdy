<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormSchemaService;
use Illuminate\Http\Request;

class FormsController extends Controller
{
    public function __construct(
        private readonly FormSchemaService $forms
    ) {}

    public function show(string $key)
    {
        $schema = $this->forms->getSchema($key);

        if ($schema === null) {
            return \Newcube\Nacos\Api\ApiError::json('SCHEMA_NOT_FOUND', 'common.schema_not_found', 404);
        }

        return response()->json($schema);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'key' => 'required|string',
            'fields' => 'required|array',
        ]);

        return response()->json($this->forms->saveSchema($data['key'], $data));
    }
}
