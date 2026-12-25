<?php

namespace Jdy2\TenantKit\Merge;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Support\Ids;

/**
 * 把「沙箱提交包」合并进生产（P5 §3.4 / §3.5；BlueprintImporter「新建」+ BlueprintSyncer「按 id 改」的合体）：
 *
 *   新增对象 = 安装：建系统 / 栏目（client_node_id = dlg{委托}:{沙箱栏目 id}，上游幂等键）/ 定义 / 审批 / 打印 / 页面，id 记进 id_map；
 *   修改对象 = 按 id 合并：系统改名、栏目改名移动、表单再存一版、审批开新版本写入并启用、打印原地改、页面另存并钉住；
 *   删除字段 = 默认改隐藏（visible=false，数据保留），审核人可逐个改为彻底移除；
 *   删除栏目 = 无数据才软删，有数据保留并报告（不替企业改发布范围）；
 *   冲突对象 = 必须先在 options.conflict_resolutions 里选 overwrite / skip，否则整单拒绝。
 *
 * 每个成功的写操作都往 journal 记一条带「旧值」的补偿记录，Rollbacker 逆序执行即回到发布前（只回配置不回数据）。
 * 关键步骤（系统 / 栏目 / 表单定义）失败即停，返回 status=failed，由调用方立即按 journal 回滚；
 * 非关键步骤（审批 / 打印 / 页面）失败记错继续，status=partial。
 *
 * 写生产只经 ProductionWriter（各服务接口），本类不碰任何数据库连接。
 */
final class MergeApplier
{
    private RefRegistry $refs;

    private DiffBuilder $differ;

    /** @var array<string, int> 逻辑键 → 生产 id（新建对象） */
    private array $idMap = [];

    /** @var list<array<string, mixed>> */
    private array $journal = [];

    /** @var list<string> */
    private array $changes = [];

    /** @var list<string> */
    private array $skipped = [];

    /** @var list<array<string, mixed>> */
    private array $errors = [];

    private ?LogicalPackage $target = null;

    private ?LogicalPackage $base = null;

    private ?ProductionWriter $writer = null;

    /** @var callable|null fn(string $msg, string $op, array $journalEntry): void 进度日志 + 补偿记录 */
    private $log = null;

    public function __construct()
    {
        $this->refs = new RefRegistry();
        $this->differ = new DiffBuilder();
    }

    /**
     * @param  array<string, mixed>  $options  {tag, hidden_fields_mode: hide|remove, field_overrides: {fieldKey: hide|remove},
     *                                         conflict_resolutions: {key: overwrite|skip}, gray_release: bool, reviewer_iam_user_ids: int[],
     *                                         data_counts: {colId: n}, gray_audience: reviewers|super_admins,
     *                                         access_members: {appId: iamUserId[]}（W1：给了就按系统访问成员过滤灰度对象，见 grayPlan）}
     * @return array{status: string, changes: list<string>, skipped: list<string>, errors: list<array<string, mixed>>, id_map: array<string, int>, journal: list<array<string, mixed>>}
     */
    public function apply(LogicalPackage $base, LogicalPackage $target, LogicalPackage $prodNow, ProductionWriter $writer, array $options = [], ?callable $log = null): array
    {
        $this->base = $base;
        $this->target = $target;
        $this->writer = $writer;
        $this->log = $log;
        $this->idMap = [];
        $this->journal = [];
        $this->changes = [];
        $this->skipped = [];
        $this->errors = [];

        $diff = $this->differ->build($base, $target);
        $conflicts = (new ConflictDetector())->detect($base, $prodNow, $diff);
        $resolutions = (array) ($options['conflict_resolutions'] ?? []);
        $skip = [];
        foreach ($conflicts as $c) {
            $r = $resolutions[$c['key']] ?? null;
            if ($r === 'skip') {
                $skip[$c['key']] = true;
                $this->skipped[] = '冲突对象「'.$c['name'].'」按企业选择本次不发布';
            } elseif ($r !== 'overwrite') {
                return $this->result('rejected', [['step' => 'precheck', 'object_key' => $c['key'], 'message' => '冲突未处理：'.$c['reason']]]);
            }
        }

        $items = [];
        foreach ($diff['items'] as $i) {
            // 父栏目跳过且在生产里已不存在时，子对象也没处落；父栏目只是改名冲突则子对象照常发布
            $parent = (string) $i['parent'];
            if (! isset($skip[$i['key']]) && ! (isset($skip[$parent]) && ! $prodNow->has($parent))) {
                $items[$i['key']] = $i;
            }
        }

        try {
            $this->systems($items);
            $this->columns($items, $options);
            $this->forms($items, $prodNow, $options);
        } catch (WriteFailure $e) {
            return $this->result('failed', [$e->toArray()]);
        }

        $this->nonCritical(fn () => $this->flows($items));
        $this->nonCritical(fn () => $this->prints($items, $prodNow));
        $this->nonCritical(fn () => $this->pages($items, $options));
        foreach ($items as $i) {
            if ($i['type'] === 'publish_scope' && $i['op'] !== 'added') {
                $this->skipped[] = '栏目「'.$this->nameOf((string) $i['parent']).'」的发布配置改动未合并（企业自己的权限配置，请在系统设置里调整）';
            }
        }

        return $this->result($this->errors === [] ? 'succeeded' : 'partial', []);
    }

    // ---------------------------------------------------------------- 系统

    private function systems(array $items): void
    {
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'system') {
                continue;
            }
            $o = $this->target->get($key);
            if ($i['op'] === 'added') {
                $id = $this->writer->createApp((string) $o['data']['name']);
                $this->idMap[$key] = $id;
                $this->record(['op' => 'app_created', 'app' => $id, 'key' => $key], '新建系统「'.$o['data']['name'].'」');
            } elseif ($i['op'] === 'modified') {
                $old = $this->base->get($key);
                $app = Ids::of($key);
                if ($old['data']['name'] !== $o['data']['name']) {
                    $this->writer->renameApp($app, (string) $o['data']['name']);
                    $this->record(['op' => 'app_renamed', 'app' => $app, 'old' => $old['data']['name']], '系统改名为「'.$o['data']['name'].'」');
                }
                if (($old['data']['icon'] ?? null) !== ($o['data']['icon'] ?? null)) {
                    $this->skipped[] = '系统图标变更未合并（上游没有改图标的服务接口），请企业在系统设置里手工改';
                }
            } elseif ($i['op'] === 'removed') {
                $this->skipped[] = '不通过委托删除系统「'.$i['name'].'」';
            }
        }
    }

    // ---------------------------------------------------------------- 栏目

    private function columns(array $items, array $options): void
    {
        $tag = (string) ($options['tag'] ?? 'dlg');
        $added = array_filter($items, static fn ($i) => $i['type'] === 'column' && $i['op'] === 'added');
        // 父在子前；同层按原系统的菜单顺序建（新栏目按建的先后排）。老包没带顺序的仍按键
        $rank = (array) ($this->target->meta['column_sort'] ?? []);
        uasort($added, fn ($a, $b) => [$this->depth((string) $a['key'], $this->target), $rank[$a['key']] ?? 0] <=> [$this->depth((string) $b['key'], $this->target), $rank[$b['key']] ?? 0]);
        foreach ($added as $key => $i) {
            $o = $this->target->get($key);
            $app = $this->appIdFor((string) $o['system']);
            $parent = $o['parent'] !== null && str_starts_with((string) $o['parent'], 'col:') ? $this->resolve((string) $o['parent']) : null;
            $id = $this->writer->createColumn($app, (string) $o['data']['node_type'], (string) $o['data']['name'], $parent, $tag.':'.Ids::of($key));
            // 建栏目的接口遇到同编号会把老栏目还回来。还回来的是动手前就有的、或这次已经用掉的：当场停下，不写内容、不记补偿（记了撤回时会把它删掉）
            if ($this->base->has('col:'.$id) || in_array($id, array_filter($this->idMap, static fn ($k) => str_starts_with((string) $k, 'col:'), ARRAY_FILTER_USE_KEY), true)) {
                throw new WriteFailure('columns', (string) $key, '新栏目「'.$o['data']['name'].'」没有建成，系统给回的是已有的栏目，已停下，没有动它');
            }
            $this->idMap[$key] = $id;
            $this->record(['op' => 'column_created', 'app' => $app, 'col' => $id, 'key' => $key], '新增栏目「'.$o['data']['name'].'」');
        }
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'column' || $i['op'] !== 'modified') {
                continue;
            }
            $o = $this->target->get($key);
            $old = $this->base->get($key);
            $app = $this->appIdFor((string) $o['system']);
            $col = Ids::of($key);
            if ($old['data']['name'] !== $o['data']['name']) {
                $this->writer->renameColumn($app, $col, (string) $o['data']['name']);
                $this->record(['op' => 'column_renamed', 'app' => $app, 'col' => $col, 'old' => $old['data']['name']], '栏目「'.$old['data']['name'].'」改名为「'.$o['data']['name'].'」');
            }
            if ($old['parent'] !== $o['parent']) {
                $newParent = str_starts_with((string) $o['parent'], 'col:') ? $this->resolve((string) $o['parent']) : null;
                $oldParent = str_starts_with((string) $old['parent'], 'col:') ? Ids::of((string) $old['parent']) : null;
                $this->writer->moveColumn($app, $col, $newParent);
                $this->record(['op' => 'column_moved', 'app' => $app, 'col' => $col, 'old_parent' => $oldParent], '移动栏目「'.$o['data']['name'].'」');
            }
            if ($old['data']['node_type'] !== $o['data']['node_type']) {
                $this->skipped[] = '栏目「'.$o['data']['name'].'」的类型变更未合并（上游不支持改栏目类型）';
            }
        }
        $removed = array_filter($items, static fn ($i) => $i['type'] === 'column' && $i['op'] === 'removed');
        // 子先于父
        uasort($removed, fn ($a, $b) => $this->depth((string) $b['key'], $this->base) <=> $this->depth((string) $a['key'], $this->base));
        $counts = (array) ($options['data_counts'] ?? []);
        foreach ($removed as $key => $i) {
            $o = $this->base->get($key);
            $app = Ids::of((string) $o['system']);
            $col = Ids::of($key);
            $n = isset($counts[$col]) ? (int) $counts[$col] : $this->writer->countColumnData($app, $col);
            if ($n > 0) {
                $this->skipped[] = '栏目「'.$o['data']['name'].'」已有 '.$n.' 条数据，未删除（保留数据；如需下线请企业在发布范围里移除）';

                continue;
            }
            $this->writer->deleteColumn($app, $col);
            $this->record(['op' => 'column_deleted', 'app' => $app, 'col' => $col], '删除栏目「'.$o['data']['name'].'」（软删，可恢复）');
        }
    }

    // ---------------------------------------------------------------- 表单

    private function forms(array $items, LogicalPackage $prodNow, array $options): void
    {
        $mode = ($options['hidden_fields_mode'] ?? 'hide') === 'remove' ? 'remove' : 'hide';
        $overrides = (array) ($options['field_overrides'] ?? []);
        // 先把所有旧值算好：旧内容里的 form: 引用要解析成「发布前」的最新定义 id，一旦开始另存就变了
        $oldSchemas = [];
        foreach ($items as $key => $i) {
            if ($i['type'] === 'form' && $prodNow->get($key) !== null) {
                $oldSchemas[$key] = $this->schemaOf($prodNow->get($key)['data']);
            }
        }
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'form' || ! in_array($i['op'], ['added', 'modified'], true)) {
                continue;
            }
            $o = $this->target->get($key);
            $colKey = (string) $o['parent'];
            $app = $this->appIdFor((string) $o['system']);
            $col = $this->resolve($colKey);
            if ($col === null) {
                throw new WriteFailure('definitions', $key, '找不到表单所在栏目的生产 id');
            }
            $data = $o['data'];
            $hidden = [];
            $old = $this->base->get($key);
            if ($old !== null) {
                $now = $this->differ->fieldsByCode($data['fieldSchema']);
                foreach ($this->differ->fieldsByCode($old['data']['fieldSchema']) as $code => $f) {
                    if (isset($now[$code])) {
                        continue;
                    }
                    $fk = 'field:'.Ids::of($key).'/'.$code;
                    $how = $overrides[$fk] ?? $mode;
                    if ($how === 'hide') {
                        // 删除字段改为隐藏：保留定义与 code，数据仍可读；放在最后，不占原布局位置
                        $f['visible'] = false;
                        $data['fieldSchema'][] = $f;
                        $hidden[] = (string) ($f['label'] ?? $code);
                    }
                }
                // 发号水位线只增不减（study/07 §2），防止新字段 code 撞上已删字段的历史数据
                $seq = max((int) ($data['formSchema']['fieldCodeSeq'] ?? 0), (int) ($old['data']['formSchema']['fieldCodeSeq'] ?? 0), (int) ($prodNow->get($key)['data']['formSchema']['fieldCodeSeq'] ?? 0));
                $data['formSchema']['fieldCodeSeq'] = $seq;
            }
            $schema = ['formSchema' => $this->decode($data['formSchema']), 'fieldSchema' => $this->decode($data['fieldSchema'])];
            foreach ((array) ($data['extra'] ?? []) as $ek => $ev) {
                $schema[$ek] = $this->decode($ev);
            }
            $oldSchema = $oldSchemas[$key] ?? null;
            $defId = $this->writer->createDefinition($app, $col, $schema);
            // col_is_new：本次新建的栏目（回滚时随栏目软删）；已有栏目的这一版定义回滚时删掉或另存旧版（Rollbacker::undoDefinition）
            $this->record(['op' => 'definition_saved', 'app' => $app, 'col' => $col, 'def' => $defId, 'old_schema' => $oldSchema, 'col_is_new' => isset($this->idMap[$colKey])], ($i['op'] === 'added' ? '新建表单「' : '更新表单「').$o['name'].'」'.($hidden !== [] ? '（隐藏字段：'.implode('、', $hidden).'）' : ''));
            if ($i['op'] === 'added') {
                $plan = $this->grayPlan($options, $app, isset($this->idMap[(string) $o['system']]));
                if ($plan['publish']) {
                    $this->writer->publishForm($app, $col, $plan['scopes']);
                    // 回滚用：已有栏目发布前的发布范围（没有 = null → 回滚时删掉这份发布配置）
                    $oldPub = $prodNow->get('publish:'.$col)['data']['scopes'] ?? null;
                    $colIsNew = isset($this->idMap[$colKey]);
                    // XB2（RB2 P1-3）：已有栏目记下「发布写进去的范围」（能读生产就读回实际值），回滚 / 残留重试前与现状比对，
                    // 企业之后自己改过范围就不再覆盖 / 删除（Rollbacker::undoPublish）
                    $newScopes = $colIsNew ? null : ($this->writer instanceof ProductionStateReader ? $this->writer->currentPublishScopes($app, $col) : $plan['scopes']);
                    $this->record(['op' => 'form_published', 'app' => $app, 'col' => $col, 'col_is_new' => $colIsNew, 'old_scopes' => $colIsNew ? null : $oldPub, 'new_scopes' => $newScopes], '为新表单「'.$o['name'].'」写发布范围'.$plan['note']);
                } else {
                    $this->skipped[] = '新表单「'.$o['name'].'」没有发布'.$plan['note'];
                }
            }
        }
    }

    /**
     * 把逻辑包里的表单内容转回可写的 schema。旧值（生产发布前的内容）里的引用都指向已有对象，
     * resolve() 对已有对象直接取键里的 id，form: 引用解析成生产里该栏目的最新定义 id —— 必须在写入前算好，记进 journal。
     */
    private function schemaOf(array $data): array
    {
        $schema = ['formSchema' => $this->decode($data['formSchema'] ?? []), 'fieldSchema' => $this->decode($data['fieldSchema'] ?? [])];
        foreach ((array) ($data['extra'] ?? []) as $k => $v) {
            $schema[$k] = $this->decode($v);
        }

        return $schema;
    }

    // ---------------------------------------------------------------- 审批

    private function flows(array $items): void
    {
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'approval') {
                continue;
            }
            if ($i['op'] === 'removed') {
                $this->skipped[] = '「'.$this->nameOf((string) $i['parent']).'」的审批流在沙箱被移除；平台不允许删除启用中的版本，请企业手工停用';

                continue;
            }
            $this->attempt('flows', $key, function () use ($key, $i): void {
                $o = $this->target->get($key);
                $app = $this->appIdFor((string) $o['system']);
                $col = $this->resolve((string) $o['parent']);
                $flow = $this->decode($o['data']['flow']);
                $oldActive = $this->writer->activeApprovalFlowId($app, (int) $col);
                if ($oldActive !== null) {
                    $id = $this->writer->createApprovalFlowVersion($app, (int) $col);
                    $this->writer->saveApprovalFlow($app, (int) $col, $id, $flow);
                } else {
                    $id = $this->writer->createApprovalFlow($app, (int) $col, $flow);
                }
                $this->writer->enableApprovalFlow($app, $id);
                $this->record(['op' => 'flow_enabled', 'app' => $app, 'col' => $col, 'new' => $id, 'old' => $oldActive, 'col_is_new' => ! $this->base->has((string) $o['parent'])], ($i['op'] === 'added' ? '新建并启用' : '更新并启用').'「'.$this->nameOf((string) $o['parent']).'」的审批流');
            });
        }
    }

    // ---------------------------------------------------------------- 打印

    private function prints(array $items, LogicalPackage $prodNow): void
    {
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'print') {
                continue;
            }
            $this->attempt('prints', $key, function () use ($key, $i, $prodNow): void {
                if ($i['op'] === 'removed') {
                    $o = $prodNow->get($key) ?? $this->base->get($key);
                    $app = Ids::of((string) $o['system']);
                    $tpl = (int) substr($key, strrpos($key, '/') + 1);
                    $this->writer->deletePrintTemplate($app, $tpl);
                    // tpl：回滚时按原 id 恢复（UndoCapableWriter::restorePrintTemplate），不必重建出新 id
                    $this->record(['op' => 'print_deleted', 'app' => $app, 'col' => Ids::of((string) $o['parent']), 'tpl' => $tpl, 'name' => $o['data']['name'], 'body' => $this->decode($o['data']['body'])], '删除打印模板「'.$o['data']['name'].'」');

                    return;
                }
                $o = $this->target->get($key);
                $app = $this->appIdFor((string) $o['system']);
                $col = (int) $this->resolve((string) $o['parent']);
                $body = $this->decode($o['data']['body']);
                $prev = $prodNow->get($key);
                if ($i['op'] === 'modified' && $prev !== null) {
                    $tpl = (int) substr($key, strrpos($key, '/') + 1);
                    $this->writer->updatePrintTemplate($app, $tpl, (string) $o['data']['name'], $body);
                    $this->record(['op' => 'print_updated', 'app' => $app, 'tpl' => $tpl, 'old_name' => $prev['data']['name'], 'old_body' => $this->decode($prev['data']['body'])], '更新打印模板「'.$o['data']['name'].'」');
                } else {
                    $tpl = $this->writer->createPrintTemplate($app, $col, (string) $o['data']['name'], $body);
                    $this->idMap[$key] = $tpl;
                    $this->record(['op' => 'print_created', 'app' => $app, 'tpl' => $tpl], '新建打印模板「'.$o['data']['name'].'」');
                }
            });
        }
    }

    // ---------------------------------------------------------------- 看板 / 聚合页

    private function pages(array $items, array $options): void
    {
        foreach ($items as $key => $i) {
            if ($i['type'] !== 'page' || $i['op'] === 'removed') {
                continue;
            }
            $this->attempt('pages', $key, function () use ($key, $i, $options): void {
                $o = $this->target->get($key);
                $app = $this->appIdFor((string) $o['system']);
                $col = (int) $this->resolve((string) $o['parent']);
                $old = $this->writer->publishedPageDefinitionId($app, $col);
                $isNew = $i['op'] === 'added';
                $plan = $isNew ? $this->grayPlan($options, $app, isset($this->idMap[(string) $o['system']])) : ['publish' => true, 'scopes' => null, 'note' => ''];
                if (! $plan['publish']) {
                    $this->skipped[] = '新页面「'.$o['name'].'」没有发布'.$plan['note'];

                    return;
                }
                $def = $this->writer->createPageDefinition($app, $col, (string) $o['data']['kind'], $this->decode($o['data']['schema']));
                $this->writer->publishPage($app, $col, $def, $plan['scopes']);
                $this->record(['op' => 'page_published', 'app' => $app, 'col' => $col, 'new' => $def, 'old' => $old], ($isNew ? '新建' : '更新').'页面「'.$o['name'].'」'.$plan['note']);
            });
        }
    }

    // ---------------------------------------------------------------- 工具

    /**
     * 新表单 / 新页面的灰度发布范围（P5 §3.5：只给审核人；W1 G §5 ⑤：找不到审核人时调用方放超管，gray_audience = super_admins）。
     *
     * 上游 company-service 要求「自定义发布成员」必须是该系统的访问成员（sys_app_access_member，status=1），否则整次发布 422
     * —— W1 在真实服务上跑发布时发现的。调用方给了 options.access_members（{系统 id: 访问成员 iam id[]}，发布前从生产读）时按它过滤：
     *  - 过滤后还有人 → 只发布给这些人（被剔掉的人数写进说明）；
     *  - 一个都不剩、系统是本次新建的 → 按上游默认范围发布：新系统还没有访问成员，等于只有超管可见；
     *  - 一个都不剩、系统已存在 → 不发布（不落到「全体访问成员」），进 skipped 让企业自己设置后发布。
     * 没给 access_members（老调用方 / 单测）→ 不过滤，行为同 G。
     *
     * @return array{publish: bool, scopes: ?array, note: string}
     */
    private function grayPlan(array $options, int $app, bool $appIsNew): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($options['reviewer_iam_user_ids'] ?? [])), static fn (int $v) => $v > 0 && ! Ids::isPartnerMember($v)));
        if (! ($options['gray_release'] ?? true) || $ids === []) {
            return ['publish' => true, 'scopes' => null, 'note' => ''];
        }
        $who = ($options['gray_audience'] ?? 'reviewers') === 'super_admins' ? '没找到审核人，只发布给超管' : '仅审核人';
        if (! array_key_exists('access_members', $options)) {
            return ['publish' => true, 'scopes' => self::customScope($ids), 'note' => '（灰度：'.$who.'）'];
        }
        $allowed = array_map('intval', (array) (((array) $options['access_members'])[$app] ?? []));
        $eligible = array_values(array_intersect($ids, $allowed));
        if ($eligible !== []) {
            $dropped = count($ids) - count($eligible);

            return ['publish' => true, 'scopes' => self::customScope($eligible), 'note' => '（灰度：'.$who.($dropped > 0 ? '；另有 '.$dropped.' 人不是该系统的访问成员，未加入' : '').'）'];
        }
        if ($appIsNew) {
            return ['publish' => true, 'scopes' => null, 'note' => '（灰度：新系统还没有访问成员，只有超管可见）'];
        }

        return ['publish' => false, 'scopes' => null, 'note' => '：灰度对象（'.$who.'）都不是该系统的访问成员，上游不允许把发布范围给非访问成员；请企业把相关人员加入系统访问成员后自己发布'];
    }

    /** @param list<int> $ids */
    private static function customScope(array $ids): array
    {
        return [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $ids]];
    }

    private function decode(mixed $v): mixed
    {
        return $this->decodeWith($v, fn (string $ref): ?int => $this->resolve($ref));
    }

    private function decodeWith(mixed $v, callable $resolve): mixed
    {
        return $this->refs->decode($v, $resolve);
    }

    /** 逻辑键 → 生产 id：新建的查 id_map；已有的就是键里的 id；form: 解析为该栏目在生产的最新定义 */
    private function resolve(string $ref): ?int
    {
        if (isset($this->idMap[$ref])) {
            return $this->idMap[$ref];
        }
        if (str_starts_with($ref, 'form:')) {
            $colKey = 'col:'.Ids::of($ref);
            $col = $this->resolve($colKey);
            $sys = (string) ($this->target?->get($colKey)['system'] ?? $this->base?->get($colKey)['system'] ?? '');
            if ($col === null || $sys === '') {
                return null;
            }

            return $this->writer->latestDefinitionId($this->appIdFor($sys), $col);
        }
        $id = Ids::of($ref);
        if ($id <= 0) {
            return null;
        }
        // 沙箱新建（不在基线里）却还没建出来的对象：不能把沙箱 id 原样写进生产
        $known = $this->base?->has($ref) || ! $this->target?->has($ref);

        return $known ? $id : null;
    }

    private function appIdFor(string $sysKey): int
    {
        $id = $this->resolve($sysKey);
        if ($id === null) {
            throw new WriteFailure('app', $sysKey, '找不到系统的生产 id');
        }

        return $id;
    }

    private function depth(string $key, LogicalPackage $pkg): int
    {
        $d = 0;
        $p = $pkg->get($key)['parent'] ?? null;
        while (is_string($p) && str_starts_with($p, 'col:') && $d < 50) {
            $d++;
            $p = $pkg->get($p)['parent'] ?? null;
        }

        return $d;
    }

    private function nameOf(string $key): string
    {
        return (string) ($this->target?->get($key)['name'] ?? $this->base?->get($key)['name'] ?? $key);
    }

    private function record(array $entry, string $change): void
    {
        $this->journal[] = $entry;
        $this->changes[] = $change;
        if ($this->log !== null) {
            // 第三个参数是完整补偿记录：调用方应当每条都立即落库（worker 被杀时据此自动回滚）
            ($this->log)($change, (string) $entry['op'], $entry);
        }
    }

    private function attempt(string $step, string $key, callable $fn): void
    {
        try {
            $fn();
        } catch (WriteFailure $e) {
            $this->errors[] = $e->toArray();
        } catch (\Throwable $e) {
            $this->errors[] = ['step' => $step, 'object_key' => $key, 'message' => $e->getMessage(), 'http_status' => 0];
        }
    }

    private function nonCritical(callable $fn): void
    {
        $fn();
    }

    private function result(string $status, array $errors): array
    {
        return [
            'status' => $status,
            'changes' => $this->changes,
            'skipped' => $this->skipped,
            'errors' => array_merge($this->errors, $errors),
            'id_map' => $this->idMap,
            'journal' => $this->journal,
        ];
    }
}
