<?php

namespace Tests\Unit;

use App\Proto\ProtoFiles;
use App\Proto\ProtoLint;
use App\Proto\ProtoSpec;
use PHPUnit\Framework\TestCase;
use Tests\Feature\Pm\FakeWorld;

class ProtoLintTest extends TestCase
{
    private function rules(string $content, bool $isPage = true): array
    {
        return array_column((new ProtoLint)->checkContent('src/pages/X.vue', $content, $isPage), 'rule');
    }

    public function test_good_page_passes(): void
    {
        $this->assertSame([], $this->rules(FakeWorld::goodPage('src/pages/Hazards.vue')));
    }

    public function test_forbidden_requests_and_colors(): void
    {
        $bad = "<script setup lang=\"ts\">\nimport axios from 'axios';\nconst r = await fetch('/api/x');\nconsole.log(r); // TODO 删\n</script>\n<template><HsPage title=\"x\"><div style=\"color: #ff0000\">a</div></HsPage></template>\n<style scoped>.a { background: rgb(1, 2, 3); }</style>";
        $rules = $this->rules($bad);
        foreach (['no-axios', 'no-fetch', 'no-console', 'no-todo', 'no-hex', 'no-rgb'] as $r) {
            $this->assertContains($r, $rules, $r);
        }
    }

    public function test_slot_names_and_comments_do_not_trigger_color_or_url_rules(): void
    {
        $ok = "<script setup lang=\"ts\">\n// 参考 https://element-plus.org/zh-CN/component/table.html\n/* color: #fff 只是注释 */\nconst a = 1;\n</script>\n<template><HsPage title=\"x\"><el-table><el-table-column><template #default=\"{ row }\">{{ row.id }}</template><template #add>x</template></el-table-column></el-table></HsPage></template>";
        $this->assertSame([], $this->rules($ok));
    }

    public function test_page_must_use_hs_page_and_script_setup_ts(): void
    {
        $this->assertContains('hs-page', $this->rules("<script setup lang=\"ts\"></script>\n<template><div/></template>"));
        $this->assertContains('script-setup-ts', $this->rules("<script>\nexport default {}\n</script>\n<template><HsPage title=\"x\"/></template>"));
        // 非页面组件不要求 HsPage
        $this->assertSame([], $this->rules("<script setup lang=\"ts\"></script>\n<template><div/></template>", false));
    }

    public function test_dom_escape_and_api_calls_flagged(): void
    {
        $rules = $this->rules("<script setup lang=\"ts\">\nimport { api } from '@/hs';\nwindow.parent.postMessage({}, '*');\nconst x = api.get<string>('api/x');\n</script>\n<template><HsPage title=\"x\"/></template>");
        $this->assertContains('no-dom-escape', $rules);
        $this->assertContains('no-api', $rules);
    }

    public function test_path_whitelist(): void
    {
        $this->assertTrue(ProtoFiles::modelMayWrite('src/pages/Hazards.vue'));
        $this->assertTrue(ProtoFiles::modelMayWrite('src/pages/hazards/Detail.vue'));
        $this->assertTrue(ProtoFiles::modelMayWrite('src/components/StatusTag.vue'));
        $this->assertFalse(ProtoFiles::modelMayWrite('src/hs/api.ts'), '壳文件不能碰');
        $this->assertFalse(ProtoFiles::modelMayWrite('src/main.ts'));
        $this->assertFalse(ProtoFiles::modelMayWrite('src/proto/data.ts'), '假数据由程序写');
        $this->assertFalse(ProtoFiles::modelMayWrite('src/router.ts'));
        $this->assertFalse(ProtoFiles::modelMayWrite('../console/.env'));
        $this->assertFalse(ProtoFiles::modelMayWrite('src/pages/../../x.vue'));
        $this->assertFalse(ProtoFiles::modelMayWrite('/etc/passwd'));
        $this->assertFalse(ProtoFiles::modelMayWrite('src/pages/x.js'));
        $this->assertTrue(ProtoFiles::programMayWrite('src/proto/manifest.ts'));
        $this->assertTrue(ProtoFiles::programMayWrite('hardsys.json'));
        $this->assertFalse(ProtoFiles::programMayWrite('src/hs/proto.ts'));
    }

    public function test_spec_normalize_repairs_model_output(): void
    {
        $spec = ProtoSpec::normalize([
            'roles' => [['name' => '普通员工', 'level' => 'staff', 'permissions' => ['Hazard.View']], ['key' => 'admin', 'name' => '管理员', 'level' => 'admin', 'data_scope' => 'all', 'permissions' => ['hazard.view', 'hazard.review']]],
            'pages' => [
                ['key' => 'hazard list', 'title' => '隐患台账', 'kind' => 'table', 'icon' => 'warning-filled', 'permission' => 'hazard.view', 'actions' => [['label' => '上报', 'permission' => 'hazard.report']]],
                ['key' => 'home', 'path' => '/隐患', 'title' => '工作台'],
                ['key' => 'home', 'title' => '重复 key 应丢弃'],
            ],
            'entities' => [['key' => 'hazard', 'name' => '隐患', 'fields' => [['key' => 'status', 'type' => 'enum', 'options' => ['open', ['value' => 'done', 'label' => '闭环', 'tag' => 'success']]]], 'rows' => [['status' => 'open', 'junk' => 1]]]],
        ], '安全管理系统', 'safety');

        $this->assertSame('safety', $spec['system']['slug']);
        $this->assertSame('admin', $spec['roles'][0]['key'], '全权限角色排第一');
        $this->assertSame('role1', $spec['roles'][1]['key'], '中文名派生不出 key 时按序号兜底，不能把角色丢了');
        $this->assertSame('employee', $spec['roles'][1]['level'], '非法 level 回落 employee');
        $this->assertContains('hazard.report', $spec['roles'][0]['permissions'], '管理员补齐所有权限点');
        $this->assertSame(['hazard.view', 'hazard.review', 'hazard.report'], array_column($spec['permissions'], 'key'));
        $this->assertCount(2, $spec['pages']);
        $this->assertSame('hazard_list', $spec['pages'][0]['key']);
        $this->assertSame('list', $spec['pages'][0]['kind'], '非法 kind 回落 list');
        $this->assertSame('Document', $spec['pages'][0]['icon'], '不在白名单的图标回落 Document');
        $this->assertSame('src/pages/HazardList.vue', $spec['pages'][0]['file'], 'file 由 key 派生');
        $this->assertSame('/home', $spec['pages'][1]['path'], '非法 path 回落到 key');
        $this->assertSame('', $spec['entities'][0]['fields'][0]['options'][0]['type']);
        $this->assertSame('success', $spec['entities'][0]['fields'][0]['options'][1]['type']);
        $this->assertArrayNotHasKey('junk', $spec['entities'][0]['rows'][0], 'rows 只保留声明过的字段');
        $this->assertSame(1, $spec['entities'][0]['rows'][0]['id']);
        $this->assertNotEmpty($spec['users']);
        $this->assertNotEmpty($spec['depts']);
        $this->assertCount(2, $spec['menus']);
    }

    public function test_spec_normalize_keeps_row_id_numeric(): void
    {
        // 真跑时模型把业务单号放进 id（"LOG-2026-0001"）、数字字段给字符串，data.ts 的 Row.id: number 直接 vue-tsc 失败
        $spec = ProtoSpec::normalize([
            'roles' => [['key' => 'admin', 'name' => '管理员', 'level' => 'admin', 'permissions' => ['x.view']]],
            'pages' => [['key' => 'home', 'title' => '首页']],
            'entities' => [
                ['key' => 'log', 'name' => '日志', 'fields' => [['key' => 'id', 'label' => '编号', 'type' => 'string'], ['key' => 'count', 'label' => '次数', 'type' => 'number']],
                    'rows' => [['id' => 'LOG-2026-0001', 'count' => '3'], ['id' => 'LOG-2026-0002', 'count' => 4]]],
                ['key' => 'hazard', 'name' => '隐患', 'fields' => [['key' => 'no', 'label' => '单号', 'type' => 'string'], ['key' => 'title', 'type' => 'string']],
                    'rows' => [['id' => 'YH-0001', 'title' => 't']]],
            ],
        ], 's', 's');

        $log = $spec['entities'][0];
        $this->assertSame(['no', 'count'], array_column($log['fields'], 'key'), '模型声明的 id 字段改名成 no');
        $this->assertSame([1, 2], array_column($log['rows'], 'id'));
        $this->assertSame('LOG-2026-0001', $log['rows'][0]['no'], '业务单号挪到 no');
        $this->assertSame(3, $log['rows'][0]['count'], '数字字段的数字串转成数字');
        $this->assertSame(4, $log['rows'][1]['count']);
        $hz = $spec['entities'][1];
        $this->assertSame(1, $hz['rows'][0]['id']);
        $this->assertSame('YH-0001', $hz['rows'][0]['no'], '没声明 id 字段但行里带字符串 id → 填进空着的 no');
    }
}
