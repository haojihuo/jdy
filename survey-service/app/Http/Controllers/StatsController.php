<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsSurveys;
use App\Survey\StatsBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class StatsController extends Controller
{
    use FindsSurveys;

    public function __construct(private readonly StatsBuilder $stats) {}

    public function show(Request $request, int $id): JsonResponse
    {
        $survey = $this->findManageable($request, $id);
        $key = "survey:stats:{$survey->id}:{$survey->response_count}:{$survey->published_version}";
        $fresh = $request->boolean('fresh');
        $data = $fresh
            ? $this->stats->build($survey)
            : Cache::remember($key, 30, fn () => $this->stats->build($survey));

        return response()->json(['data' => $data]);
    }
}
