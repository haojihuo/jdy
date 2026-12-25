<?php

namespace App\Jdy2Weixin;

use App\Domain\Weixin\WeixinConfigService;
use App\Domain\Weixin\WeixinDomainVerifyService;
use App\Domain\Weixin\WeixinOpsLogger;
use App\Models\Company;
use App\Models\CompanyWeixinDomainVerify;
use App\Support\Jdy2\WeixinHttp;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * jdy2 overlay 新增文件（契约 product/31）：公众号绑定向导。
 *
 * 几条贯穿全文件的规矩：
 *  - 有没有做完，一律由 state() 现算：库里记的指纹和现在的 AppID + 密钥对不上，凭据 / 域名 / 菜单 / 登录全部当没做过。
 *    所以从「高级设置」或企业资料接口改了密钥，自动登录立刻停，不用谁来通知。
 *  - 写操作：先拿企业锁（同一企业一次只做一件），再按 version 写库（锁意外过期时的第二道）。
 *  - 和微信说话失败时只记一个错误码，已经完成的步骤不动。
 *  - 日志里只有企业号、操作人、动作和错误码；不写密钥、票据、code、openid。
 */
final class BindService
{
    private const TABLE = 'jdy2_weixin_bind';

    /** 同一个动作在这么多秒内再来一次、参数还是旧 version，当成重复点击，直接回现在的状态 */
    private const REPEAT_WINDOW = 120;

    public function __construct(
        private readonly WeixinConfigService $config,
        private readonly WeixinDomainVerifyService $domainFiles,
        private readonly WeixinApi $api,
        private readonly BindTickets $tickets,
    ) {}

    // ---------------------------------------------------------------- 读

    /** @return array<string, mixed> */
    public function state(int $companyId): array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            throw new BindException('COMPANY_NOT_FOUND', '没有找到这家企业。', '请刷新页面，或者重新登录后再试。', 404);
        }
        $row = $this->row($companyId);
        $cred = $this->cred($companyId);
        $ok = $this->alive($row, $cred);
        $steps = [
            'account' => $row?->account_kind !== null,
            'credentials' => $ok,
            'domain' => $ok && $row->domain_ok_at !== null,
            'menu' => $ok && $row->menu_mode !== null,
            'login' => $ok && $row->login_verified_at !== null,
        ];
        $todo = array_search(false, array_values($steps), true);
        $site = $this->site();

        return [
            'company_id' => $companyId,
            'company_name' => is_string($company->name) ? $company->name : null,
            'h5_url' => $site.'/m/?cid='.$companyId,
            'server_ips' => array_values((array) config('jdy2_weixin.egress_ips', [])),
            'auth_domain' => (string) parse_url($site, PHP_URL_HOST),
            'account_kind' => $row?->account_kind,
            'appid' => $cred['appid'] !== '' ? $cred['appid'] : null,
            'appsecret_set' => $cred['secret'] !== '',
            'step' => $todo === false ? 'done' : $todo + 1,
            'steps' => $steps,
            'menu_mode' => $ok ? $row->menu_mode : null,
            'menu_published_at' => $ok ? $this->iso($row->menu_published_at) : null,
            'has_menu_backup' => $this->backup($row, $cred) !== null,
            'login_enabled' => $steps['login'] && (bool) $row->login_enabled,
            'version' => (int) ($row->version ?? 0),
        ];
    }

    /** 本企业现在能不能在微信里自动登录。企业不存在、被暂停、没做完、密钥换过，都是 false */
    public function loginEnabled(int $companyId): bool
    {
        if ($companyId <= 0 || Company::query()->whereKey($companyId)->value('status') !== Company::STATUS_ACTIVE) {
            return false;
        }
        $row = $this->row($companyId);

        return $row !== null && (bool) $row->login_enabled && $row->login_verified_at !== null && $this->alive($row, $this->cred($companyId));
    }

    /**
     * users-service 放行公众号登录三个接口之前来问（内部接口）。
     *
     * @return array{login_enabled: bool, ticket_ok: bool, site: string}
     */
    public function gate(int $companyId, string $ticket): array
    {
        $ticketOk = false;
        if ($ticket !== '') {
            $t = $this->tickets->open($ticket);
            $ticketOk = $t !== null && (int) $t['company_id'] === $companyId && $this->fp($this->cred($companyId)) === $t['fp'];
        }

        return ['login_enabled' => $this->loginEnabled($companyId), 'ticket_ok' => $ticketOk, 'site' => $this->site()];
    }

    /** @return array<string, mixed> */
    public function menu(int $companyId): array
    {
        $cred = $this->ready($companyId, $this->row($companyId));
        $preview = MenuTools::defaults($this->site(), $companyId);
        try {
            $raw = $this->api->currentMenu($cred);
        } catch (BindException $e) {
            $this->noteError($companyId, $e->errorCode);

            return ['current' => null, 'preview' => $preview, 'readable' => false, 'is_ours' => false, 'error' => $e->body()];
        }

        return [
            'current' => $raw === null ? null : MenuTools::display($raw),
            'preview' => $preview,
            'readable' => true,
            'is_ours' => $raw !== null && MenuTools::isOurs($raw, $companyId),
        ];
    }

    // ---------------------------------------------------------------- 写

    /** @return array<string, mixed> */
    public function setAccount(int $companyId, int $userId, string $kind): array
    {
        if (! in_array($kind, ['service', 'subscription', 'unsure'], true)) {
            throw new BindException('KIND_REQUIRED', '还没有选公众号类型。', '选一个再点「下一步」；不清楚就选「不确定」。');
        }

        return $this->locked($companyId, function () use ($companyId, $userId, $kind): array {
            $row = $this->row($companyId);
            if ($row?->account_kind !== $kind) {
                $this->save($companyId, $row, ['account_kind' => $kind], $userId);
            }

            return $this->state($companyId);
        });
    }

    /** @return array<string, mixed> */
    public function setCredentials(int $companyId, int $userId, string $appid, string $secret, ?int $version): array
    {
        // 从网页上复制时常常带上空格、换行
        $appid = (string) preg_replace('/\s+/u', '', $appid);
        $secret = (string) preg_replace('/\s+/u', '', $secret);
        if (preg_match('/^wx[0-9a-zA-Z]{16}$/', $appid) !== 1) {
            throw new BindException('APPID_FORMAT', 'AppID 的样子不对：它以 wx 开头，一共 18 位。', '回到微信开发者平台的「基础信息」，点 AppID 右边的复制图标，粘贴到第 2 步，再点「重新检查」。');
        }
        if ($secret !== '' && preg_match('/^[0-9a-zA-Z]{32}$/', $secret) !== 1) {
            throw new BindException('APPSECRET_FORMAT', 'AppSecret 的样子不对：它是 32 位的字母和数字。', '把 AppSecret 完整地重新复制一次，粘贴到第 2 步，再点「重新检查」。');
        }

        return $this->locked($companyId, function () use ($companyId, $userId, $appid, $secret, $version): array {
            $row = $this->row($companyId);
            $now = $this->cred($companyId);
            if ($secret === '') {
                if ($now['secret'] === '' || $now['appid'] !== $appid) {
                    throw new BindException('APPSECRET_REQUIRED', '还没有填 AppSecret。', $now['secret'] === ''
                        ? '从微信开发者平台的「基础信息」拿到 AppSecret，粘贴到第 2 步，再点「重新检查」。'
                        : '换了 AppID，AppSecret 也要换成那个公众号的。粘贴后再点「重新检查」。');
                }
                $secret = $now['secret'];
            }
            $fp = TokenStore::fingerprint($appid, $secret);
            if ($this->isRepeat($row, $version) && $row->credentials_hash === $fp && $this->recent($row->credentials_ok_at)) {
                return $this->state($companyId);
            }
            $this->checkVersion($row, $version);

            try {
                $this->api->verify($appid, $secret);
            } catch (BindException $e) {
                $this->noteError($companyId, $e->errorCode);
                throw $e;
            }

            DB::transaction(function () use ($companyId, $userId, $appid, $secret, $fp, $row): void {
                $this->writeConfig($companyId, $appid, $secret);
                $set = ['credentials_ok_at' => now(), 'credentials_hash' => $fp, 'last_error_code' => null];
                if ($row?->credentials_hash !== $fp) {
                    // 换了公众号或密钥：后面几步要重做。旧菜单的备份留着，它自己记着是哪个公众号的
                    $set += ['domain_ok_at' => null, 'menu_mode' => null, 'menu_published_at' => null, 'login_verified_at' => null, 'login_enabled' => false];
                }
                $this->save($companyId, $row, $set, $userId);
            });
            $this->audit('credentials_saved', $companyId, $userId);

            return $this->state($companyId);
        });
    }

    /** @return array<string, mixed> */
    public function setDomainFile(int $companyId, int $userId, string $filename, string $content): array
    {
        $fetchAgain = '回到微信公众平台的「网页授权域名」窗口，重新下载这个文件，不要改名、不要打开修改，再拖进来。';
        if (preg_match(CompanyWeixinDomainVerify::FILENAME_PATTERN, $filename) !== 1) {
            throw new BindException('DOMAIN_FILE_NAME', '这个文件不对：文件名应该是「MP_verify_」开头、「.txt」结尾。浏览器重复下载时会在名字后面加 (1)，也不行。', $fetchAgain);
        }
        $size = strlen($content);
        $content = trim((string) preg_replace('/^\xEF\xBB\xBF/', '', $content));
        if ($size > 1024 || preg_match('/^[A-Za-z0-9]{1,255}$/', $content) !== 1) {
            throw new BindException('DOMAIN_FILE_CONTENT', '这个文件的内容不对，可能被改过，或者不是微信给的那个。', $fetchAgain);
        }

        return $this->locked($companyId, function () use ($companyId, $userId, $filename, $content, $fetchAgain): array {
            $this->ready($companyId, $this->row($companyId));
            try {
                $this->domainFiles->saveForCompany($companyId, $filename, $content, CompanyWeixinDomainVerify::BIZ_OAUTH);
            } catch (ValidationException) {
                // 文件名全站唯一。同一个公众号绑在两家企业上时，微信给的是同一个文件：内容一样就算放好了
                if ($this->domainFiles->findContentByFilename($filename) !== $content) {
                    throw new BindException('DOMAIN_FILE_TAKEN', '这个文件已经被另一家企业用了，而且内容和你的不一样。', $fetchAgain);
                }
            }
            if (! $this->fileReachable($filename, $content)) {
                $this->noteError($companyId, 'DOMAIN_FILE_UNREACHABLE');
                throw new BindException('DOMAIN_FILE_UNREACHABLE', '文件已经收到，但从外面还打不开它，微信现在来检查也会失败。', '不是你的问题。等一分钟，再上传一次；还是不行就联系客服。', 422, ['retryable' => true]);
            }
            $this->save($companyId, $this->row($companyId), ['domain_ok_at' => now(), 'last_error_code' => null], $userId);
            $this->audit('domain_file_saved', $companyId, $userId);

            return $this->state($companyId);
        });
    }

    /** @return array<string, mixed> */
    public function setMenu(int $companyId, int $userId, string $mode, bool $confirmed, ?int $version): array
    {
        if (! in_array($mode, ['default', 'manual'], true)) {
            throw new BindException('MENU_MODE_REQUIRED', '还没有选菜单的处理方式。', '选「发布菜单」，或者选「不动菜单，我自己加链接」。');
        }

        return $this->locked($companyId, function () use ($companyId, $userId, $mode, $confirmed, $version): array {
            $row = $this->row($companyId);
            $cred = $this->ready($companyId, $row);
            if ($this->isRepeat($row, $version) && $row->menu_mode === $mode && $this->recent($mode === 'default' ? $row->menu_published_at : $row->updated_at)) {
                return $this->state($companyId);
            }
            $this->checkVersion($row, $version);

            if ($mode === 'manual') {
                $this->save($companyId, $row, ['menu_mode' => 'manual', 'last_error_code' => null], $userId);
                $this->audit('menu_manual', $companyId, $userId);

                return $this->state($companyId);
            }

            try {
                // 读不到现有菜单 = 没法备份 = 不发布
                $raw = $this->api->currentMenu($cred);
                if ($raw !== null && ! MenuTools::isOurs($raw, $companyId)) {
                    if (! $confirmed) {
                        throw new BindException('MENU_EXISTS', '这个公众号现在已经有菜单了，发布后会替换掉它。',
                            '看一下新旧菜单的对比，勾选确认，再点「替换并发布」。旧菜单会自动备份，可以一键恢复。', 409, ['current' => MenuTools::display($raw)]);
                    }
                    $this->keepBackup($companyId, $row, $cred, $raw);
                }
                $this->api->createMenu($cred, MenuTools::defaults($this->site(), $companyId));
            } catch (BindException $e) {
                if ($e->errorCode !== 'MENU_EXISTS') {
                    $this->noteError($companyId, $e->errorCode);
                }
                throw $e;
            }
            $this->save($companyId, $row, ['menu_mode' => 'default', 'menu_published_at' => now(), 'last_error_code' => null], $userId);
            $this->audit('menu_published', $companyId, $userId);

            return $this->state($companyId);
        });
    }

    /** @return array<string, mixed> 比 state 多一个 skipped：要去微信公众平台手动加的那几项 */
    public function restoreMenu(int $companyId, int $userId): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId): array {
            $row = $this->row($companyId);
            $cred = $this->ready($companyId, $row);
            $backup = $this->backup($row, $cred);
            if ($backup === null) {
                throw new BindException('NO_MENU_BACKUP', '没有可以恢复的旧菜单。', '需要改菜单的话，打开微信公众平台，在「自定义菜单」里设置。', 409);
            }
            $menu = MenuTools::restorable((array) ($backup['first']['raw'] ?? []));
            if ($menu['buttons'] === []) {
                throw new BindException('MENU_RESTORE_MANUAL', '旧菜单里的内容微信不让系统自动恢复。', '打开微信公众平台，在「自定义菜单」里手动设置。', 422, ['skipped' => $menu['skipped']]);
            }
            try {
                $this->api->createMenu($cred, $menu['buttons'], WeixinErrors::RESTORE);
            } catch (BindException $e) {
                $this->noteError($companyId, $e->errorCode);
                throw $e;
            }
            // 恢复后菜单就不是我们管的了，等同「我自己加链接」；登录不受影响
            $this->save($companyId, $row, ['menu_mode' => 'manual', 'menu_published_at' => null, 'last_error_code' => null], $userId);
            $this->audit('menu_restored', $companyId, $userId);

            return $this->state($companyId) + ['skipped' => $menu['skipped']];
        });
    }

    /** @return array<string, mixed> */
    public function setLogin(int $companyId, int $userId, bool $enabled): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId, $enabled): array {
            $row = $this->row($companyId);
            if ($enabled && ! $this->state($companyId)['steps']['login']) {
                throw new BindException('LOGIN_NOT_VERIFIED', '还没有用微信扫码试过，不能打开自动登录。', '先完成第 5 步「扫码试一下」，成功后会自动打开。', 409);
            }
            if ($row !== null && (bool) $row->login_enabled !== $enabled) {
                $this->save($companyId, $row, ['login_enabled' => $enabled], $userId);
                $this->audit($enabled ? 'login_enabled' : 'login_disabled', $companyId, $userId);
                if (! $enabled) {
                    MemberBindGuard::revokeCompanyLogins($companyId, false); // XG：已经发出去的自动登录一起停；员工的确认记录留着，再打开照常免密
                }
            }

            return $this->state($companyId);
        });
    }

    /** 解绑：关自动登录、清掉 AppID 和密钥、向导从头来。公众号里的菜单不动；旧菜单备份留着，重新绑同一个公众号时还能恢复 */
    public function unbind(int $companyId, int $userId): array
    {
        return $this->locked($companyId, function () use ($companyId, $userId): array {
            $row = $this->row($companyId);
            $cred = $this->cred($companyId);
            DB::transaction(function () use ($companyId, $userId, $row): void {
                $this->writeConfig($companyId, null, null);
                $this->save($companyId, $row, [
                    'account_kind' => null, 'credentials_ok_at' => null, 'credentials_hash' => null, 'domain_ok_at' => null, 'menu_mode' => null,
                    'menu_published_at' => null, 'login_verified_at' => null, 'login_enabled' => false, 'last_error_code' => null,
                ], $userId);
            });
            if ($cred['appid'] !== '' && $cred['secret'] !== '') {
                Cache::forget(TokenStore::key($cred['appid'], $cred['secret']));
            }
            $this->audit('unbound', $companyId, $userId);
            MemberBindGuard::revokeCompanyLogins($companyId, true); // XG

            return $this->state($companyId) + ['message' => '已经解绑，微信自动登录已关闭。公众号里的菜单没有动，不想要的话请到微信公众平台的「自定义菜单」里删除。'];
        });
    }

    // ---------------------------------------------------------------- 第 5 步：扫码试一下

    /** @return array{ticket: string, url: string, expires_in: int} */
    public function issueTicket(int $companyId): array
    {
        $cred = $this->ready($companyId, $this->row($companyId));
        if (! $this->state($companyId)['steps']['domain']) {
            throw new BindException('STEP_REQUIRED', '还没有完成第 3 步「加网页授权域名」。', '先回到第 3 步上传文件，再来扫码。', 409, ['step' => 3]);
        }
        $t = $this->tickets->issue($companyId, (string) $this->fp($cred));

        // 网址里不带 cid：手机上如果正登录着别的企业，带了会把人家的登录退掉。票据放在 # 后面，打开页面时不会进服务器日志
        return ['ticket' => $t['id'], 'url' => $this->site().'/m/#/pages/login/wechat-test?ticket='.$t['secret'], 'expires_in' => $t['expires_in']];
    }

    /** @return array{status: string, message: string} */
    public function ticketStatus(int $companyId, string $id): array
    {
        $row = $this->tickets->status($id, $companyId);
        $out = ['status' => $row['status'], 'message' => match ($row['status']) {
            'waiting' => '请用微信扫一扫这个二维码。',
            'scanned' => '已经扫到了，请看手机。如果手机上提示「redirect_uri 参数错误」，说明第 3 步的「网页授权域名」还没有在微信公众平台点「保存」。',
            'success' => '测试成功，微信自动登录已经打开。',
            'failed' => (string) ($row['message'] ?? '没有测试成功。'),
            default => '二维码已经失效了。',
        }];
        if ($row['status'] === 'failed' || $row['status'] === 'expired') {
            $out['action'] = (string) ($row['action'] ?? '点「换一张二维码」，用微信再扫一次。');
            $out['code'] = (string) ($row['code'] ?? 'TICKET_EXPIRED');
        }

        return $out;
    }

    /** 公开接口：手机扫开页面，用票据换企业号 */
    public function ticketEntry(string $ticket): int
    {
        $t = $this->tickets->open($ticket) ?? throw self::ticketGone();
        $this->tickets->mark($t['id'], 'scanned');

        return (int) $t['company_id'];
    }

    /** 公开接口：手机授权回来。票据先作废再去问微信，同一张票据同时来几次也只有一次算数 */
    public function ticketConfirm(string $ticket, string $code): void
    {
        $t = $this->tickets->open($ticket) ?? throw self::ticketGone();
        if (! $this->tickets->claim($t['id'])) {
            throw self::ticketGone();
        }
        $companyId = (int) $t['company_id'];
        try {
            $cred = $this->cred($companyId);
            if ($this->fp($cred) !== $t['fp']) {
                throw self::changed();
            }
            $this->api->proveOAuth($cred, $code);
            $this->locked($companyId, function () use ($companyId, $t): void {
                $row = $this->row($companyId);
                // 问微信的这会儿工夫可能有人换了密钥
                if (! $this->alive($row, $this->cred($companyId)) || $row->credentials_hash !== $t['fp']) {
                    throw self::changed();
                }
                $this->save($companyId, $row, ['login_verified_at' => now(), 'login_enabled' => true, 'last_error_code' => null], null);
            });
        } catch (Throwable $e) {
            $shown = $e instanceof BindException ? $e : WeixinErrors::unreachable(WeixinErrors::TEST);
            $this->tickets->mark($t['id'], 'failed', $shown->body());
            $this->noteError($companyId, $shown->errorCode);
            if (! $e instanceof BindException) {
                Log::error('weixin.bind.test_confirm_failed', ['company_id' => $companyId, 'error' => $e::class]);
            }
            throw $shown;
        }
        $this->tickets->mark($t['id'], 'success');
        $this->audit('login_verified', $companyId, 0);
    }

    // ---------------------------------------------------------------- 内部

    private static function ticketGone(): BindException
    {
        return new BindException('TICKET_EXPIRED', '这个二维码已经失效了（用过一次，或者超过 10 分钟）。', '回到电脑点「换一张二维码」，用微信再扫一次。', 410);
    }

    private static function changed(): BindException
    {
        return new BindException('CREDENTIALS_CHANGED', '扫码期间公众号的设置被改过，这次测试不算数。', '回到电脑刷新页面，按提示重新走一遍。', 409);
    }

    private function site(): string
    {
        return rtrim((string) config('weixin.domain_verify_base_url', ''), '/');
    }

    /** @return array{appid: string, secret: string} */
    private function cred(int $companyId): array
    {
        $c = $this->config->credentialsForCompany($companyId);

        return ['appid' => (string) ($c['appid'] ?? ''), 'secret' => (string) ($c['appsecret'] ?? '')];
    }

    /** @param array{appid: string, secret: string} $cred */
    private function fp(array $cred): ?string
    {
        return $cred['appid'] === '' || $cred['secret'] === '' ? null : TokenStore::fingerprint($cred['appid'], $cred['secret']);
    }

    /** 库里记的进度是不是属于现在这组 AppID + 密钥 */
    private function alive(?stdClass $row, array $cred): bool
    {
        $fp = $this->fp($cred);

        return $row !== null && $fp !== null && $row->credentials_ok_at !== null && is_string($row->credentials_hash) && hash_equals($row->credentials_hash, $fp);
    }

    /** @return array{appid: string, secret: string} 第 2 步没做完就不让往后走 */
    private function ready(int $companyId, ?stdClass $row): array
    {
        $cred = $this->cred($companyId);
        if (! $this->alive($row, $cred)) {
            throw new BindException('STEP_REQUIRED', '还没有完成第 2 步「填开发者信息」，或者公众号信息刚刚被改过。', '先回到第 2 步，点「检查」，通过后再继续。', 409, ['step' => 2]);
        }

        return $cred;
    }

    private function row(int $companyId): ?stdClass
    {
        return DB::table(self::TABLE)->where('company_id', $companyId)->first();
    }

    /** @param array<string, mixed> $set */
    private function save(int $companyId, ?stdClass $row, array $set, ?int $userId): void
    {
        if ($row === null) {
            // 唯一键兜底：两个请求同时建，只有一行
            DB::table(self::TABLE)->insertOrIgnore(['company_id' => $companyId, 'version' => 0, 'login_enabled' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
        $from = (int) ($row->version ?? 0);
        if ($userId !== null) {
            $set['updated_by'] = $userId;
        }
        $n = DB::table(self::TABLE)->where('company_id', $companyId)->where('version', $from)->update($set + ['version' => $from + 1, 'updated_at' => now()]);
        if ($n !== 1) {
            throw self::conflict();
        }
    }

    /** 只记错误码，不动进度、不动 version */
    private function noteError(int $companyId, string $code): void
    {
        DB::table(self::TABLE)->where('company_id', $companyId)->update(['last_error_code' => $code]);
        Log::info('weixin.bind.refused', WeixinOpsLogger::context($companyId, ['reason' => $code]));
    }

    private function checkVersion(?stdClass $row, ?int $version): void
    {
        if ($version === null || $version !== (int) ($row->version ?? 0)) {
            throw self::conflict();
        }
    }

    private static function conflict(): BindException
    {
        return new BindException('VERSION_CONFLICT', '刚才有别的人或别的页面也改了这里的设置。', '刷新页面，看一下最新的设置，再继续。', 409);
    }

    /** 带着上一个 version 又来了一次 */
    private function isRepeat(?stdClass $row, ?int $version): bool
    {
        return $row !== null && $version !== null && $version + 1 === (int) $row->version;
    }

    private function recent(mixed $at): bool
    {
        return is_string($at) && abs(now()->getTimestamp() - \Illuminate\Support\Carbon::parse($at)->getTimestamp()) <= self::REPEAT_WINDOW;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $fn
     * @return T
     */
    private function locked(int $companyId, Closure $fn): mixed
    {
        try {
            return Cache::lock('jdy2:wxbind:company:'.$companyId, 60)->block((int) config('jdy2_weixin.lock_wait', 5), $fn);
        } catch (LockTimeoutException) {
            throw new BindException('BIND_BUSY', '上一次操作还没有做完。', '等几秒钟，刷新页面看结果。', 409, ['retryable' => true]);
        }
    }

    private function writeConfig(int $companyId, ?string $appid, ?string $secret): void
    {
        $this->config->updateForCompany($companyId, ['appid' => $appid, 'appsecret' => $secret]);
    }

    /** @return array<string, mixed>|null 只认同一个公众号的备份：换了公众号，旧的那份不能发到新号上 */
    private function backup(?stdClass $row, array $cred): ?array
    {
        $b = is_string($row?->menu_backup) ? json_decode($row->menu_backup, true) : null;

        return is_array($b) && $cred['appid'] !== '' && ($b['appid'] ?? null) === $cred['appid'] && is_array($b['first']['raw'] ?? null) ? $b : null;
    }

    /**
     * 发布前把现有菜单存库。first 是最早那份，存了就不再动（一键恢复用它）；之后用户自己又改过的放 last，给客服查。
     * 不动 version：这一步之后发布还可能失败，用户用原来的 version 再点一次要能继续。
     */
    private function keepBackup(int $companyId, stdClass $row, array $cred, array $raw): void
    {
        $entry = ['at' => now()->toIso8601String(), 'raw' => $raw];
        $old = $this->backup($row, $cred);
        $next = $old === null
            ? ['appid' => $cred['appid'], 'first' => $entry, 'last' => null]
            : (($old['first']['raw'] ?? null) == $raw ? $old : ['last' => $entry] + $old);
        $n = DB::table(self::TABLE)->where('company_id', $companyId)->where('version', (int) $row->version)
            ->update(['menu_backup' => json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        // 内容没变时 MySQL 报 0 行，所以按「库里现在有没有」判断，不按行数
        if ($n === 0 && $this->backup($this->row($companyId), $cred) === null) {
            throw self::conflict();
        }
    }

    /**
     * 微信会从公网来取这个文件，所以先按公网地址取。有的机房不让服务器访问自己的公网地址（连不上，不是内容不对），
     * 这时改从网关取：能证明文件存好了、路由通，并记一条告警让运维知道没验到公网那一段。
     */
    private function fileReachable(string $filename, string $content): bool
    {
        $timeout = (int) config('jdy2_weixin.self_check_timeout', 5);
        $r = WeixinHttp::timeout($timeout)->withOptions(['allow_redirects' => false])->get($this->domainFiles->buildPublicUrl($filename));
        if ($r->status() !== 504) {
            return $r->successful() && trim($r->body()) === $content;
        }
        $gateway = rtrim((string) config('services.platform.url', ''), '/');
        if ($gateway === '') {
            return false;
        }
        Log::warning('weixin.bind.self_check_public_unreachable', ['site' => $this->site()]);
        $r = WeixinHttp::timeout($timeout)->withOptions(['allow_redirects' => false])->get($gateway.'/api/v1/weixin/domain-verify/file/'.$filename);

        return $r->successful() && trim($r->body()) === $content;
    }

    private function audit(string $action, int $companyId, int $userId): void
    {
        WeixinOpsLogger::info('weixin.bind.'.$action, $companyId, ['operator_user_id' => $userId]);
    }

    private function iso(mixed $at): ?string
    {
        return is_string($at) && $at !== '' ? \Illuminate\Support\Carbon::parse($at)->toIso8601String() : null;
    }
}
