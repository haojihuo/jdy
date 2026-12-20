<?php

namespace App\Billing\Invoice;

use App\Billing\CompanyRegistry;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Support\Facades\DB;

/**
 * 开票（product/06 §2.6 MVP：申请 → 审核 → 人工开票上传 → 交付 → 红冲）。规则全部读平台开票配置（InvoiceSettings）。
 * 二清红线：平台是唯一开票方（开票主体 = 配置里的平台公司），不替合作伙伴开（服务商开票的市场订单行不进额度）。
 */
class InvoiceService
{
    public const LIVE = ['SUBMITTED', 'APPROVED', 'ISSUED'];

    public const STATUS_LABELS = [
        'SUBMITTED' => '待审核', 'APPROVED' => '待开票', 'ISSUED' => '已开票', 'REJECTED' => '已驳回', 'WITHDRAWN' => '已撤回', 'RED' => '已红冲',
    ];

    public function __construct(
        private readonly InvoiceSettings $settings,
        private readonly InvoiceQuota $quota,
        private readonly CompanyRegistry $companies,
        private readonly CompanyCertProbe $cert,
    ) {}

    // ------------------------------------------------------------------ 企业端：概览

    /** @return array<string, mixed> */
    public function enterpriseSummary(int $companyId): array
    {
        $s = $this->settings->get();
        $blocked = $this->blockReason($companyId, $s);

        return [
            'enabled' => (bool) $s['enabled'],
            'seller_configured' => InvoiceSettings::sellerReady($s),
            'seller' => InvoiceSettings::sellerReady($s) ? ['name' => $s['seller']['name'], 'tax_no' => $s['seller']['tax_no']] : null,
            'blocked_reason' => $blocked,
            'basis' => InvoiceSettings::basis($s),
            'basis_label' => InvoiceSettings::basis($s) === 'RECHARGE' ? '按充值开票' : '按实际消费开票',
            'allow_gift' => (bool) $s['allow_gift'],
            'types' => array_values(array_filter(array_map(fn ($code) => ! empty($s['types'][$code]) ? ['code' => $code, 'label' => InvoiceSettings::TYPES[$code]] : null, array_keys(InvoiceSettings::TYPES)))),
            'special_requires_cert' => (bool) $s['special_requires_cert'],
            'min_amount_cents' => (int) $s['min_amount_cents'],
            'apply_within_days' => (int) $s['apply_within_days'],
            'need_review' => (bool) $s['need_review'],
            'email_channel' => false,
            'email_note' => InvoiceNotifier::EMAIL_NOTE,
            'totals' => $this->quota->summary($companyId, $s),
        ];
    }

    /** 现在不能申请的原因（null = 可以） */
    public function blockReason(int $companyId, array $s): ?string
    {
        if (empty($s['enabled'])) {
            return '平台暂未开放开票';
        }
        if (! InvoiceSettings::sellerReady($s)) {
            return '平台开票信息未配置，暂时不能申请开票';
        }
        $locked = $this->quota->lockedBasis($companyId, $s);
        if ($locked !== null) {
            return '贵企业已有「'.($locked === 'RECHARGE' ? '按充值' : '按消费').'」开出或在途的发票，平台现在改为「'.(InvoiceSettings::basis($s) === 'RECHARGE' ? '按充值' : '按消费').'」开票。为避免同一笔钱开两次票，暂时不能再申请，请联系平台财务处理';
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public function sources(int $companyId): array
    {
        return $this->quota->sources($companyId, $this->settings->get());
    }

    // ------------------------------------------------------------------ 企业端：抬头

    /** @return list<array<string, mixed>> */
    public function titles(int $companyId): array
    {
        return DB::table('invoice_titles')->where('company_id', $companyId)->whereNull('deleted_at')
            ->orderByDesc('is_default')->orderByDesc('id')->get()->map(fn ($t) => $this->presentTitle($t))->all();
    }

    /** @param array<string, mixed> $in @return array<string, mixed> */
    public function saveTitle(int $companyId, ?int $id, array $in, int $userId): array
    {
        $type = (string) ($in['title_type'] ?? 'enterprise');
        if (! in_array($type, ['enterprise', 'personal'], true)) {
            throw BillingException::invalid('INVOICE_TITLE_INVALID', '抬头类型只能是企业或个人 / 非企业单位');
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 128) {
            throw BillingException::invalid('INVOICE_TITLE_INVALID', '抬头名称不能为空，也不能超过 128 个字');
        }
        $tax = strtoupper(trim((string) ($in['tax_no'] ?? '')));
        if ($type === 'enterprise' && preg_match('/^[0-9A-Z]{15}$|^[0-9A-Z]{18}$|^[0-9A-Z]{20}$/', $tax) !== 1) {
            throw BillingException::invalid('INVOICE_TITLE_INVALID', '企业抬头要填纳税人识别号（15、18 或 20 位数字和大写字母）');
        }
        if ($type === 'personal' && $tax !== '' && preg_match('/^[0-9A-Z]{15,20}$/', $tax) !== 1) {
            throw BillingException::invalid('INVOICE_TITLE_INVALID', '纳税人识别号格式不对');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if ($email !== '' && (mb_strlen($email) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw BillingException::invalid('INVOICE_TITLE_INVALID', '收票邮箱格式不对');
        }
        $row = [
            'title_type' => $type, 'name' => $name, 'tax_no' => $tax !== '' ? $tax : null,
            'address' => self::cut($in['address'] ?? null, 200), 'phone' => self::cut($in['phone'] ?? null, 40),
            'bank_name' => self::cut($in['bank_name'] ?? null, 100), 'bank_account' => self::cut($in['bank_account'] ?? null, 40),
            'email' => $email !== '' ? $email : null, 'updated_at' => now(),
        ];

        return DB::transaction(function () use ($companyId, $id, $row, $in, $userId): array {
            if ($id !== null) {
                $old = DB::table('invoice_titles')->where('id', $id)->where('company_id', $companyId)->whereNull('deleted_at')->lockForUpdate()->first();
                if ($old === null) {
                    throw BillingException::notFound('抬头不存在');
                }
                DB::table('invoice_titles')->where('id', $id)->update($row);
            } else {
                if (DB::table('invoice_titles')->where('company_id', $companyId)->whereNull('deleted_at')->count() >= 30) {
                    throw BillingException::conflict('INVOICE_TITLE_LIMIT', '抬头最多 30 个，请先删掉不用的');
                }
                $first = ! DB::table('invoice_titles')->where('company_id', $companyId)->whereNull('deleted_at')->exists();
                $id = (int) DB::table('invoice_titles')->insertGetId($row + ['company_id' => $companyId, 'is_default' => $first, 'created_by' => $userId, 'created_at' => now()]);
            }
            if (! empty($in['is_default'])) {
                $this->makeDefault($companyId, $id);
            }

            return $this->presentTitle(DB::table('invoice_titles')->where('id', $id)->first());
        });
    }

    public function deleteTitle(int $companyId, int $id): void
    {
        $n = DB::table('invoice_titles')->where('id', $id)->where('company_id', $companyId)->whereNull('deleted_at')
            ->update(['deleted_at' => now(), 'is_default' => false, 'updated_at' => now()]);
        if ($n === 0) {
            throw BillingException::notFound('抬头不存在');
        }
    }

    public function makeDefault(int $companyId, int $id): void
    {
        $t = DB::table('invoice_titles')->where('id', $id)->where('company_id', $companyId)->whereNull('deleted_at')->first();
        if ($t === null) {
            throw BillingException::notFound('抬头不存在');
        }
        DB::table('invoice_titles')->where('company_id', $companyId)->where('id', '!=', $id)->update(['is_default' => false]);
        DB::table('invoice_titles')->where('id', $id)->update(['is_default' => true, 'updated_at' => now()]);
    }

    // ------------------------------------------------------------------ 企业端：申请

    /**
     * 提交开票申请。$snapshot 不为空时（应用市场代申请）直接用它当抬头，不读抬头表。
     *
     * @param  array<string, mixed>  $in  title_id, invoice_type, source_nos[], email?, remark?
     * @return array<string, mixed>
     */
    public function apply(int $companyId, int $userId, array $in, ?string $idemKey = null, string $source = 'ENTERPRISE', ?array $snapshot = null): array
    {
        if ($idemKey !== null && $idemKey !== '') {
            $dup = DB::table('invoice_applications')->where('idempotency_key', $idemKey)->first();
            if ($dup !== null) {
                if ((int) $dup->company_id !== $companyId) {
                    throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '重复的请求编号');
                }

                return $this->present($dup, true);
            }
        }
        $s = $this->settings->get();
        $block = $this->blockReason($companyId, $s);
        if ($block !== null) {
            throw new BillingException(empty($s['enabled']) ? 'INVOICE_DISABLED' : (InvoiceSettings::sellerReady($s) ? 'INVOICE_BASIS_LOCKED' : 'INVOICE_SELLER_NOT_CONFIGURED'), $block, 409);
        }
        $type = (string) ($in['invoice_type'] ?? 'digital_normal');
        if (! isset(InvoiceSettings::TYPES[$type]) || empty($s['types'][$type])) {
            throw BillingException::invalid('INVOICE_TYPE_NOT_ALLOWED', '平台现在不开这种发票');
        }
        $basis = InvoiceSettings::basis($s);
        if ($type === 'digital_special' && $basis === 'RECHARGE') {
            throw BillingException::invalid('INVOICE_TYPE_NOT_ALLOWED', '按充值开票时只能开普票（充值属于预付款，不能开专票）');
        }

        if ($snapshot === null) {
            $title = DB::table('invoice_titles')->where('id', (int) ($in['title_id'] ?? 0))->where('company_id', $companyId)->whereNull('deleted_at')->first();
            if ($title === null) {
                throw BillingException::invalid('INVOICE_TITLE_REQUIRED', '请选择发票抬头');
            }
            $snapshot = $this->presentTitle($title);
        }
        $buyerTax = strtoupper(trim((string) ($snapshot['tax_no'] ?? '')));
        $isEnterprise = ($snapshot['title_type'] ?? 'enterprise') === 'enterprise';
        if ($type === 'digital_special' && (! $isEnterprise || $buyerTax === '')) {
            throw BillingException::invalid('INVOICE_TYPE_NOT_ALLOWED', '专票只能开给有纳税人识别号的企业抬头');
        }
        $cert = null;
        if ($isEnterprise) {
            $cert = $this->cert->status($companyId, $userId);
            if ($type === 'digital_special' && ! empty($s['special_requires_cert']) && $cert === 'uncertified') {
                throw BillingException::invalid('INVOICE_CERT_REQUIRED', '专票要求企业已认证。请先完成企业认证，或改开普票');
            }
            if ($type === 'digital_normal' && empty($s['uncertified_normal_allowed']) && $cert === 'uncertified') {
                throw BillingException::invalid('INVOICE_CERT_REQUIRED', '平台要求企业认证后才能开票，请先完成企业认证');
            }
        }
        $email = trim((string) ($in['email'] ?? ($snapshot['email'] ?? '')));
        if ($email !== '' && (mb_strlen($email) > 120 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw BillingException::invalid('INVOICE_EMAIL_INVALID', '收票邮箱格式不对');
        }
        $nos = array_values(array_unique(array_filter(array_map(fn ($n) => trim((string) $n), (array) ($in['source_nos'] ?? [])))));
        if ($nos === [] || count($nos) > 100) {
            throw BillingException::invalid('INVOICE_SOURCES_REQUIRED', '请选择要开票的订单（一次最多 100 张）');
        }

        [$mode, $note] = AutoIssuers::decide($s);
        $app = DB::transaction(function () use ($companyId, $userId, $in, $idemKey, $source, $snapshot, $s, $type, $basis, $buyerTax, $cert, $email, $nos, $mode, $note) {
            $this->companies->lock($companyId); // 同一企业的开票申请串行：防并发重复占用额度
            $recent = DB::table('invoice_applications')->where('company_id', $companyId)->where('created_at', '>=', now()->subDay())->count();
            if ($recent >= 20) {
                throw new BillingException('INVOICE_TOO_MANY', '24 小时内最多提交 20 次开票申请，请明天再试', 429);
            }
            $rows = collect($this->quota->sources($companyId, $s, $nos))->keyBy('source_no');
            $items = [];
            foreach ($nos as $no) {
                $r = $rows[$no] ?? null;
                if ($r === null) {
                    throw BillingException::invalid('INVOICE_SOURCE_NOT_ELIGIBLE', '单号 '.$no.' 不能开票（不是本企业的、没付款、超过申请时限，或当前口径不开这类单子）');
                }
                if ((int) $r['red_needed_cents'] > 0) {
                    throw BillingException::conflict('INVOICE_SOURCE_FROZEN', '单号 '.$no.' 开票后发生了退款，需平台先红冲，暂时不能再开');
                }
                if ((int) $r['remaining_cents'] <= 0) {
                    throw BillingException::conflict('INVOICE_SOURCE_USED', '单号 '.$no.' 已经开过票或正在开票中，不能重复开');
                }
                $amount = (int) $r['remaining_cents'];
                $rate = (int) $r['tax_rate_bp'];
                $items[] = [
                    'source_type' => $r['source_type'], 'source_no' => $no, 'category' => $r['category'], 'item_name' => $r['item_name'],
                    'tax_rate_bp' => $rate, 'amount_cents' => $amount, 'tax_cents' => (int) round($amount * $rate / (10000 + $rate)),
                ];
            }
            $total = array_sum(array_column($items, 'amount_cents'));
            if ($total < (int) $s['min_amount_cents']) {
                throw BillingException::invalid('INVOICE_BELOW_MIN', '单张发票最低 '.number_format($s['min_amount_cents'] / 100, 2).' 元，请多选几张订单一起开');
            }
            $now = now();
            $status = ! empty($s['need_review']) ? 'SUBMITTED' : 'APPROVED';
            $appNo = Ids::make('IV');
            $id = (int) DB::table('invoice_applications')->insertGetId([
                'application_no' => $appNo, 'company_id' => $companyId, 'basis' => $basis, 'invoice_type' => $type,
                'title_id' => isset($snapshot['id']) ? (int) $snapshot['id'] : null,
                'title_snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
                'buyer_name' => (string) $snapshot['name'], 'buyer_tax_no' => $buyerTax !== '' ? $buyerTax : null,
                'amount_cents' => $total, 'tax_cents' => array_sum(array_column($items, 'tax_cents')),
                'email' => $email !== '' ? $email : null, 'remark' => self::cut($in['remark'] ?? null, 200),
                'status' => $status, 'source' => $source, 'issue_mode' => $mode, 'issue_note' => $note,
                'cert_status' => $cert, 'applicant_user_id' => $userId,
                'audited_at' => $status === 'APPROVED' ? $now : null,
                'idempotency_key' => $idemKey !== null && $idemKey !== '' ? mb_substr($idemKey, 0, 128) : null,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($items as $it) {
                DB::table('invoice_application_items')->insert($it + ['application_id' => $id, 'company_id' => $companyId, 'active' => true, 'created_at' => $now, 'updated_at' => $now]);
            }
            $this->syncOrderStatus($items);

            return DB::table('invoice_applications')->where('id', $id)->first();
        });
        InvoiceNotifier::toReviewers($app, $s, $this->platformCompanyId());

        return $this->present($app, true);
    }

    /** 应用市场代买家申请开票（MarketOrderService::requestInvoice）：抬头用 market 传来的，类型默认普票 @return array<string, mixed> */
    public function applyForMarketOrder(object $order, array $in): array
    {
        $name = trim((string) ($in['title'] ?? $order->invoice_title ?? ''));
        $tax = strtoupper(trim((string) ($in['tax_no'] ?? $order->invoice_tax_no ?? '')));
        if ($name === '') {
            throw BillingException::invalid('INVOICE_TITLE_REQUIRED', '请填写发票抬头');
        }
        $snapshot = ['id' => null, 'title_type' => $tax !== '' ? 'enterprise' : 'personal', 'name' => mb_substr($name, 0, 128), 'tax_no' => $tax !== '' ? $tax : null, 'email' => $in['email'] ?? null, 'from' => 'market'];

        return $this->apply((int) $order->company_id, (int) ($in['user_id'] ?? 0), [
            'invoice_type' => (string) ($in['invoice_type'] ?? 'digital_normal'), 'source_nos' => [$order->order_no], 'email' => $in['email'] ?? null, 'remark' => $in['remark'] ?? null,
        ], 'market-invoice:'.$order->order_no.':'.substr(sha1($name.'|'.$tax), 0, 12), 'MARKET', $snapshot);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(?int $companyId, array $f): array
    {
        $q = DB::table('invoice_applications');
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        } elseif (! empty($f['company_id'])) {
            $q->where('company_id', (int) $f['company_id']);
        }
        $status = (string) ($f['status'] ?? '');
        if ($status === 'NEEDS_RED') {
            $ids = $this->needsRedIds($companyId);
            $q->whereIn('id', $ids === [] ? [0] : $ids);
        } elseif ($status !== '' && isset(self::STATUS_LABELS[$status])) {
            $q->where('status', $status);
        }
        if (! empty($f['keyword'])) {
            $kw = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_substr((string) $f['keyword'], 0, 64)).'%';
            $q->where(fn ($w) => $w->where('application_no', 'like', $kw)->orWhere('buyer_name', 'like', $kw));
        }
        $total = (clone $q)->count();
        $per = max(1, min(100, (int) ($f['per_page'] ?? 20)));
        $page = max(1, (int) ($f['page'] ?? 1));
        $rows = $q->orderByDesc('id')->forPage($page, $per)->get();

        return ['items' => $rows->map(fn ($a) => $this->present($a, false))->all(), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function show(?int $companyId, int $id): array
    {
        return $this->present($this->find($companyId, $id), true);
    }

    /** @return array<string, mixed> */
    public function withdraw(int $companyId, int $id, int $userId): array
    {
        return $this->present($this->release($companyId, $id, ['SUBMITTED', 'APPROVED'], 'WITHDRAWN', ['updated_at' => now()]), true);
    }

    // ------------------------------------------------------------------ 平台端

    /** @return array<string, int> */
    public function adminCounts(): array
    {
        $by = DB::table('invoice_applications')->whereIn('status', ['SUBMITTED', 'APPROVED'])->groupBy('status')->selectRaw('status, COUNT(*) as n')->pluck('n', 'status');

        return ['submitted' => (int) ($by['SUBMITTED'] ?? 0), 'approved' => (int) ($by['APPROVED'] ?? 0), 'needs_red' => count($this->needsRedIds(null))];
    }

    /** @return array<string, mixed> */
    public function approve(int $id, int $userId): array
    {
        $app = DB::transaction(function () use ($id, $userId) {
            $a = DB::table('invoice_applications')->where('id', $id)->lockForUpdate()->first();
            if ($a === null) {
                throw BillingException::notFound('申请不存在');
            }
            if ($a->status !== 'SUBMITTED') {
                throw BillingException::conflict('STATE_CONFLICT', '只有待审核的申请能审核通过', ['state' => $a->status]);
            }
            DB::table('invoice_applications')->where('id', $id)->update(['status' => 'APPROVED', 'auditor_user_id' => $userId, 'audited_at' => now(), 'updated_at' => now()]);

            return DB::table('invoice_applications')->where('id', $id)->first();
        });
        InvoiceNotifier::toApplicant($app, 'approved', '开票申请已通过审核', '你的开票申请 '.$app->application_no.'（'.number_format($app->amount_cents / 100, 2).' 元）已通过审核，平台正在开票。');

        return $this->present($app, true);
    }

    /** @return array<string, mixed> */
    public function reject(int $id, int $userId, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw BillingException::invalid('REASON_REQUIRED', '请填写驳回理由（不超过 255 字）');
        }
        $app = $this->release(null, $id, ['SUBMITTED', 'APPROVED'], 'REJECTED', ['reject_reason' => $reason, 'auditor_user_id' => $userId, 'audited_at' => now(), 'updated_at' => now()]);
        InvoiceNotifier::toApplicant($app, 'rejected', '开票申请被驳回', '你的开票申请 '.$app->application_no.' 被驳回：'.$reason.'。额度已退回，可以修改后重新申请。');

        return $this->present($app, true);
    }

    /**
     * 人工开票后上传 PDF + XML：解析 XML 核对发票号、金额、购方税号（及销方税号），不一致直接拦住，什么都不保存。
     *
     * @return array<string, mixed>
     */
    public function issue(int $id, int $userId, string $pdf, string $xml): array
    {
        InvoiceFiles::assertPdf($pdf);
        $parsed = InvoiceXml::parse($xml);
        $s = $this->settings->get();
        $a = DB::table('invoice_applications')->where('id', $id)->first();
        if ($a === null) {
            throw BillingException::notFound('申请不存在');
        }
        if ($a->status !== 'APPROVED') {
            throw BillingException::conflict('STATE_CONFLICT', $a->status === 'SUBMITTED' ? '请先审核通过，再上传发票' : '这张申请现在不能上传发票', ['state' => $a->status]);
        }
        [$ok, $checks] = InvoiceXml::verify($parsed, (int) $a->amount_cents, (string) $a->buyer_name, $a->buyer_tax_no, (string) $s['seller']['tax_no']);
        if (! $ok) {
            throw BillingException::invalid('INVOICE_XML_MISMATCH', '发票 XML 和申请对不上：'.implode('、', array_map(fn ($c) => $c['label'], array_filter($checks, fn ($c) => ! $c['ok']))).'。请核对后重新开票上传', ['checks' => $checks]);
        }
        if (DB::table('invoices')->where('invoice_no', $parsed['invoice_no'])->exists()) {
            throw BillingException::conflict('INVOICE_NO_DUPLICATE', '发票号码 '.$parsed['invoice_no'].' 已经登记过，不能重复上传');
        }
        [$pdfPath, $pdfSha] = InvoiceFiles::put((int) $a->company_id, (string) $a->application_no, 'pdf', $pdf);
        [$xmlPath, $xmlSha] = InvoiceFiles::put((int) $a->company_id, (string) $a->application_no, 'xml', $xml);
        try {
            $app = DB::transaction(function () use ($id, $userId, $parsed, $checks, $pdfPath, $pdfSha, $xmlPath, $xmlSha) {
                $a = DB::table('invoice_applications')->where('id', $id)->lockForUpdate()->first();
                if ($a === null || $a->status !== 'APPROVED') {
                    throw BillingException::conflict('STATE_CONFLICT', '这张申请刚被别人处理过，请刷新', ['state' => $a->status ?? null]);
                }
                $now = now();
                DB::table('invoices')->insert([
                    'application_id' => $id, 'company_id' => $a->company_id, 'direction' => 'BLUE', 'invoice_no' => $parsed['invoice_no'],
                    'invoice_type' => $a->invoice_type, 'issue_date' => $parsed['issue_date'], 'total_cents' => (int) $parsed['total_cents'],
                    'tax_cents' => (int) ($parsed['tax_cents'] ?? 0), 'buyer_name' => $parsed['buyer_name'] ?: $a->buyer_name,
                    'buyer_tax_no' => $parsed['buyer_tax_no'] ?: $a->buyer_tax_no, 'seller_tax_no' => $parsed['seller_tax_no'] ?: null,
                    'pdf_path' => $pdfPath, 'pdf_sha256' => $pdfSha, 'xml_path' => $xmlPath, 'xml_sha256' => $xmlSha,
                    'verify' => json_encode(['ok' => true, 'checks' => $checks, 'test_marker' => $parsed['test_marker']], JSON_UNESCAPED_UNICODE),
                    'status' => 'ISSUED', 'uploaded_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $email = (string) ($a->email ?? '');
                DB::table('invoice_applications')->where('id', $id)->update([
                    'status' => 'ISSUED', 'issued_at' => $now, 'updated_at' => $now,
                    'delivery_note' => '已发站内信'.($email !== '' ? '；'.InvoiceNotifier::EMAIL_NOTE.'（收票邮箱已记下）' : ''),
                ]);
                $this->syncOrderStatus(DB::table('invoice_application_items')->where('application_id', $id)->get()->map(fn ($i) => (array) $i)->all());

                return DB::table('invoice_applications')->where('id', $id)->first();
            });
        } catch (\Throwable $e) {
            InvoiceFiles::delete($pdfPath);
            InvoiceFiles::delete($xmlPath);
            throw $e;
        }
        InvoiceNotifier::toApplicant($app, 'issued', '发票已开好', '你的开票申请 '.$app->application_no.' 已开出发票（发票号码 '.$parsed['invoice_no'].'，'.number_format($app->amount_cents / 100, 2).' 元）。请到「费用中心 → 发票」下载 PDF / XML。');

        return $this->present($app, true);
    }

    /**
     * 手工红冲（全额）：财务先在电子税务局开好红字发票，这里登记红票号码、红字确认单编号、原因（可附红票 XML，会核对金额 = −原票）。
     * 原票标「已全额红冲」，申请标「已红冲」，占用的额度全部回滚。
     *
     * @param  array<string, mixed>  $in  red_invoice_no, red_confirm_no?, reason, red_issue_date?
     * @return array<string, mixed>
     */
    public function red(int $invoiceId, int $userId, array $in, ?string $xml = null, ?string $pdf = null): array
    {
        $reason = trim((string) ($in['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw BillingException::invalid('REASON_REQUIRED', '请填写红冲原因（不超过 255 字）');
        }
        $redNo = preg_replace('/\s+/', '', (string) ($in['red_invoice_no'] ?? '')) ?? '';
        $confirmNo = self::cut($in['red_confirm_no'] ?? null, 64);
        $date = (string) ($in['red_issue_date'] ?? '');
        $blue = DB::table('invoices')->where('id', $invoiceId)->first();
        if ($blue === null || $blue->direction !== 'BLUE') {
            throw BillingException::notFound('发票不存在');
        }
        if ($blue->status !== 'ISSUED') {
            throw BillingException::conflict('STATE_CONFLICT', '这张发票已经红冲过了', ['state' => $blue->status]);
        }
        $parsed = null;
        $checks = null;
        if ($xml !== null && $xml !== '') {
            $parsed = InvoiceXml::parse($xml);
            [$ok, $checks] = InvoiceXml::verify($parsed, -1 * (int) $blue->total_cents, (string) $blue->buyer_name, $blue->buyer_tax_no, (string) $this->settings->get()['seller']['tax_no']);
            if (! $ok) {
                throw BillingException::invalid('INVOICE_XML_MISMATCH', '红票 XML 和原票对不上：'.implode('、', array_map(fn ($c) => $c['label'], array_filter($checks, fn ($c) => ! $c['ok']))), ['checks' => $checks]);
            }
            $redNo = $redNo !== '' ? $redNo : $parsed['invoice_no'];
            if ($parsed['invoice_no'] !== $redNo) {
                throw BillingException::invalid('INVOICE_XML_MISMATCH', '填写的红票号码和 XML 里的不一致');
            }
            $date = $date !== '' ? $date : (string) $parsed['issue_date'];
        }
        if (preg_match('/^\d{20}$/', $redNo) !== 1) {
            throw BillingException::invalid('RED_INVOICE_NO_INVALID', '请填写 20 位红字发票号码');
        }
        if ($pdf !== null && $pdf !== '') {
            InvoiceFiles::assertPdf($pdf);
        }
        if (DB::table('invoices')->where('invoice_no', $redNo)->exists()) {
            throw BillingException::conflict('INVOICE_NO_DUPLICATE', '发票号码 '.$redNo.' 已经登记过');
        }
        $app0 = DB::table('invoice_applications')->where('id', $blue->application_id)->first();
        $paths = [];
        if ($xml !== null && $xml !== '') {
            $paths['xml'] = InvoiceFiles::put((int) $blue->company_id, (string) $app0->application_no, 'red-xml', $xml);
        }
        if ($pdf !== null && $pdf !== '') {
            $paths['pdf'] = InvoiceFiles::put((int) $blue->company_id, (string) $app0->application_no, 'red-pdf', $pdf);
        }
        try {
            $app = DB::transaction(function () use ($blue, $userId, $reason, $redNo, $confirmNo, $date, $checks, $paths) {
                $b = DB::table('invoices')->where('id', $blue->id)->lockForUpdate()->first();
                if ($b->status !== 'ISSUED') {
                    throw BillingException::conflict('STATE_CONFLICT', '这张发票刚被红冲过，请刷新');
                }
                $now = now();
                DB::table('invoices')->insert([
                    'application_id' => $b->application_id, 'company_id' => $b->company_id, 'direction' => 'RED', 'original_invoice_id' => $b->id,
                    'invoice_no' => $redNo, 'invoice_type' => $b->invoice_type, 'issue_date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : $now->toDateString(),
                    'total_cents' => -1 * (int) $b->total_cents, 'tax_cents' => -1 * (int) $b->tax_cents, 'buyer_name' => $b->buyer_name, 'buyer_tax_no' => $b->buyer_tax_no,
                    'seller_tax_no' => $b->seller_tax_no, 'pdf_path' => $paths['pdf'][0] ?? null, 'pdf_sha256' => $paths['pdf'][1] ?? null,
                    'xml_path' => $paths['xml'][0] ?? null, 'xml_sha256' => $paths['xml'][1] ?? null,
                    'verify' => $checks !== null ? json_encode(['ok' => true, 'checks' => $checks], JSON_UNESCAPED_UNICODE) : null,
                    'status' => 'ISSUED', 'red_confirm_no' => $confirmNo, 'red_reason' => $reason, 'uploaded_by' => $userId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('invoices')->where('id', $b->id)->update(['status' => 'RED_FULL', 'red_reason' => $reason, 'red_confirm_no' => $confirmNo, 'updated_at' => $now]);
                DB::table('invoice_applications')->where('id', $b->application_id)->update(['status' => 'RED', 'red_at' => $now, 'updated_at' => $now]);
                DB::table('invoice_application_items')->where('application_id', $b->application_id)->update(['active' => false, 'updated_at' => $now]);
                $this->syncOrderStatus(DB::table('invoice_application_items')->where('application_id', $b->application_id)->get()->map(fn ($i) => (array) $i)->all());

                return DB::table('invoice_applications')->where('id', $b->application_id)->first();
            });
        } catch (\Throwable $e) {
            foreach ($paths as $p) {
                InvoiceFiles::delete($p[0]);
            }
            throw $e;
        }
        InvoiceNotifier::toApplicant($app, 'red', '发票已红冲', '你的开票申请 '.$app->application_no.' 对应的发票（'.$blue->invoice_no.'）已全额红冲，红字发票号码 '.$redNo.'。原因：'.$reason.'。');

        return $this->present($app, true);
    }

    /**
     * 文件下载。$companyId 不为 null 时只能下本企业的（企业端）。
     *
     * @return array{0: string, 1: string, 2: string} [内容, Content-Type, 文件名]
     */
    public function file(?int $companyId, int $invoiceId, string $kind): array
    {
        $inv = DB::table('invoices')->where('id', $invoiceId)->first();
        if ($inv === null || ($companyId !== null && (int) $inv->company_id !== $companyId)) {
            throw BillingException::notFound('发票不存在'); // 别家的票一律按「不存在」处理，不暴露有没有
        }
        $path = $kind === 'pdf' ? (string) $inv->pdf_path : ($kind === 'xml' ? (string) $inv->xml_path : '');
        $bytes = InvoiceFiles::get($path);
        if ($bytes === null) {
            throw BillingException::notFound('这张发票没有 '.strtoupper($kind).' 文件');
        }
        $name = ($inv->direction === 'RED' ? '红字发票-' : '发票-').$inv->invoice_no.'.'.$kind;

        return [$bytes, $kind === 'pdf' ? 'application/pdf' : 'application/xml', $name];
    }

    // ------------------------------------------------------------------ 内部

    private function find(?int $companyId, int $id): object
    {
        $q = DB::table('invoice_applications')->where('id', $id);
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $a = $q->first();
        if ($a === null) {
            throw BillingException::notFound('申请不存在');
        }

        return $a;
    }

    /** 驳回 / 撤回：状态改掉，占用的额度回滚 */
    private function release(?int $companyId, int $id, array $from, string $to, array $extra): object
    {
        return DB::transaction(function () use ($companyId, $id, $from, $to, $extra) {
            $q = DB::table('invoice_applications')->where('id', $id);
            if ($companyId !== null) {
                $q->where('company_id', $companyId);
            }
            $a = $q->lockForUpdate()->first();
            if ($a === null) {
                throw BillingException::notFound('申请不存在');
            }
            if (! in_array($a->status, $from, true)) {
                throw BillingException::conflict('STATE_CONFLICT', '这张申请现在是「'.(self::STATUS_LABELS[$a->status] ?? $a->status).'」，不能这样操作', ['state' => $a->status]);
            }
            DB::table('invoice_applications')->where('id', $id)->update(['status' => $to] + $extra);
            DB::table('invoice_application_items')->where('application_id', $id)->update(['active' => false, 'updated_at' => now()]);
            $this->syncOrderStatus(DB::table('invoice_application_items')->where('application_id', $id)->get()->map(fn ($i) => (array) $i)->all());

            return DB::table('invoice_applications')->where('id', $id)->first();
        });
    }

    /** 订单上原有的 invoice_status 字段跟着走：有已开的 = ISSUED，有在途的 = REQUESTED，都没有 = NONE @param list<array<string, mixed>> $items */
    private function syncOrderStatus(array $items): void
    {
        foreach ($items as $it) {
            if (($it['source_type'] ?? '') !== 'ORDER') {
                continue;
            }
            $no = (string) $it['source_no'];
            $states = DB::table('invoice_application_items as i')->join('invoice_applications as a', 'a.id', '=', 'i.application_id')
                ->where('i.source_type', 'ORDER')->where('i.source_no', $no)->where('i.active', true)->pluck('a.status')->all();
            $st = in_array('ISSUED', $states, true) ? 'ISSUED' : ($states !== [] ? 'REQUESTED' : 'NONE');
            DB::table('orders')->where('order_no', $no)->update(['invoice_status' => $st, 'updated_at' => now()]);
        }
    }

    /** 已开票、但来源后来退了款（已开 > 净额）的申请 @return list<int> */
    private function needsRedIds(?int $companyId): array
    {
        $s = $this->settings->get();
        $q = DB::table('invoice_applications')->where('status', 'ISSUED');
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $ids = [];
        foreach ($q->orderByDesc('id')->limit(500)->get(['id', 'company_id']) as $a) {
            if ($this->redNeededForApp((int) $a->company_id, (int) $a->id, $s) > 0) {
                $ids[] = (int) $a->id;
            }
        }

        return $ids;
    }

    private function redNeededForApp(int $companyId, int $appId, array $s): int
    {
        $n = 0;
        foreach (DB::table('invoice_application_items')->where('application_id', $appId)->where('active', true)->get() as $it) {
            $n += $this->quota->redNeededFor($companyId, (string) $it->source_type, (string) $it->source_no, $s);
        }

        return $n;
    }

    private function platformCompanyId(): int
    {
        $ids = array_map('intval', (array) config('billing.platform_company_ids', []));
        if ($ids !== [] && $ids[0] > 0) {
            return $ids[0];
        }

        return (int) (DB::table('company_settings')->where('is_platform', true)->orderBy('company_id')->value('company_id') ?? 0);
    }

    /** @return array<string, mixed> */
    private function presentTitle(object $t): array
    {
        return [
            'id' => (int) $t->id, 'title_type' => $t->title_type, 'name' => $t->name, 'tax_no' => $t->tax_no, 'address' => $t->address, 'phone' => $t->phone,
            'bank_name' => $t->bank_name, 'bank_account' => $t->bank_account, 'email' => $t->email, 'is_default' => (bool) $t->is_default,
        ];
    }

    /** @return array<string, mixed> */
    private function present(object $a, bool $detail): array
    {
        $out = [
            'id' => (int) $a->id, 'application_no' => $a->application_no, 'company_id' => (int) $a->company_id,
            'basis' => $a->basis, 'invoice_type' => $a->invoice_type, 'invoice_type_label' => InvoiceSettings::TYPES[$a->invoice_type] ?? $a->invoice_type,
            'buyer_name' => $a->buyer_name, 'buyer_tax_no' => $a->buyer_tax_no, 'amount_cents' => (int) $a->amount_cents, 'tax_cents' => (int) $a->tax_cents,
            'email' => $a->email, 'remark' => $a->remark, 'status' => $a->status, 'status_label' => self::STATUS_LABELS[$a->status] ?? $a->status,
            'source' => $a->source, 'issue_mode' => $a->issue_mode, 'issue_note' => $a->issue_note, 'cert_status' => $a->cert_status,
            'reject_reason' => $a->reject_reason, 'delivery_note' => $a->delivery_note,
            'applicant_user_id' => (int) $a->applicant_user_id, 'auditor_user_id' => (int) $a->auditor_user_id,
            'created_at' => self::iso($a->created_at), 'audited_at' => self::iso($a->audited_at), 'issued_at' => self::iso($a->issued_at), 'red_at' => self::iso($a->red_at),
        ];
        $s = $this->settings->get();
        $out['red_needed_cents'] = $a->status === 'ISSUED' ? $this->redNeededForApp((int) $a->company_id, (int) $a->id, $s) : 0;
        if ($detail) {
            $out['title_snapshot'] = json_decode((string) $a->title_snapshot, true);
            $out['items'] = DB::table('invoice_application_items')->where('application_id', $a->id)->orderBy('id')->get()->map(fn ($i) => [
                'source_type' => $i->source_type, 'source_no' => $i->source_no, 'category' => $i->category,
                'category_label' => InvoiceSettings::CATEGORIES[$i->category] ?? $i->category, 'item_name' => $i->item_name,
                'tax_rate_bp' => (int) $i->tax_rate_bp, 'amount_cents' => (int) $i->amount_cents, 'tax_cents' => (int) $i->tax_cents, 'active' => (bool) $i->active,
            ])->all();
            $out['invoices'] = DB::table('invoices')->where('application_id', $a->id)->orderBy('id')->get()->map(fn ($v) => [
                'id' => (int) $v->id, 'direction' => $v->direction, 'invoice_no' => $v->invoice_no, 'issue_date' => $v->issue_date,
                'total_cents' => (int) $v->total_cents, 'tax_cents' => (int) $v->tax_cents, 'status' => $v->status,
                'has_pdf' => $v->pdf_path !== null, 'has_xml' => $v->xml_path !== null, 'red_confirm_no' => $v->red_confirm_no, 'red_reason' => $v->red_reason,
                'verify' => $v->verify !== null ? json_decode((string) $v->verify, true) : null,
            ])->all();
        }

        return $out;
    }

    private static function iso(mixed $v): ?string
    {
        return $v !== null ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;
    }

    private static function cut(mixed $v, int $max): ?string
    {
        $v = trim((string) ($v ?? ''));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
