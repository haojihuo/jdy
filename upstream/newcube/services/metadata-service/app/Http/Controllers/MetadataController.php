<?php

namespace App\Http\Controllers;

use App\Domain\Metadata\EntityMetadataService;
use Illuminate\Http\Request;

class MetadataController extends Controller
{
    public function __construct(
        private readonly EntityMetadataService $metadata
    ) {}

    public function entities()
    {
        return response()->json(['data' => $this->metadata->listEntities()]);
    }

    public function storeEntity(Request $request)
    {
        $payload = $request->validate([
            'key' => 'required|string',
            'title' => 'required|string',
            'storage' => 'required|string|in:mysql,mongodb',
        ]);

        return response()->json($this->metadata->registerEntity($payload));
    }
}
