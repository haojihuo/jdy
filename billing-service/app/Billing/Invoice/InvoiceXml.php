<?php

namespace App\Billing\Invoice;

use App\Billing\Support\BillingException;
use DOMDocument;
use DOMXPath;

/**
 * 数电票 XML 解析 + 与申请核对（product/06 §2.6「系统解析 XML 自动核对金额和税号，不一致禁止提交」）。
 *
 * 税务局下载的数电票 XML（EInvoice）里，常见节点：发票号码 InvoiceNumber / EIid，开票日期 IssueTime / RequestTime，
 * 购方 BuyerName + BuyerIdNum，销方 SellerName + SellerIdNum，价税合计 TotalTax-includedAmount，税额 TotalTaxAm。
 * 不同版本 / 服务商导出的标签名略有出入，这里按「本地名」在全文里找，几个常见别名都认。
 *
 * 安全：拒绝带 DOCTYPE 的文件（防 XXE / 实体膨胀），不解析外部实体、不联网；最大 2MB。
 */
final class InvoiceXml
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    private const TAGS = [
        'invoice_no' => ['InvoiceNumber', 'EIid', 'InvoiceNo', 'Fphm', 'FPHM'],
        'issue_date' => ['IssueTime', 'IssueDate', 'RequestTime', 'Kprq', 'KPRQ'],
        'buyer_name' => ['BuyerName', 'Gmfmc', 'GMFMC'],
        'buyer_tax_no' => ['BuyerIdNum', 'BuyerTaxID', 'BuyerTaxNo', 'Gmfnsrsbh', 'GMFNSRSBH'],
        'seller_name' => ['SellerName', 'Xsfmc', 'XSFMC'],
        'seller_tax_no' => ['SellerIdNum', 'SellerTaxID', 'SellerTaxNo', 'Xsfnsrsbh', 'XSFNSRSBH'],
        'total' => ['TotalTax-includedAmount', 'TotalTaxIncludedAmount', 'TotalAmountWithTax', 'Jshj', 'JSHJ'],
        'tax' => ['TotalTaxAm', 'TotalTaxAmount', 'Hjse', 'HJSE'],
        'amount_ex_tax' => ['TotalAmWithoutTax', 'TotalAmountWithoutTax', 'Hjje', 'HJJE'],
    ];

    /**
     * @return array{invoice_no: string, issue_date: ?string, buyer_name: string, buyer_tax_no: string, seller_name: string, seller_tax_no: string, total_cents: ?int, tax_cents: ?int, test_marker: bool}
     */
    public static function parse(string $xml): array
    {
        if ($xml === '' || strlen($xml) > self::MAX_BYTES) {
            throw BillingException::invalid('INVOICE_XML_INVALID', 'XML 文件为空或超过 2MB');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
            throw BillingException::invalid('INVOICE_XML_INVALID', 'XML 文件里有不允许的声明（DOCTYPE），请上传税务局导出的原始 XML');
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument;
        $ok = $dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (! $ok || $dom->documentElement === null) {
            throw BillingException::invalid('INVOICE_XML_INVALID', '读不懂这个 XML 文件，请上传数电票原始 XML');
        }
        $xp = new DOMXPath($dom);
        $get = function (string $field) use ($xp): string {
            foreach (self::TAGS[$field] as $tag) {
                $n = $xp->query('//*[local-name()="'.$tag.'"]');
                if ($n !== false && $n->length > 0) {
                    $v = trim((string) $n->item(0)->textContent);
                    if ($v !== '') {
                        return $v;
                    }
                }
            }

            return '';
        };
        $date = $get('issue_date');
        $date = preg_match('/(\d{4})-?(\d{2})-?(\d{2})/', $date, $m) === 1 ? $m[1].'-'.$m[2].'-'.$m[3] : null;

        return [
            'invoice_no' => preg_replace('/\s+/', '', $get('invoice_no')) ?? '',
            'issue_date' => $date,
            'buyer_name' => $get('buyer_name'),
            'buyer_tax_no' => strtoupper($get('buyer_tax_no')),
            'seller_name' => $get('seller_name'),
            'seller_tax_no' => strtoupper($get('seller_tax_no')),
            'total_cents' => self::cents($get('total')),
            'tax_cents' => self::cents($get('tax')),
            'test_marker' => str_contains($xml, '测试') || stripos($xml, 'TEST-ONLY') !== false,
        ];
    }

    /**
     * 与申请核对。返回 [是否全部一致, 逐项结果]。蓝票：金额 = 申请金额；红票：金额 = −原票金额。
     *
     * @param  array<string, mixed>  $p  parse() 的结果
     * @return array{0: bool, 1: list<array{field: string, label: string, expected: string, actual: string, ok: bool}>}
     */
    public static function verify(array $p, int $expectedTotalCents, string $buyerName, ?string $buyerTaxNo, string $sellerTaxNo): array
    {
        $checks = [];
        $add = function (string $field, string $label, string $expected, string $actual, bool $ok) use (&$checks): void {
            $checks[] = compact('field', 'label', 'expected', 'actual', 'ok');
        };
        $add('invoice_no', '发票号码', '20 位数电票号码', $p['invoice_no'], preg_match('/^\d{20}$/', $p['invoice_no']) === 1);
        $add('total', '价税合计', self::yuan($expectedTotalCents), $p['total_cents'] === null ? '（没读到）' : self::yuan($p['total_cents']), $p['total_cents'] === $expectedTotalCents);
        $buyerTaxNo = strtoupper(trim((string) $buyerTaxNo));
        if ($buyerTaxNo !== '') {
            $add('buyer_tax_no', '购方税号', $buyerTaxNo, $p['buyer_tax_no'] !== '' ? $p['buyer_tax_no'] : '（没读到）', $p['buyer_tax_no'] === $buyerTaxNo);
        } else {
            $add('buyer_name', '购方名称', $buyerName, $p['buyer_name'] !== '' ? $p['buyer_name'] : '（没读到）', $p['buyer_name'] === trim($buyerName));
        }
        if ($sellerTaxNo !== '') {
            $add('seller_tax_no', '销方税号（平台开票主体）', $sellerTaxNo, $p['seller_tax_no'] !== '' ? $p['seller_tax_no'] : '（没读到）', $p['seller_tax_no'] === strtoupper($sellerTaxNo));
        }

        return [! in_array(false, array_column($checks, 'ok'), true), $checks];
    }

    private static function cents(string $v): ?int
    {
        $v = str_replace([',', '¥', '￥', ' '], '', $v);
        if (preg_match('/^-?\d+(\.\d{1,2})?$/', $v) !== 1) {
            return null;
        }
        $neg = str_starts_with($v, '-');
        $v = ltrim($v, '-');
        [$i, $f] = array_pad(explode('.', $v, 2), 2, '');
        $c = (int) $i * 100 + (int) str_pad($f, 2, '0');

        return $neg ? -$c : $c;
    }

    private static function yuan(int $cents): string
    {
        return ($cents < 0 ? '-' : '').number_format(abs($cents) / 100, 2, '.', '');
    }
}
