<?php

/** 真 HTTP 走查之二：步骤由正式的规划器按图纸排（CUBE_WALK_PLANNER=real），不调模型。MySQL 会打乱 JSON 里键的先后，这里专门看它有没有影响 */

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Models\AiGenSession;
use Tests\Support\CubeBlueprints;
use Tests\Support\CubeSim\CubeWorld;
use Tests\Support\CubeSim\HeadlessExecutor;

require __DIR__.'/../../../../vendor/autoload.php';
putenv('DB_CONNECTION=mysql');
$app = require __DIR__.'/../../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$http = static function (string $method, string $url, array $body = [], array $headers = []): array {
    $r = Illuminate\Support\Facades\Http::withHeaders($headers)->acceptJson()->timeout(60)->send($method, $url, $method === 'GET' ? ['query' => $body] : ['json' => $body === [] ? new stdClass : $body]);

    return [$r->status(), $r->json() ?? []];
};
$gw = static fn (string $m, string $p, array $b, array $h = []) => $http($m, getenv('WALK_GW').'/api/v1/'.$p, $b, $h + ['Authorization' => 'Bearer u43']);
$w = new CubeWorld;
$w->user(7, 43, 'super_admin', [], true, '老板');
$bad = 0;
foreach ([3 => 900, 10 => 901, 40 => 902] as $count => $system) {
    $w->system(7, $system, '系统'.$count);
    $w->s['writes'] = [];
    $http('POST', getenv('WALK_UP').'/_world', ['s' => $w->s]);
    $session = AiGenSession::query()->create(['company_id' => 7, 'user_id' => 43, 'mode' => 'studio', 'stage' => 'intent', 'status' => 'active', 'phase' => 'ready', 'title' => '测试', 'intent_text' => '测试', 'token_usage' => [], 'working_json' => $count === 3 ? CubeBlueprints::three() : CubeBlueprints::many($count)]);
    [$s] = $gw('POST', "ai-generator/cube-build/systems/{$system}/open", ['session_id' => $session->id]);
    $x = new HeadlessExecutor(
        static fn (string $m, string $p, array $b) => $gw($m, 'ai-generator/cube-build/'.$p, $b),
        static fn (string $m, string $p, array $b, ?string $t) => $gw($m, $p, $b, ['X-System-Id' => (string) $system, 'X-Jdy2-Cube-Actor' => 'ai'] + ($t === null ? [] : ['X-Jdy2-Cube-Ticket' => $t])),
        $system,
    );
    $t0 = microtime(true);
    $list = $x->start();
    $end = $x->build();
    $w->s = $http('POST', getenv('WALK_UP').'/_world')[1];
    $left = Illuminate\Support\Facades\DB::table('ai_cube_batches')->where('run_id', $x->run)->whereNotIn('status', ['done'])->get(['title', 'status', 'error'])->all();
    // 字段的先后和图纸一致：分组标题之类放不上的不算，只比都有的
    $order = true;
    $blue = app(BlueprintRepository::class)->latest($session)->forms();
    foreach ($list['forms'] as $f) {
        $want = array_column($blue[$f['key']]['fields'] ?? $blue[$f['key']]['fieldSchema'] ?? [], 'label');
        $have = array_column($w->fields($w->named($f['name'])), 'label');
        $have = array_values(array_intersect($have, $want));
        $order = $order && $have === array_values(array_intersect($want, $have));
    }
    $facts = ['打开' => $s === 201, '搭完' => $end === 'done', '没有放着没做的' => $left === [], '表单数对' => count($w->writes('column')) === count($list['forms']) + count($list['groups']), '审批流数对' => count($w->writes('flow')) === count($list['flows']),
        // 互相关联的表单允许补存一次，再多就是在反复重存（键的先后变了会这样）
        '每张最多补存一次' => max(array_count_values(array_column($w->writes('definition'), 'column'))) <= 2,
        '字段先后没乱' => $order, '没有残留代号' => ! str_contains(json_encode([$w->s['defs'], $w->s['flows']]), '$ref'), '没有发布启用删除' => [...$w->writes('publish'), ...$w->writes('enable'), ...$w->writes('delete')] === []];
    foreach ($facts as $what => $ok) {
        $bad += $ok ? 0 : 1;
        echo $ok ? 'OK   ' : 'FAIL ', "{$count} 张：{$what}\n";
    }
    if ($left !== []) {
        echo json_encode($left, JSON_UNESCAPED_UNICODE), "\n";
    }
    printf("     用时 %.1f 秒，保存 %d 次\n", microtime(true) - $t0, count($w->writes('definition')));
}
echo "失败 {$bad}\n";
exit($bad === 0 ? 0 : 1);
