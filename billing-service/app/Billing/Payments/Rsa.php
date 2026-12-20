<?php

namespace App\Billing\Payments;

use OpenSSLAsymmetricKey;

/** RSA 密钥的识别与签名。用户粘贴的内容可能带头尾行、可能只有中间那段，也可能是 PKCS#1 / PKCS#8，都认 */
final class Rsa
{
    public static function privateKey(#[\SensitiveParameter] string $raw): ?OpenSSLAsymmetricKey
    {
        $raw = trim(str_replace("\r", '', $raw));
        foreach (str_contains($raw, '-----BEGIN') ? [$raw] : [self::wrap($raw, 'PRIVATE KEY'), self::wrap($raw, 'RSA PRIVATE KEY')] as $pem) {
            $k = @openssl_pkey_get_private($pem);
            if ($k !== false && (openssl_pkey_get_details($k)['type'] ?? null) === OPENSSL_KEYTYPE_RSA) {
                return $k;
            }
        }
        while (openssl_error_string() !== false) {
        }

        return null;
    }

    public static function publicKey(string $raw): ?OpenSSLAsymmetricKey
    {
        $raw = trim(str_replace("\r", '', $raw));
        $k = str_contains($raw, 'CERTIFICATE') || str_contains($raw, 'PRIVATE KEY') ? false
            : @openssl_pkey_get_public(str_contains($raw, '-----BEGIN') ? $raw : self::wrap($raw, 'PUBLIC KEY'));
        while (openssl_error_string() !== false) {
        }

        return $k !== false && (openssl_pkey_get_details($k)['type'] ?? null) === OPENSSL_KEYTYPE_RSA ? $k : null;
    }

    /** 公钥指纹（比对「是不是把自己的公钥当成对方的填了」） */
    public static function publicPem(OpenSSLAsymmetricKey $k): string
    {
        return (string) (openssl_pkey_get_details($k)['key'] ?? '');
    }

    public static function sign(string $data, #[\SensitiveParameter] string $privateKey): string
    {
        $k = self::privateKey($privateKey);
        if ($k === null || ! openssl_sign($data, $sig, $k, OPENSSL_ALGO_SHA256)) {
            throw new ChannelException('BAD_PRIVATE_KEY', '商户私钥读不出来，请重新填写', true);
        }

        return base64_encode($sig);
    }

    public static function verify(string $data, string $signature, string $publicKey): bool
    {
        $k = self::publicKey($publicKey);
        $sig = base64_decode($signature, true);

        return $k !== null && $sig !== false && $sig !== '' && openssl_verify($data, $sig, $k, OPENSSL_ALGO_SHA256) === 1;
    }

    private static function wrap(string $body, string $label): string
    {
        return "-----BEGIN {$label}-----\n".chunk_split((string) preg_replace('/\s+/', '', $body), 64, "\n")."-----END {$label}-----\n";
    }
}
