<?php

namespace App\Console\Commands;

use App\Billing\AiService;
use App\Llm\ModelRegistry;
use App\Page\Assistant\Shot\Shooter;
use App\Page\Assistant\Shot\ShotFailed;
use App\Page\Build\BundleStore;
use App\Page\Build\Compiler;
use Illuminate\Console\Command;
use Throwable;

/**
 * 页面助手的自检（安装脚本最后跑一遍，平时也可以手工跑）：
 * 哪些企业能用、模型配了哪几个（只报名字和有没有密钥，不打印密钥）、记点数通不通、截图通不通。
 * --shot 真拍一张：现编一个固定的小页面、喂几行假数据、走一遍和助手一样的截图路，拍完把编译结果删掉。
 * 不调模型、不花钱、不写库。
 */
class AssistCheck extends Command
{
    protected $signature = 'page:assist-check {--shot : 真起一次截图}';

    protected $description = '页面助手自检：模型、记点数、截图';

    private const PAGE = <<<'VUE'
<template>
  <PgPage title="截图自检">
    <PgGrid :cols="2">
      <PgStat label="行数" :value="total" unit="行" />
      <PgCard title="清单">
        <PgTable :rows="items" :columns="columns" />
      </PgCard>
    </PgGrid>
  </PgPage>
</template>

<script setup>
import { useQuery } from 'page-sdk';

const { items, total } = useQuery('rows');
const columns = [
  { key: 'name', label: '名称' },
  { key: 'amount', label: '数量' },
];
</script>
VUE;

    public function handle(ModelRegistry $models, AiService $ai, Shooter $shooter, Compiler $compiler, BundleStore $bundles): int
    {
        $ok = true;
        // 平台后台 X5：开放范围以 pg_settings 为准，没配用 .env 的 PAGE_AI_COMPANIES
        $access = app(\App\Page\Admin\AssistAccess::class)->current();
        $companies = $access['company_ids'];
        $this->line('开放范围（'.($access['source'] === 'db' ? '平台后台设置' : '.env 默认').'）：'.match ($access['mode']) {
            'all' => '全部企业',
            'plan' => '按套餐（f_page_assist）'.($companies === [] ? '' : ' + 名单 '.implode('、', $companies)),
            default => $companies === [] ? '名单为空，助手对谁都不开' : '名单 '.implode('、', $companies),
        });

        $chain = $models->chain();
        $configured = array_map(fn ($spec): string => $spec->id, $chain);
        $wanted = (array) config('models.chain');
        $this->line('模型（按先后）：'.($configured === [] ? '（一个能用的都没有：没配密钥）' : implode(' → ', $configured)));
        $missing = array_values(array_diff($wanted, $configured));
        if ($missing !== []) {
            $this->line('  没配密钥、用不上的：'.implode('、', $missing));
        }
        if ($configured === [] && ($companies !== [] || $access['mode'] !== 'list')) {
            $ok = false;
        }

        $token = (string) config('assistant.ai_internal_token');
        if ($token === '') {
            $this->line('记点数：没接（没有 ai-service 的内部口令）——不记点数、不查额度');
        } else {
            $company = (int) ($companies[0] ?? 0);
            $quota = $company > 0 ? $ai->summary($company) : null;
            $this->line('记点数：接了'.match (true) {
                $company === 0 => '',
                $quota === null => '，但现在问不到 ai-service 的额度接口',
                ! empty($quota['enforced']) => '；企业 '.$company.' 本月剩 '.round((float) ($quota['remaining'] ?? 0), 1).' 点',
                default => '；企业 '.$company.' 不限额度',
            });
        }
        if ($companies !== []) {
            $company = (int) $companies[0];
            $this->line('外部 AI 授权（企业 '.$company.'）：'.($ai->dataAllowed($company, 1, 'kimi') ? '开了，Kimi 在可用范围里——助手能看样例数据、截图用真数据'
                : ($ai->dataAllowed($company, 1) ? '开了，但服务商名单里没有 Kimi——对主力模型按没授权算' : '没开或者问不到——助手只看字段结构，截图用假数据')));
        }

        $this->line('截图：'.match (true) {
            (string) config('assistant.shots.driver') === 'off' => '没开（助手不看图）',
            $shooter->available() => '开着（'.config('assistant.shots.driver').'）',
            default => '设置是开的，但截图程序连不上',
        });

        if ($this->option('shot')) {
            if (! $shooter->available()) {
                $this->line('  真拍一张：拍不了');

                return self::FAILURE;
            }
            $key = null;
            try {
                $built = $compiler->compile(self::PAGE, ['rows']);
                if (! ($built['ok'] ?? false)) {
                    $this->line('  真拍一张：自检页面没编过：'.json_encode($built['errors'] ?? [], JSON_UNESCAPED_UNICODE));

                    return self::FAILURE;
                }
                $key = $bundles->put((string) $built['js'], (string) ($built['css'] ?? ''))['key'];
                $rows = [];
                for ($i = 1; $i <= 6; $i++) {
                    $rows[] = ['_id' => 'check'.$i, 'name' => '示例 '.$i, 'amount' => $i * 3];
                }
                $started = microtime(true);
                $shot = $shooter->shoot($key, $compiler->runtimeVersion(), [
                    'boot' => [
                        'viewer' => ['user_id' => 1, 'member_id' => 1, 'name' => '示例用户', 'dept_id' => 1, 'dept_name' => '示例部门'],
                        'page' => ['id' => 0, 'name' => '截图自检', 'system_id' => 0, 'column_id' => 0],
                        'sources' => [[
                            'key' => 'rows', 'kind' => 'form', 'label' => '示例',
                            'fields' => [['name' => 'name', 'label' => '名称', 'type' => 'text'], ['name' => 'amount', 'label' => '数量', 'type' => 'number']],
                            'params' => (object) [], 'sortable' => [], 'page_size' => 20, 'uses_me' => false,
                        ]],
                        'preview' => true,
                    ],
                    'data' => ['rows' => ['items' => $rows, 'total' => count($rows), 'updated_at' => null]],
                ]);
                $this->line(sprintf('  真拍一张：成了，%d×%d，%d 字节，%.1f 秒；程序检查 %s', $shot['width'], $shot['height'], strlen($shot['png']), microtime(true) - $started,
                    $shot['findings'] === [] ? '没发现问题' : '说：'.implode('；', $shot['findings'])));
            } catch (ShotFailed $e) {
                $this->line('  真拍一张：没成——'.$e->getMessage());
                $ok = false;
            } catch (Throwable $e) {
                $this->line('  真拍一张：出错——'.mb_substr($e->getMessage(), 0, 200));
                $ok = false;
            } finally {
                $bundles->delete($key);
            }
        }

        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
