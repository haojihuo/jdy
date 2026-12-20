<?php

/** 真 HTTP 走查用：跑的是正式的 ai-service，只把排步骤换成照契约样例给（CUBE_WALK_PLANNER=real 时连这个也不换） */

use App\Domain\CubeBuild\Contracts\CubePlanner;
use Illuminate\Http\Request;
use Tests\Support\CubeSim\SamplePlanner;

require __DIR__.'/../../../../vendor/autoload.php';
$app = require __DIR__.'/../../../../bootstrap/app.php';
if (getenv('CUBE_WALK_PLANNER') !== 'real') {
    $app->booted(static fn () => $app->instance(CubePlanner::class, new SamplePlanner));
}
$app->handleRequest(Request::capture());
