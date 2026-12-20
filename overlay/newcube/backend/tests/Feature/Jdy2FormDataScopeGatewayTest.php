<?php

namespace Tests\Feature;

use App\Http\Middleware\Jdy2ApprovalStateScope;
use App\Support\Jdy2\RuntimeDefinitionFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** jdy2 overlay（S05-10、S06-8）：员工读定义去掉用不着的隐藏字段；按表单编号查审批状态只回有权看的。 */
class Jdy2FormDataScopeGatewayTest extends TestCase
{
    public function test_hidden_fields_are_removed_unless_the_page_needs_them(): void
    {
        $f = static fn (string $id, array $x = []): array => $x + ['id' => $id, 'code' => 'c_'.$id, 'type' => 'number', 'label' => '名'.$id];
        $ids = array_column(RuntimeDefinitionFields::forEmployee([
            $f('show'), $f('secret', ['visible' => false, 'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '']]),
            $f('calc', ['visible' => false, 'specialSettings' => ['formulaText' => '{c_rate}*2']]), $f('rate', ['visible' => false]),
            $f('dflt', ['visible' => false, 'specialSettings' => ['defaultValue' => 5]]),
            $f('box', ['type' => 'subform', 'visible' => false]), $f('inbox', ['parentId' => 'box']),
            // 子表整表重写：页面不知道有隐藏列，一存就丢，所以看得见的子表里的隐藏列要留着
            $f('sub', ['type' => 'subform']), $f('subhide', ['parentId' => 'sub', 'visible' => false]),
        ]), 'id');
        $this->assertSame(['show', 'calc', 'rate', 'dflt', 'sub', 'subhide'], $ids);
    }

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
}
