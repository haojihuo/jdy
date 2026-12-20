<?php

namespace Tests\Feature;

use App\Billing\Invoice\CompanyCertProbe;
use App\Billing\Invoice\InvoiceXml;
use App\Billing\Jdy2Notify;
use App\Billing\Support\BillingException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 开票（H5 2026-12-20）：配置项、额度两种口径与互斥、重复开票拦截、XML 核对、红冲回滚、退款冻结、越权、配置缺失拦截、市场代申请。
 * 全部用自己构造的测试 XML / PDF（标明「测试」），不是真发票。
 */
class InvoiceTest extends TestCase
{
    use MarketHelpers;

    private const SELLER_TAX = '91110000TESTSELLER';

    private const BUYER_TAX = '91310000TESTBUYER1';

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->sent = [];
        Jdy2Notify::$fake = function (array $body): bool {
            $this->sent[] = $body;

            return true;
        };
        CompanyCertProbe::$fake = fn (int $cid) => $cid === 66 ? 'uncertified' : 'certified';
    }

    protected function tearDown(): void
    {
        Jdy2Notify::$fake = null;
        CompanyCertProbe::$fake = null;
        parent::tearDown();
    }

    // ---------------------------------------------------------------- 工具

    private function configure(array $over = [], int $userId = 900): void
    {
        $cur = $this->getJson('/api/v1/billing/admin/invoice/settings', $this->admin($userId))->assertOk()->json('data');
        $values = array_replace_recursive(['seller' => ['name' => '测试平台公司', 'tax_no' => self::SELLER_TAX, 'taxpayer_type' => 'general']], $over);
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => $cur['version'], 'values' => $values], $this->admin($userId))->assertOk();
    }

    private function paidOrder(int $cid, string $no, int $cash, int $gift = 0, string $type = 'NEW', ?string $paidAt = null): void
    {
        DB::table('orders')->insert([
            'order_no' => $no, 'company_id' => $cid, 'type' => $type, 'status' => 'PAID', 'payable_cents' => $cash + $gift,
            'paid_cash_cents' => $cash, 'paid_gift_cents' => $gift, 'paid_at' => $paidAt ?? now()->subDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function title(int $cid, array $extra = []): int
    {
        return (int) $this->postJson('/api/v1/billing/invoice/titles', $extra + ['title_type' => 'enterprise', 'name' => '测试买方公司', 'tax_no' => self::BUYER_TAX, 'email' => 'buyer@example.com'], $this->gw($cid))
            ->assertOk()->json('data.id');
    }

    private function apply(int $cid, int $titleId, array $nos, string $type = 'digital_normal'): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/billing/invoice/applications', ['title_id' => $titleId, 'invoice_type' => $type, 'source_nos' => $nos], $this->gw($cid));
    }

    private function xml(string $no, string $total, string $buyerTax = self::BUYER_TAX, string $sellerTax = self::SELLER_TAX): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><EInvoice><!-- 测试用，不是真发票 --><Header><EIid>'.$no.'</EIid></Header><EInvoiceData>'
            .'<SellerInformation><SellerIdNum>'.$sellerTax.'</SellerIdNum><SellerName>测试平台公司</SellerName></SellerInformation>'
            .'<BuyerInformation><BuyerIdNum>'.$buyerTax.'</BuyerIdNum><BuyerName>测试买方公司</BuyerName></BuyerInformation>'
            .'<BasicInformation><TotalAmWithoutTax>0</TotalAmWithoutTax><TotalTaxAm>1.13</TotalTaxAm><TotalTax-includedAmount>'.$total.'</TotalTax-includedAmount></BasicInformation>'
            .'</EInvoiceData><TaxSupervisionInfo><InvoiceNumber>'.$no.'</InvoiceNumber><IssueTime>2026-12-20 10:00:00</IssueTime></TaxSupervisionInfo></EInvoice>';
    }

    private function upload(int $appId, string $xml, int $userId = 900): \Illuminate\Testing\TestResponse
    {
        $pdf = UploadedFile::fake()->createWithContent('t.pdf', "%PDF-1.4\n% 测试用 PDF，不是真发票\n%%EOF");
        $x = UploadedFile::fake()->createWithContent('t.xml', $xml);

        return $this->post("/api/v1/billing/admin/invoice/applications/{$appId}/issue", ['pdf' => $pdf, 'xml' => $x], $this->admin($userId) + ['Accept' => 'application/json']);
    }

    private function available(int $cid): int
    {
        return (int) $this->getJson('/api/v1/billing/invoice/summary', $this->gw($cid))->assertOk()->json('data.totals.available_cents');
    }

    // ---------------------------------------------------------------- 配置

    public function test_settings_defaults_save_audit_and_version(): void
    {
        $d = $this->getJson('/api/v1/billing/admin/invoice/settings', $this->admin())->assertOk()->json('data');
        $this->assertTrue($d['values']['enabled']);
        $this->assertSame('manual', $d['values']['issue_mode']);
        $this->assertSame('', $d['values']['auto_provider']);
        $this->assertSame('', $d['values']['seller']['name']);
        $this->assertSame(600, $d['values']['tax_map']['plan']['rate_bp']);
        $this->assertSame('*信息技术服务*软件服务费', $d['values']['tax_map']['market']['item_name']);
        $this->assertFalse($d['values']['allow_recharge']);
        $this->assertFalse($d['values']['allow_gift']);
        $this->assertSame(365, $d['values']['apply_within_days']);
        $this->assertTrue($d['values']['need_review']);
        $this->assertTrue($d['values']['types']['digital_special']);
        $this->assertSame(0, $d['version']);

        $this->configure(['min_amount_cents' => 100]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.settings.save', 'target_type' => 'invoice_settings']);
        // 旧版本号再保存 = 冲突
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 0, 'values' => ['min_amount_cents' => 1]], $this->admin())->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
        // 校验
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 1, 'values' => ['seller' => ['tax_no' => 'abc']]], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 1, 'values' => ['types' => ['digital_normal' => false, 'digital_special' => false]]], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 1, 'values' => ['tax_map' => ['plan' => ['rate_bp' => 9999]]]], $this->admin())->assertStatus(422);
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 1, 'values' => ['auto_provider' => 'xx']], $this->admin())->assertStatus(422);
        $this->assertSame(100, $this->getJson('/api/v1/billing/admin/invoice/settings', $this->admin())->json('data.values.min_amount_cents'));
    }

    public function test_permissions(): void
    {
        // 平台端：非平台企业 / 没盖平台头 → 403
        $this->getJson('/api/v1/billing/admin/invoice/settings', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/invoice/settings', $this->gw(5, 10, 'super_admin', true))->assertStatus(403); // 头被伪造但不是平台企业
        // 平台企业的普通管理员（不在审核人名单）→ 403
        $this->getJson('/api/v1/billing/admin/invoice/applications', $this->gw(1, 901, 'admin', true))->assertStatus(403)->assertJsonPath('code', 'INVOICE_REVIEWER_REQUIRED');
        $this->configure(['reviewer_user_ids' => [901]]);
        $this->getJson('/api/v1/billing/admin/invoice/applications', $this->gw(1, 901, 'admin', true))->assertOk();
        // 审核人不能改配置
        $this->putJson('/api/v1/billing/admin/invoice/settings', ['version' => 1, 'values' => []], $this->gw(1, 901, 'admin', true))->assertStatus(403)->assertJsonPath('code', 'INVOICE_SUPER_ADMIN_REQUIRED');
        // 企业端：成员 / 不是财务的管理员 → 403
        $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5, 12, 'admin'))->assertStatus(403);
        $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5))->assertOk();
        // 没有网关口令 → 403
        $this->getJson('/api/v1/billing/invoice/summary', ['X-Company-Id' => '5', 'X-User-Id' => '10', 'X-Company-Role' => 'super_admin'])->assertStatus(403);
    }

    public function test_cross_company_isolation(): void
    {
        $this->configure();
        $this->paidOrder(5, 'OD-A1', 10000);
        $this->paidOrder(6, 'OD-B1', 10000);
        $t5 = $this->title(5);
        $t6 = $this->title(6);
        // 用别家的抬头、别家的订单都不行
        $this->apply(5, $t6, ['OD-A1'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_TITLE_REQUIRED');
        $this->apply(5, $t5, ['OD-B1'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_SOURCE_NOT_ELIGIBLE');
        $this->putJson("/api/v1/billing/invoice/titles/{$t6}", ['title_type' => 'personal', 'name' => 'x'], $this->gw(5))->assertStatus(404);
        $this->deleteJson("/api/v1/billing/invoice/titles/{$t6}", [], $this->gw(5))->assertStatus(404);
        $id = $this->apply(5, $t5, ['OD-A1'])->assertOk()->json('data.id');
        $this->getJson("/api/v1/billing/invoice/applications/{$id}", $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/billing/invoice/applications/{$id}/withdraw", [], $this->gw(6))->assertStatus(404);
        $this->assertSame(0, $this->getJson('/api/v1/billing/invoice/applications', $this->gw(6))->json('data.total'));
        // 开出来以后，别家下载 = 404
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/approve", [], $this->admin())->assertOk();
        $this->upload($id, $this->xml('26110000000000000001', '100.00'))->assertOk();
        $inv = (int) DB::table('invoices')->where('application_id', $id)->value('id');
        $this->get("/api/v1/billing/invoice/invoices/{$inv}/file/pdf", $this->gw(6))->assertStatus(404);
        $this->get("/api/v1/billing/invoice/invoices/{$inv}/file/xml", $this->gw(6))->assertStatus(404);
        $r = $this->get("/api/v1/billing/invoice/invoices/{$inv}/file/pdf", $this->gw(5))->assertOk();
        $this->assertStringStartsWith('%PDF-', $r->getContent());
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.download', 'target_id' => (string) $inv]);
    }

    // ---------------------------------------------------------------- 配置缺失 / 关闭

    public function test_blocked_when_seller_missing_or_disabled(): void
    {
        $this->paidOrder(5, 'OD-1', 5000);
        $t = $this->title(5);
        $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5))->assertOk()
            ->assertJsonPath('data.seller_configured', false)->assertJsonPath('data.blocked_reason', '平台开票信息未配置，暂时不能申请开票');
        $this->apply(5, $t, ['OD-1'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_SELLER_NOT_CONFIGURED');
        $this->configure(['enabled' => false]);
        $this->apply(5, $t, ['OD-1'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_DISABLED');
        $this->configure(['enabled' => true, 'types' => ['digital_special' => false]]);
        $this->apply(5, $t, ['OD-1'], 'digital_special')->assertStatus(422)->assertJsonPath('code', 'INVOICE_TYPE_NOT_ALLOWED');
        $this->apply(5, $t, ['OD-1'])->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
    }

    // ---------------------------------------------------------------- 额度口径

    public function test_consume_basis_cash_only_gift_switch_and_window(): void
    {
        $this->configure();
        $this->paidOrder(5, 'OD-1', 7000, 3000);              // 现金 70 + 赠送金 30
        $this->paidOrder(5, 'OD-2', 1000, 0, 'PACK');
        $this->paidOrder(5, 'OD-OLD', 9000, 0, 'NEW', now()->subDays(400)->toDateTimeString()); // 超过 365 天
        $this->paidOrder(5, 'OD-PEN', 500, 0, 'PENALTY');     // 违约金不开
        DB::table('recharges')->insert(['recharge_no' => 'RC-1', 'company_id' => 5, 'amount_cents' => 50000, 'channel' => 'BANK_TRANSFER', 'status' => 'PAID', 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(8000, $this->available(5)); // 充值不开、赠送金不开
        $src = collect($this->getJson('/api/v1/billing/invoice/sources', $this->gw(5))->json('data.items'))->keyBy('source_no');
        $this->assertSame(['OD-1', 'OD-2'], $src->keys()->sort()->values()->all());
        $this->assertSame('plan', $src['OD-1']['category']);
        $this->assertSame('pack', $src['OD-2']['category']);
        $this->assertSame(600, $src['OD-1']['tax_rate_bp']);
        $this->configure(['allow_gift' => true, 'tax_map' => ['pack' => ['item_name' => '*测试*点数包', 'rate_bp' => 300]]]);
        $this->assertSame(11000, $this->available(5));
        $t = $this->title(5);
        $r = $this->apply(5, $t, ['OD-1', 'OD-2'])->assertOk();
        $this->assertSame(11000, $r->json('data.amount_cents'));
        // 税额：10000×600/10600=566 + 1000×300/10300=29
        $this->assertSame(566 + 29, $r->json('data.tax_cents'));
        $this->assertSame('REQUESTED', DB::table('orders')->where('order_no', 'OD-1')->value('invoice_status'));
        $this->apply(5, $t, ['OD-OLD'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_SOURCE_NOT_ELIGIBLE');
        $this->apply(5, $t, ['OD-PEN'])->assertStatus(422);
    }

    public function test_recharge_basis_and_mutual_exclusion(): void
    {
        $this->configure();
        $this->paidOrder(5, 'OD-1', 10000);
        $t = $this->title(5);
        $id = $this->apply(5, $t, ['OD-1'])->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/approve", [], $this->admin())->assertOk();
        $this->upload($id, $this->xml('26110000000000000011', '100.00'))->assertOk()->assertJsonPath('data.status', 'ISSUED');

        // 平台改成按充值开：已按消费开过票的企业被卡住（不能两头都开）
        DB::table('recharges')->insert(['recharge_no' => 'RC-1', 'company_id' => 5, 'amount_cents' => 50000, 'channel' => 'BANK_TRANSFER', 'status' => 'PAID', 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->configure(['allow_recharge' => true]);
        $sum = $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5))->assertOk();
        $this->assertSame('RECHARGE', $sum->json('data.basis'));
        $this->assertStringContainsString('避免同一笔钱开两次票', (string) $sum->json('data.blocked_reason'));
        $this->apply(5, $t, ['RC-1'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_BASIS_LOCKED');

        // 另一家没开过票的企业：按充值开，订单不再可开；专票不行
        $this->paidOrder(6, 'OD-6', 3000);
        DB::table('recharges')->insert(['recharge_no' => 'RC-6', 'company_id' => 6, 'amount_cents' => 20000, 'channel' => 'BANK_TRANSFER', 'status' => 'PAID', 'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('refunds')->insert(['refund_no' => 'RF-6', 'company_id' => 6, 'amount_cents' => 5000, 'channel' => 'BANK_TRANSFER', 'recharge_no' => 'RC-6', 'reason' => 't', 'status' => 'APPROVED', 'requested_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $t6 = $this->title(6);
        $this->assertSame(15000, $this->available(6));
        $this->apply(6, $t6, ['OD-6'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_SOURCE_NOT_ELIGIBLE');
        $this->apply(6, $t6, ['RC-6'], 'digital_special')->assertStatus(422)->assertJsonPath('code', 'INVOICE_TYPE_NOT_ALLOWED');
        $r = $this->apply(6, $t6, ['RC-6'])->assertOk()->assertJsonPath('data.basis', 'RECHARGE')->assertJsonPath('data.amount_cents', 15000);
        $this->assertSame(0, $r->json('data.tax_cents')); // 充值税目默认 0%（不征税）

        // 企业 5 红冲掉按消费开的票之后，才能按充值开
        $inv = (int) DB::table('invoices')->where('application_id', $id)->value('id');
        $this->postJson("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['red_invoice_no' => '26110000000000000012', 'reason' => '测试红冲'], $this->admin())->assertOk();
        $this->apply(5, $t, ['RC-1'])->assertOk()->assertJsonPath('data.basis', 'RECHARGE');
    }

    // ---------------------------------------------------------------- 重复开票 / 驳回 / 撤回

    public function test_no_double_invoicing_and_release_on_reject_withdraw(): void
    {
        $this->configure(['min_amount_cents' => 2000]);
        $this->paidOrder(5, 'OD-1', 10000);
        $this->paidOrder(5, 'OD-S', 1000);
        $t = $this->title(5);
        $this->apply(5, $t, ['OD-S'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_BELOW_MIN');
        $id = $this->apply(5, $t, ['OD-1'])->assertOk()->json('data.id');
        $this->apply(5, $t, ['OD-1'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_SOURCE_USED');
        $this->assertSame(0, $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5))->json('data.totals.available_cents') - 1000);
        // 驳回要理由；驳回后额度回滚
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/reject", ['reason' => ''], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/reject", ['reason' => '抬头和认证不一致'], $this->admin())->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame('NONE', DB::table('orders')->where('order_no', 'OD-1')->value('invoice_status'));
        $this->assertTrue(collect($this->sent)->contains(fn ($b) => str_contains($b['title'], '驳回') && $b['user_ids'] === [10]));
        $id2 = $this->apply(5, $t, ['OD-1'])->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/invoice/applications/{$id2}/withdraw", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'WITHDRAWN');
        $this->postJson("/api/v1/billing/invoice/applications/{$id2}/withdraw", [], $this->gw(5))->assertStatus(409);
        // 幂等键：同一个键重放返回同一张
        $h = $this->gw(5) + ['Idempotency-Key' => 'k-1'];
        $a = $this->postJson('/api/v1/billing/invoice/applications', ['title_id' => $t, 'invoice_type' => 'digital_normal', 'source_nos' => ['OD-1']], $h)->assertOk()->json('data.id');
        $b = $this->postJson('/api/v1/billing/invoice/applications', ['title_id' => $t, 'invoice_type' => 'digital_normal', 'source_nos' => ['OD-1']], $h)->assertOk()->json('data.id');
        $this->assertSame($a, $b);
    }

    public function test_no_review_mode_and_auto_mode_fallback(): void
    {
        $this->configure(['need_review' => false, 'issue_mode' => 'auto', 'auto_provider' => 'nuonuo']);
        $this->paidOrder(5, 'OD-1', 10000);
        $t = $this->title(5);
        $r = $this->apply(5, $t, ['OD-1'])->assertOk()->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.issue_mode', 'MANUAL');
        $this->assertStringContainsString('还没接入', (string) $r->json('data.issue_note'));
        $p = $this->getJson('/api/v1/billing/admin/invoice/settings', $this->admin())->json('data.providers');
        $this->assertFalse(collect($p)->firstWhere('code', 'nuonuo')['ready']);
    }

    public function test_cert_rules_for_special_invoice(): void
    {
        $this->configure();
        $this->paidOrder(66, 'OD-66', 10000);
        $t = $this->title(66);
        $p = $this->title(66, ['title_type' => 'personal', 'name' => '张三', 'tax_no' => null]);
        $this->apply(66, $t, ['OD-66'], 'digital_special')->assertStatus(422)->assertJsonPath('code', 'INVOICE_CERT_REQUIRED');
        $this->apply(66, $p, ['OD-66'], 'digital_special')->assertStatus(422)->assertJsonPath('code', 'INVOICE_TYPE_NOT_ALLOWED');
        $this->configure(['uncertified_normal_allowed' => false]);
        $this->apply(66, $t, ['OD-66'])->assertStatus(422)->assertJsonPath('code', 'INVOICE_CERT_REQUIRED');
        $this->configure(['uncertified_normal_allowed' => true]);
        $this->apply(66, $t, ['OD-66'])->assertOk()->assertJsonPath('data.cert_status', 'uncertified');
        // 已认证企业可以开专票
        $this->paidOrder(5, 'OD-5', 10000);
        $this->apply(5, $this->title(5), ['OD-5'], 'digital_special')->assertOk()->assertJsonPath('data.invoice_type', 'digital_special');
    }

    // ---------------------------------------------------------------- XML 核对 / 开票 / 红冲

    public function test_xml_parse_and_verify(): void
    {
        $p = InvoiceXml::parse($this->xml('26110000000000000099', '1,234.50'));
        $this->assertSame('26110000000000000099', $p['invoice_no']);
        $this->assertSame(123450, $p['total_cents']);
        $this->assertSame(113, $p['tax_cents']);
        $this->assertSame(self::BUYER_TAX, $p['buyer_tax_no']);
        $this->assertSame('2026-12-20', $p['issue_date']);
        $this->assertTrue($p['test_marker']);
        [$ok] = InvoiceXml::verify($p, 123450, '测试买方公司', self::BUYER_TAX, self::SELLER_TAX);
        $this->assertTrue($ok);
        [$ok, $checks] = InvoiceXml::verify($p, 123400, '测试买方公司', '91310000OTHERBUYER', self::SELLER_TAX);
        $this->assertFalse($ok);
        $this->assertSame(['total', 'buyer_tax_no'], array_values(array_column(array_filter($checks, fn ($c) => ! $c['ok']), 'field')));
        // XXE / DOCTYPE 一律拒绝
        try {
            InvoiceXml::parse('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><EInvoice>&e;</EInvoice>');
            $this->fail('should reject');
        } catch (BillingException $e) {
            $this->assertSame('INVOICE_XML_INVALID', $e->errorCode);
        }
        $this->expectException(BillingException::class);
        InvoiceXml::parse('not xml');
    }

    public function test_issue_blocks_mismatch_then_issues_and_red_rolls_back(): void
    {
        $this->configure();
        $this->paidOrder(5, 'OD-1', 10000);
        $t = $this->title(5);
        $id = $this->apply(5, $t, ['OD-1'])->assertOk()->json('data.id');
        // 没审核通过不能上传
        $this->upload($id, $this->xml('26110000000000000021', '100.00'))->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/approve", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'APPROVED');
        // 金额不对 / 购方税号不对 / 销方税号不对 / 发票号不是 20 位 → 拦住，什么都不存
        $this->upload($id, $this->xml('26110000000000000021', '99.00'))->assertStatus(422)->assertJsonPath('code', 'INVOICE_XML_MISMATCH');
        $this->upload($id, $this->xml('26110000000000000021', '100.00', '91310000OTHERBUYER'))->assertStatus(422)->assertJsonPath('data.checks.2.ok', false);
        $this->upload($id, $this->xml('26110000000000000021', '100.00', self::BUYER_TAX, '91110000OTHERSELLR'))->assertStatus(422);
        $this->upload($id, $this->xml('123', '100.00'))->assertStatus(422);
        $this->assertSame(0, DB::table('invoices')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('invoices'));
        // 不是 PDF
        $bad = UploadedFile::fake()->createWithContent('t.pdf', 'hello');
        $this->post("/api/v1/billing/admin/invoice/applications/{$id}/issue", ['pdf' => $bad, 'xml' => UploadedFile::fake()->createWithContent('t.xml', $this->xml('26110000000000000021', '100.00'))], $this->admin() + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'INVOICE_PDF_INVALID');
        // 正确
        $this->upload($id, $this->xml('26110000000000000021', '100.00'))->assertOk()->assertJsonPath('data.status', 'ISSUED')
            ->assertJsonPath('data.invoices.0.invoice_no', '26110000000000000021');
        $this->assertSame('ISSUED', DB::table('orders')->where('order_no', 'OD-1')->value('invoice_status'));
        $this->assertCount(2, Storage::disk('local')->allFiles('invoices/5'));
        $this->assertTrue(collect($this->sent)->contains(fn ($b) => $b['title'] === '发票已开好' && $b['link'] === '/plan-center?tab=invoice'));
        $this->assertStringContainsString('邮件通道', (string) DB::table('invoice_applications')->where('id', $id)->value('delivery_note'));
        $this->assertSame(0, $this->available(5));
        // 同一发票号不能再登记
        $this->paidOrder(5, 'OD-2', 10000);
        $id2 = $this->apply(5, $t, ['OD-2'])->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id2}/approve", [], $this->admin())->assertOk();
        $this->upload($id2, $this->xml('26110000000000000021', '100.00'))->assertStatus(409)->assertJsonPath('code', 'INVOICE_NO_DUPLICATE');

        // 红冲：要 20 位红票号 + 原因；可附红票 XML（金额必须 = −原票）
        $inv = (int) DB::table('invoices')->where('application_id', $id)->value('id');
        $this->postJson("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['red_invoice_no' => '1', 'reason' => 'x'], $this->admin())->assertStatus(422);
        $this->post("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['reason' => '测试红冲', 'xml' => UploadedFile::fake()->createWithContent('r.xml', $this->xml('26110000000000000022', '100.00'))], $this->admin() + ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonPath('code', 'INVOICE_XML_MISMATCH');
        $this->post("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['reason' => '测试红冲', 'red_confirm_no' => 'HZ-TEST-1', 'xml' => UploadedFile::fake()->createWithContent('r.xml', $this->xml('26110000000000000022', '-100.00'))], $this->admin() + ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('data.status', 'RED');
        $this->assertSame('RED_FULL', DB::table('invoices')->where('id', $inv)->value('status'));
        $red = DB::table('invoices')->where('direction', 'RED')->first();
        $this->assertSame(-10000, (int) $red->total_cents);
        $this->assertSame('HZ-TEST-1', $red->red_confirm_no);
        $this->assertSame('NONE', DB::table('orders')->where('order_no', 'OD-1')->value('invoice_status'));
        $this->assertSame(10000, $this->available(5)); // 额度回滚
        $this->postJson("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['red_invoice_no' => '26110000000000000023', 'reason' => 'x'], $this->admin())->assertStatus(409);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.red']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'invoice.issue.rejected']);
    }

    public function test_refund_after_issue_freezes_and_flags_red(): void
    {
        $this->configure();
        $this->paidOrder(5, 'OD-1', 10000);
        $t = $this->title(5);
        $id = $this->apply(5, $t, ['OD-1'])->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/invoice/applications/{$id}/approve", [], $this->admin())->assertOk();
        $this->upload($id, $this->xml('26110000000000000031', '100.00'))->assertOk();
        // 开票后对这张订单退款 40 元
        DB::table('refunds')->insert(['refund_no' => 'RF-1', 'company_id' => 5, 'amount_cents' => 4000, 'channel' => 'BANK_TRANSFER', 'order_no' => 'OD-1', 'reason' => 't', 'status' => 'PENDING', 'requested_by' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $sum = $this->getJson('/api/v1/billing/invoice/summary', $this->gw(5))->json('data.totals');
        $this->assertSame(4000, $sum['red_needed_cents']);
        $this->assertSame(0, $sum['available_cents']);
        $this->assertSame(1, $this->getJson('/api/v1/billing/admin/invoice/counts', $this->admin())->json('data.needs_red'));
        $list = $this->getJson('/api/v1/billing/admin/invoice/applications?status=NEEDS_RED', $this->admin())->assertOk();
        $this->assertSame(4000, $list->json('data.items.0.red_needed_cents'));
        $this->apply(5, $t, ['OD-1'])->assertStatus(409)->assertJsonPath('code', 'INVOICE_SOURCE_FROZEN');
        // 红冲后按退款后的净额（60 元）可以重开
        $inv = (int) DB::table('invoices')->where('application_id', $id)->value('id');
        $this->postJson("/api/v1/billing/admin/invoice/invoices/{$inv}/red", ['red_invoice_no' => '26110000000000000032', 'reason' => '退款红冲'], $this->admin())->assertOk();
        $this->assertSame(6000, $this->available(5));
    }

    // ---------------------------------------------------------------- 应用市场

    public function test_market_order_lines_and_request_hook(): void
    {
        // 没配置时：照旧只记 REQUESTED，不报错
        $no = $this->paidMarketOrder(5, 'MO-I');
        $r = $this->postJson('/api/v1/internal/billing/market/orders/MO-I/invoice-request', ['title' => '某某公司', 'tax_no' => self::BUYER_TAX], $this->mh())->assertOk();
        $this->assertNull($r->json('data.invoice_application.application_no'));
        $this->assertSame('INVOICE_SELLER_NOT_CONFIGURED', $r->json('data.invoice_application.code'));
        $this->assertSame('REQUESTED', DB::table('orders')->where('order_no', $no)->value('invoice_status'));

        // 配好后：生成开票申请，平台审核台能看到
        $this->configure();
        $no2 = $this->paidMarketOrder(5, 'MO-J');
        $r = $this->postJson('/api/v1/internal/billing/market/orders/MO-J/invoice-request', ['title' => '某某公司', 'tax_no' => self::BUYER_TAX, 'email' => 'a@example.com', 'user_id' => 10], $this->mh())->assertOk();
        $appNo = $r->json('data.invoice_application.application_no');
        $this->assertNotNull($appNo);
        $app = DB::table('invoice_applications')->where('application_no', $appNo)->first();
        $this->assertSame('MARKET', $app->source);
        $this->assertSame(10000, (int) $app->amount_cents);
        $this->assertSame('REQUESTED', DB::table('orders')->where('order_no', $no2)->value('invoice_status'));

        // 服务商自己开票的行（invoice_issuer_type=PARTNER）平台不开（二清红线）
        $no3 = $this->paidMarketOrder(5, 'MO-K');
        DB::table('market_order_lines')->where('order_no', $no3)->where('line_no', 2)->update(['invoice_issuer_type' => 'PARTNER', 'invoice_issuer_id' => 501]);
        $src = collect($this->getJson('/api/v1/billing/invoice/sources', $this->gw(5))->json('data.items'))->keyBy('source_no');
        $this->assertSame(3000, $src[$no3]['remaining_cents']);
        $this->assertSame(7000, $src[$no3]['partner_cents']);
        $this->assertSame('market', $src[$no3]['category']);
    }

    public function test_titles_crud_default(): void
    {
        $a = $this->title(5);
        $b = $this->title(5, ['name' => '第二个抬头', 'tax_no' => '91310000TESTBUYER2']);
        $list = $this->getJson('/api/v1/billing/invoice/titles', $this->gw(5))->json('data.items');
        $this->assertTrue(collect($list)->firstWhere('id', $a)['is_default']);
        $this->postJson("/api/v1/billing/invoice/titles/{$b}/default", [], $this->gw(5))->assertOk();
        $list = $this->getJson('/api/v1/billing/invoice/titles', $this->gw(5))->json('data.items');
        $this->assertSame($b, $list[0]['id']);
        $this->assertFalse(collect($list)->firstWhere('id', $a)['is_default']);
        $this->postJson('/api/v1/billing/invoice/titles', ['title_type' => 'enterprise', 'name' => 'x', 'tax_no' => '123'], $this->gw(5))->assertStatus(422);
        $this->deleteJson("/api/v1/billing/invoice/titles/{$a}", [], $this->gw(5))->assertOk();
        $this->assertCount(1, $this->getJson('/api/v1/billing/invoice/titles', $this->gw(5))->json('data.items'));
    }
}
