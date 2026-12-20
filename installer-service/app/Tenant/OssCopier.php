<?php

namespace App\Tenant;

use Illuminate\Support\Facades\DB as SqlDB;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\DocumentStore;
use Jdy2\TenantKit\Store\MongoDocumentStore;
use Jdy2\TenantKit\Store\TableNames;
use Jdy2\TenantKit\Support\OssRefs;
use Throwable;

/**
 * W1（G §5 ③）沙箱打印模板的 oss 图片：
 *
 *  克隆：沙箱库里克隆出来的打印模板引用的仍是生产企业的文件 id —— oss 按企业校验归属，沙箱里打不开；沙箱销毁后也不该引用生产文件。
 *        这里把引用到的文件逐个复制进沙箱企业（新 id），改写沙箱 Mongo 里的模板正文，映射记进 installer_oss_maps。
 *        读沙箱（基线包 / 提交包）时 TenantReader::withOssMap 把沙箱 id 换回生产 id，所以回环比对、差异、冲突检测都不受影响。
 *  发布：提交包里仍指向「沙箱企业自己的文件」的引用（伙伴在沙箱里新传的图片）复制进生产企业并改写，生产不会引用沙箱文件。
 *
 * 复制失败不挡克隆 / 发布：照实记日志，该引用保持原样（沙箱里那张图打不开；发布时会列进报告的 skipped）。
 */
class OssCopier
{
    public function __construct(private readonly OssClient $oss) {}

    /** @return array<int, int> 沙箱文件 id → 生产文件 id */
    public function sandboxToOrigin(int $sandboxCompanyId): array
    {
        $out = [];
        foreach (SqlDB::table('installer_oss_maps')->where('sandbox_company_id', $sandboxCompanyId)->get(['origin_file_id', 'sandbox_file_id']) as $r) {
            $out[(int) $r->sandbox_file_id] = (int) $r->origin_file_id;
        }

        return $out;
    }

    /**
     * 克隆后复制沙箱打印模板引用的图片并改写正文。
     *
     * @param  list<int>  $apps
     * @return array{refs: int, copied: int, failed: list<string>}
     */
    public function copyForClone(int $origin, int $sandbox, int $operator, Db $sbxDb, DocumentStore $sbxDocs, TableNames $names, array $apps, callable $log): array
    {
        $refs = 0;
        $copied = 0;
        $failed = [];
        $map = array_flip($this->sandboxToOrigin($sandbox)); // 生产 id → 沙箱 id（重试时不重复复制）
        foreach ($apps as $app) {
            $t = $names->printTemplates((int) $app);
            if (! $sbxDb->hasTable($t)) {
                continue;
            }
            $rows = $sbxDb->select('SELECT id, mongo_object_id FROM '.$sbxDb->q($t).' WHERE system_id = ? AND deleted_at IS NULL', [(int) $app]);
            $ids = array_map(static fn ($r) => (string) $r['mongo_object_id'], $rows);
            $docs = $sbxDocs instanceof MongoDocumentStore ? $sbxDocs->findRawByIds($t, $ids) : $sbxDocs->findByIds($t, $ids);
            foreach ($docs as $oid => $doc) {
                $found = OssRefs::find($doc);
                if ($found === []) {
                    continue;
                }
                $refs += count($found);
                foreach ($found as $fid) {
                    if (isset($map[$fid])) {
                        continue;
                    }
                    try {
                        $f = $this->oss->download($origin, $fid);
                        $new = $this->oss->upload($sandbox, $operator, $f['name'], $f['mime'], $f['bytes'], 'sandbox-clone');
                        SqlDB::table('installer_oss_maps')->insertOrIgnore(['sandbox_company_id' => $sandbox, 'origin_company_id' => $origin, 'origin_file_id' => $fid, 'sandbox_file_id' => $new, 'created_at' => now()]);
                        $map[$fid] = $new;
                        $copied++;
                    } catch (Throwable $e) {
                        $failed[] = '#'.$fid.'：'.$e->getMessage();
                        $log('打印模板图片 #'.$fid.' 没复制进沙箱（沙箱里这张图打不开，不影响发布）：'.$e->getMessage(), 'warning');
                    }
                }
                $rewritten = OssRefs::rewrite($doc, $map);
                if ($rewritten !== $doc) {
                    $sbxDocs->replaceOne($t, (string) $oid, $rewritten);
                }
            }
        }

        return ['refs' => $refs, 'copied' => $copied, 'failed' => $failed];
    }

    /**
     * 发布前：提交包里指向沙箱企业自己文件的引用（沙箱里新传的图）复制进生产并改写。返回新包（不改入参）。
     *
     * @return array{0: LogicalPackage, 1: list<string>, 2: int}  新包、没复制成功的说明、复制成功数
     */
    public function toProduction(LogicalPackage $target, int $sandbox, int $origin, int $operator, callable $log): array
    {
        $out = LogicalPackage::fromArray($target->toArray());
        if ($sandbox <= 0) {
            return [$out, [], 0];
        }
        $known = $this->sandboxToOrigin($sandbox);
        $map = [];
        $failed = [];
        $copied = 0;
        foreach ($out->ofType('print') as $key => $o) {
            foreach (OssRefs::find($o['data']['body'] ?? []) as $fid) {
                if (isset($map[$fid]) || isset($known[$fid]) || in_array($fid, $known, true)) {
                    continue; // 已换回生产 id 的、本来就是生产文件的
                }
                if ($this->oss->owner($sandbox, $fid) !== $sandbox) {
                    continue; // 不是沙箱企业的文件（生产原有、或读不到）：原样
                }
                try {
                    $f = $this->oss->download($sandbox, $fid);
                    $map[$fid] = $this->oss->upload($origin, $operator, $f['name'], $f['mime'], $f['bytes'], 'sandbox-publish');
                    $copied++;
                    $log('沙箱里新传的图片 #'.$fid.' 已复制进生产（#'.$map[$fid].'）', 'info');
                } catch (Throwable $e) {
                    $failed[] = '打印模板「'.$o['name'].'」里的图片 #'.$fid.' 没能复制进生产，发布后这张图打不开：'.$e->getMessage();
                }
            }
        }
        if ($map !== []) {
            foreach ($out->ofType('print') as $key => $o) {
                $out->objects[$key]['data']['body'] = OssRefs::rewrite($o['data']['body'] ?? [], $map);
            }
        }

        return [$out, $failed, $copied];
    }
}
