<?php

namespace Tests\Feature;

use App\Domain\Generation\Prompt\PlatformPrimer;
use App\Models\AiExpert;
use Database\Seeders\AiExpertSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 内置知识包与平台自带能力的边界。
 *
 * 用户账号、部门、角色权限、数据可见范围这几样，企业开通就有，平台里有专门的
 * 界面在管。知识包再声明一张「用户账号档案」「岗位权限矩阵」，生成出来的系统
 * 就会和平台各记一份、对不上账，用户得维护两遍。
 *
 * 这类表单最容易在补充行业细节时顺手加回来 —— 写规则的人想的是「这个行业确实
 * 要管权限」，而不是「平台已经管了」。所以把边界钉在测试里。
 *
 * 要区分的是业务组织：法人、工厂、仓储中心是单据的归属主体，和行政部门不是
 * 一回事，该建还是要建。所以这里只按表单名做精确匹配，不去猜 purpose 的语义。
 */
class ExpertPackPlatformBoundaryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 平台自带能力的表单名特征词。
     *
     * 刻意不收「组织」「部门」这类宽泛词：ERP 的「组织与工厂」是业务组织，
     * 收进来会误伤。
     */
    private const PLATFORM_OWNED = [
        '用户账号',
        '账号档案',
        '账号管理',
        '用户管理',
        '角色管理',
        '角色权限',
        '权限矩阵',
        '权限分配',
        '授权变更',
        '数据范围',
        '数据权限',
        '组织架构',
        '登录',
    ];

    /** @return array<int, AiExpert> */
    private function builtinExperts(): array
    {
        $this->seed(AiExpertSeeder::class);

        $experts = AiExpert::query()->whereNull('company_id')->get()->all();

        $this->assertNotEmpty($experts, '一个内置专家都没 seed 出来');

        return $experts;
    }

    public function test_no_builtin_pack_rebuilds_what_the_platform_already_owns(): void
    {
        foreach ($this->builtinExperts() as $expert) {
            foreach ($expert->knowledgePack()->modules() as $module) {
                foreach ($module['forms'] ?? [] as $form) {
                    $name = (string) ($form['name'] ?? '');

                    foreach (self::PLATFORM_OWNED as $word) {
                        $this->assertStringNotContainsString(
                            $word,
                            $name,
                            "专家「{$expert->code}」的表单「{$name}」在重复平台自带的能力（命中「{$word}」）。"
                            .'账号、角色、权限、数据范围由平台管，知识包不要建表。',
                        );
                    }
                }
            }
        }
    }

    /** 密码一旦进了业务表单就是明文存储，平台的登录体系才是它该待的地方 */
    public function test_no_builtin_pack_asks_users_to_type_a_password(): void
    {
        foreach ($this->builtinExperts() as $expert) {
            foreach ($expert->knowledgePack()->modules() as $module) {
                foreach ($module['forms'] ?? [] as $form) {
                    foreach ($form['fields'] ?? [] as $field) {
                        $label = (string) ($field['label'] ?? '');

                        $this->assertStringNotContainsString(
                            '密码',
                            $label,
                            "专家「{$expert->code}」的表单「{$form['name']}」有「{$label}」字段。",
                        );
                    }
                }
            }
        }
    }

    /**
     * 边界要写在提示词里，模型才会在蓝本之外自己扩写时守住它。
     *
     * 「用户账号档案」这类表单正是模型扩写出来的，知识包里根本没有。
     */
    public function test_the_platform_primer_tells_the_model_where_the_boundary_is(): void
    {
        $text = PlatformPrimer::capabilities();

        $this->assertStringContainsString('【平台已经自带的，不要做成表单】', $text);

        foreach (['用户账号', '角色', '数据', '范围'] as $word) {
            $this->assertStringContainsString($word, $text, "平台能力说明里没提到「{$word}」。");
        }

        // 业务组织必须被明确豁免，否则模型会连「工厂」「仓储中心」都不敢建
        $this->assertStringContainsString('工厂', $text, '平台能力说明没有把业务组织从禁区里摘出来。');
    }

    /** 报表看板由 PageBuilder 从数据流推导，模型在栏目树里再放一个就重复了 */
    public function test_the_platform_primer_stops_claiming_the_platform_has_no_charts(): void
    {
        $text = PlatformPrimer::capabilities();

        $this->assertStringContainsString('【不用你设计，系统会自动生成】', $text);
        $this->assertStringNotContainsString('图表仪表盘、移动端', $text, '仪表盘仍被当成平台做不到的事。');
    }
}
