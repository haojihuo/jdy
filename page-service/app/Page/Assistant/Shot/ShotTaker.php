<?php

namespace App\Page\Assistant\Shot;

use App\Http\Controllers\Present;
use App\Models\AssistShot;
use App\Models\Page;
use App\Models\PageVersion;
use App\Page\Manifest\FieldKinds;
use App\Page\Platform\CompanyClient;
use App\Page\Platform\PlatformUnavailable;
use App\Page\Query\QueryRejected;
use App\Page\Query\QueryRunner;

/**
 * 给一版页面拍预览图：先按清单把数据取好（或者造假数据），喂给截图程序，把图存到页面服务自己的目录里。
 *
 *   企业开了「外部 AI 授权」：用真数据（以让助手干活的那个人的身份取，和他自己打开预览看到的一样）；
 *   没开：每个数据源按字段类型造十来行假数据，访问者也是假的——图要发给外部模型看，真数据不能出去。
 */
final class ShotTaker
{
    public function __construct(
        private readonly Shooter $shooter,
        private readonly QueryRunner $runner,
        private readonly CompanyClient $company,
    ) {}

    public function available(): bool
    {
        return $this->shooter->available();
    }

    /**
     * @return array{shot: AssistShot, findings: list<string>, png: string}
     *
     * @throws ShotFailed
     */
    public function take(Page $page, PageVersion $version, int $runId, int $userId, bool $real): array
    {
        if ($version->build_status !== PageVersion::OK || ! is_string($version->bundle_key) || ! is_string($version->runtime_version)) {
            throw new ShotFailed('这一版没有编译通过，拍不了');
        }
        $sources = $version->resolved['sources'] ?? [];
        $notes = [];
        $data = [];
        if ($real) {
            $viewer = $this->company->viewer($userId);
            foreach ($sources as $s) {
                try {
                    $got = $this->runner->run($version, (string) $s['key'], ['page_size' => min((int) config('assistant.shots.rows'), (int) config('page.max_page_size'))], $viewer);
                    $data[$s['key']] = ['items' => $got['items'], 'total' => $got['total'], 'updated_at' => $got['updated_at']];
                    if ($got['total'] === 0) {
                        $notes[] = "数据源 {$s['key']} 现在一条数据都没有（图上是空状态）";
                    }
                } catch (QueryRejected|PlatformUnavailable $e) {
                    $data[$s['key']] = ['items' => [], 'total' => 0, 'updated_at' => null];
                    $notes[] = "数据源 {$s['key']} 取数没成：".$e->getMessage();
                }
            }
        } else {
            $viewer = ['user_id' => 1, 'member_id' => 1, 'name' => '示例用户', 'dept_id' => 1, 'dept_name' => '示例部门'];
            foreach ($sources as $s) {
                $items = self::fakeRows($s, 12);
                $data[$s['key']] = ['items' => $items, 'total' => count($items), 'updated_at' => null];
            }
            $notes[] = '企业没有开外部 AI 授权，图上是按字段类型造的假数据，不是真数据';
        }

        $shot = $this->shooter->shoot($version->bundle_key, $version->runtime_version, [
            'boot' => [
                'viewer' => $viewer,
                'page' => ['id' => $page->id, 'name' => $page->name, 'system_id' => $page->system_id, 'column_id' => $page->column_id],
                // 和正式打开时一样：栏目号只给平台页面用，不往页面里发
                'sources' => array_map(fn (array $s): array => array_diff_key($s, ['column_id' => true]), Present::sources($sources)),
                'preview' => true,
            ],
            'data' => (object) $data,
        ]);

        $dir = rtrim((string) config('assistant.shots.dir'), '/\\');
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $file = bin2hex(random_bytes(16));
        if (@file_put_contents($dir.DIRECTORY_SEPARATOR.$file.'.png', $shot['png']) === false) {
            throw new ShotFailed('截图存不下来');
        }
        $findings = array_values(array_merge($shot['findings'], $notes));
        $row = AssistShot::query()->create([
            'page_id' => $page->id,
            'run_id' => $runId,
            'version_id' => $version->id,
            'file' => $file,
            'width' => $shot['width'],
            'height' => $shot['height'],
            'bytes' => strlen($shot['png']),
            'findings' => $findings,
            'data_mode' => $real ? 'real' : 'sample',
            'created_at' => now(),
        ]);
        $this->prune($page->id);

        return ['shot' => $row, 'findings' => $findings, 'png' => $shot['png']];
    }

    public static function path(AssistShot $shot): string
    {
        return rtrim((string) config('assistant.shots.dir'), '/\\').DIRECTORY_SEPARATOR.$shot->file.'.png';
    }

    /** 一个页面只留最近的几张 */
    private function prune(int $pageId): void
    {
        $keep = max(1, (int) config('assistant.shots.keep'));
        $old = AssistShot::query()->where('page_id', $pageId)->orderByDesc('id')->skip($keep)->take(100)->get();
        foreach ($old as $shot) {
            @unlink(self::path($shot));
            $shot->delete();
        }
    }

    /** 删掉一个页面的全部截图（清空对话、删页面时） */
    public static function purge(int $pageId): void
    {
        foreach (AssistShot::query()->where('page_id', $pageId)->get() as $shot) {
            @unlink(self::path($shot));
            $shot->delete();
        }
    }

    /**
     * 按字段类型造假数据。
     *
     * @param  array<string, mixed>  $source  resolved 里的一个数据源
     * @return list<array<string, mixed>>
     */
    public static function fakeRows(array $source, int $count): array
    {
        $rows = [];
        $base = strtotime('2026-01-15 09:00:00');
        for ($i = 1; $i <= $count; $i++) {
            $row = [];
            if (($source['kind'] ?? '') === 'form') {
                $row['_id'] = sprintf('sample%018d', $i);
                $row['_created_at'] = date('Y-m-d H:i:s', $base - $i * 86400);
                $row['_updated_at'] = date('Y-m-d H:i:s', $base - $i * 43200);
            }
            foreach (($source['fields'] ?? []) as $f) {
                $label = (string) ($f['label'] ?? $f['name']);
                $row[$f['name']] = match ($f['kind'] ?? FieldKinds::TEXT) {
                    FieldKinds::NUMBER => ($i * 37 + mb_strlen($label) * 11) % 97 + 1,
                    FieldKinds::DATE => date('Y-m-d H:i:s', $base - ($i * 53 + mb_strlen($label)) * 3600),
                    FieldKinds::MEMBER => ['id' => $i % 4 + 1, 'name' => '示例成员'.($i % 4 + 1)],
                    FieldKinds::DEPARTMENT => ['id' => $i % 3 + 1, 'name' => '示例部门'.($i % 3 + 1)],
                    FieldKinds::FILE => [],
                    default => mb_substr($label, 0, 8).'示例'.($i % 5 + 1),
                };
            }
            $rows[] = $row;
        }

        return $rows;
    }
}
