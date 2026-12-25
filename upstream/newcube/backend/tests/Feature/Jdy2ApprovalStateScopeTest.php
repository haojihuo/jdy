<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2ApprovalStateScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** jdy2 overlay（S06-8）：按表单编号查审批状态只回有权看的。 */
class Jdy2ApprovalStateScopeTest extends TestCase
{
    public function test_states_are_limited_to_participants_and_data_scope(): void
    {
        config(['atomic.company_url' => 'http://company.stub']);
        Http::fake(['company.stub/*' => Http::response(['can_read' => true, 'created_by_user_ids' => [5]], 200)]);
        $item = static fn (string $id, int $by, bool $mine = false): array => ['form_instance_id' => $id, 'viewer' => ['column_id' => 4, 'initiator_id' => $by, 'participant' => $mine]];
        $request = Request::create('/api/v1/approval-runtime/instances/by-forms', 'GET', ['system_id' => 1]);
        $request->attributes->set('company_id', 1);
        $request->attributes->set('user_id', 5);
        $res = (new Jdy2ApprovalStateScope)->handle($request, static fn () => new JsonResponse(['items' => [$item('a', 5), $item('b', 6), $item('c', 6, true), ['form_instance_id' => 'old']]]));
        $this->assertSame([['form_instance_id' => 'a'], ['form_instance_id' => 'c'], ['form_instance_id' => 'old']], $res->getData(true)['items']);
        Http::assertSentCount(1);
    }

    public function test_scope_all_none_and_upstream_failure(): void
    {
        config(['atomic.company_url' => 'http://company.stub']);
        $run = function (mixed $fake): array {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(['company.stub/*' => $fake]);
            $request = Request::create('/api/v1/approval-runtime/instances/by-forms', 'GET', ['system_id' => 1]);
            $request->attributes->set('company_id', 1);
            $request->attributes->set('user_id', 5);
            $row = static fn (string $id, bool $mine): array => ['form_instance_id' => $id, 'viewer' => ['column_id' => 4, 'initiator_id' => 6, 'participant' => $mine]];
            $res = (new Jdy2ApprovalStateScope)->handle($request, static fn () => new JsonResponse(['items' => [$row('other', false), $row('mine', true)]]));

            return array_column($res->getData(true)['items'], 'form_instance_id');
        };
        $this->assertSame(['mine'], $run(Http::response(['can_read' => false], 200)));
        $this->assertSame(['mine'], $run(Http::response([], 500)));
        $this->assertSame(['mine'], $run(Http::response(['message' => 'x'], 403)));
        $all = $run(Http::response(['can_read' => true, 'created_by_user_ids' => null], 200));
        fwrite(STDERR, '全部权限='.json_encode($all).PHP_EOL);
        $this->assertSame(['other', 'mine'], $all);
    }

    public function test_filter_is_attached_to_the_route(): void
    {
        $route = app('router')->getRoutes()->match(Request::create('/api/v1/approval-runtime/instances/by-forms', 'GET'));
        $this->assertContains(Jdy2ApprovalStateScope::class, $route->gatherMiddleware());
    }
}
