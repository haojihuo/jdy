<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\MessagePort;

/**
 * 消息推送（crontab 企业消息，M3 §3.5，E2）。
 *
 * 原始规则照前端「消息推送设置」对话框的字段（study/14 §4.11），拼错的键（imageUr1、clickAetionWrl、specifial）原样保留。
 * 两处不能用 $ref 的（04 §1.2）：
 *  - sendtype = "<系统> / <表单>::__meta=<urlencoded JSON>"：包里存解码后的 {label, meta}，meta 里的引用照常换；安装时重新拼串；
 *  - sendmanids（三种现网格式，见 splitSendmen）：拆成 {format, members, dept_ids, fields}，成员按角色占位，部门按部门口径，表单成员字段（f:）不动。
 * 新建的规则默认停用（crontab 行为）；原来启用的装好后启用，审核沙箱里只建不启用（M3 §8.2：消息只记录不发送）。
 */
final class Message implements Adapter
{
    private const DROP = ['id', 'cid', 'company_id', 'created_at', 'updated_at', 'create_time', 'update_time', 'creator', 'createuser', 'status', 'lastsendtime', 'nextsendtime', 'jobid', 'job_id'];

    public function __construct(private readonly MessagePort $port) {}

    public function type(): string
    {
        return 'message';
    }

    public function phase(): string
    {
        return 'post';
    }

    public function batch(): int
    {
        return 1;
    }

    public function prepare(ExportContext $ctx): void
    {
        if (! in_array($ctx->kind(), ['system', 'template.form'], true)) {
            return;
        }
        foreach ($ctx->systemIds as $sys) {
            foreach ($this->port->listMessages($sys) as $m) {
                $col = (int) ($m['projectid'] ?? 0);
                if ((int) ($m['systemid'] ?? 0) !== $sys || ! $ctx->hasColumn($col)) {
                    continue;
                }
                $id = (int) ($m['id'] ?? 0);
                $ctx->scope->keys->assign('msg:'.$id, 'msg', (string) ($m['title'] ?? 'msg'.$id));
                $ctx->raw['message'][$id] = $m;
            }
        }
    }

    public function export(ExportContext $ctx): void
    {
        foreach ($ctx->raw['message'] ?? [] as $id => $m) {
            $biz = (string) $ctx->scope->keys->known('msg:'.$id);
            $enabled = in_array((string) ($m['status'] ?? ''), ['启用', '1', 'enabled', 'true'], true) || ($m['status'] ?? null) === true || ($m['status'] ?? null) === 1;
            $data = array_diff_key($m, array_flip(self::DROP));
            $data['sendtype'] = self::decodeSendtype((string) ($m['sendtype'] ?? ''));
            $data['sendmanids'] = self::splitSendmen((string) ($m['sendmanids'] ?? ''));
            $data['enabled'] = $enabled;
            $ctx->package->put($biz, 'message', (string) ($m['title'] ?? $biz), 'col:'.substr((string) $ctx->scope->keys->known('col:'.(int) $m['projectid']), 4), $ctx->refs->toPortable($data, $ctx->scope, $biz, true));
        }
    }

    /** @return array{label: string, meta: mixed} */
    public static function decodeSendtype(string $s): array
    {
        $pos = strpos($s, '::__meta=');
        if ($pos === false) {
            return ['label' => $s, 'meta' => null];
        }
        $meta = json_decode(urldecode(substr($s, $pos + 9)), true);

        return ['label' => substr($s, 0, $pos), 'meta' => is_array($meta) ? $meta : null];
    }

    public static function encodeSendtype(array $s): string
    {
        if (($s['meta'] ?? null) === null) {
            return (string) ($s['label'] ?? '');
        }

        return (string) $s['label'].'::__meta='.rawurlencode((string) json_encode($s['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * sendmanids 三种现网格式（MG 交接单 §6 核对）：
     *   plain   "11,12"                    「指定人员」：纯成员号
     *   grouped "m:11,12;d:3;f:x"          分号分组，组内前缀对后面不带前缀的项都生效
     *   kit     "m:11,m:12,d:3,f:x"        每项带前缀（crontab list 加 sendmanids_format=kit 时返回这种）
     * 拆成 {format, members, dept_ids, fields}：members 走成员 → 角色占位；dept_ids 走 PortableRefs::DEPT_KEYS
     * （与其他部门引用同一口径：上架包清空并报 DEPARTMENT_CLEARED，mirror 原样保留）；fields 是 "f:x" 等其余项，原样保留。
     *
     * @return array{format: string, members: list<int>, dept_ids: list<int>, fields: list<string>}
     */
    public static function splitSendmen(string $s): array
    {
        $members = [];
        $depts = [];
        $fields = [];
        $s = trim($s);
        $format = str_contains($s, ';') ? 'grouped' : (preg_match('/^[\d,\s]*$/', $s) ? 'plain' : 'kit');
        foreach (explode(';', $s) as $group) {
            $prefix = null;
            foreach (array_filter(array_map('trim', explode(',', $group)), static fn ($x) => $x !== '') as $x) {
                if (preg_match('/^([A-Za-z]+):(.*)$/', $x, $m)) {
                    $prefix = strtolower($m[1]);
                    $val = trim($m[2]);
                } else {
                    $val = $x;
                }
                $p = $prefix ?? (ctype_digit($val) ? 'm' : 'f');
                if ($p === 'm' && ctype_digit($val)) {
                    $members[] = (int) $val;
                } elseif ($p === 'd' && ctype_digit($val)) {
                    $depts[] = (int) $val;
                } elseif ($val !== '') {
                    $fields[] = $p.':'.$val;
                }
            }
        }

        return ['format' => $format, 'members' => $members, 'dept_ids' => $depts, 'fields' => $fields];
    }

    /** 按原格式拼回（plain 只能表达成员；有部门或字段时退到 kit 格式） */
    public static function joinSendmen(array $s): string
    {
        $members = array_map(static fn ($id) => (string) (is_array($id) ? $id['id'] : $id), (array) ($s['members'] ?? []));
        $depts = array_map(static fn ($id) => (string) (is_array($id) ? $id['id'] : $id), (array) ($s['dept_ids'] ?? []));
        $fields = array_map('strval', (array) ($s['fields'] ?? []));
        $format = (string) ($s['format'] ?? 'kit');
        if ($format === 'plain' && $depts === [] && $fields === []) {
            return implode(',', $members);
        }
        if ($format === 'grouped') {
            $groups = [];
            if ($members !== []) {
                $groups[] = 'm:'.implode(',', $members);
            }
            if ($depts !== []) {
                $groups[] = 'd:'.implode(',', $depts);
            }
            $byPrefix = [];
            foreach ($fields as $f) {
                [$p, $v] = array_pad(explode(':', $f, 2), 2, '');
                $byPrefix[$p][] = $v;
            }
            foreach ($byPrefix as $p => $vs) {
                $groups[] = $p.':'.implode(',', $vs);
            }

            return implode(';', $groups);
        }
        $out = [];
        foreach ($members as $id) {
            $out[] = 'm:'.$id;
        }
        foreach ($depts as $id) {
            $out[] = 'd:'.$id;
        }

        return implode(',', array_merge($out, $fields));
    }

    public function install(InstallContext $ctx): void
    {
        foreach ($ctx->package->ofType('message') as $biz => $o) {
            try {
                $d = $ctx->decode($o['data'], $biz);
                $enabled = (bool) ($d['enabled'] ?? false);
                unset($d['enabled']);
                $d['sendtype'] = self::encodeSendtype((array) $d['sendtype']);
                $d['sendmanids'] = self::joinSendmen((array) $d['sendmanids']);
                $id = $this->port->addMessage($d);
                $ctx->installed[$biz] = 'msg:'.$id;
                $ctx->record(['adapter' => $this->type(), 'op' => 'message_added', 'id' => $id, 'name' => (string) $o['name']], '新建消息推送「'.$o['name'].'」');
                if ($enabled && ! $ctx->sandbox()) {
                    $this->port->setEnabled($id, true);
                }
            } catch (\Throwable $e) {
                $ctx->fail('messages', $biz, $e);
            }
        }
    }

    public function undo(array $entry): ?string
    {
        if (($entry['op'] ?? '') === 'message_added') {
            $this->port->deleteMessage((int) $entry['id']);

            return '删除消息推送「'.($entry['name'] ?? $entry['id']).'」';
        }

        return null;
    }
}
