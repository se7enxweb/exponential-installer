<?php

declare(strict_types=1);

namespace Exponential\Installer\Sign;

/**
 * minisign (https://jedisct1.github.io/minisign/) in PHP with sodium: verify for the installer, keygen and sign for
 * the release side. Files are byte compatible with the minisign tool (CI checks both directions).
 *
 * Public key:  base64("Ed" | key id[8] | public key[32])
 * Signature:   base64("ED" | key id[8] | Ed25519(BLAKE2b-512(file))[64]), then the trusted comment and
 *              base64(Ed25519(signature[64] | trusted comment))
 * Secret key (unencrypted, kdf "\0\0"): base64("Ed" | "\0\0" | "B2" | salt[32] | ops[8] | mem[8] |
 *              key id[8] | secret key[64] | BLAKE2b-256("Ed" | key id | secret key)[32])
 */
final class Minisign
{
    public static function available(): bool
    {
        return function_exists('sodium_crypto_sign_verify_detached');
    }

    /** @return array{id:string,key:string} */
    public static function parsePublicKey(string $text): array
    {
        $line = self::payloadLine($text);
        $raw = base64_decode($line, true);
        if ($raw === false || strlen($raw) !== 42 || substr($raw, 0, 2) !== 'Ed') {
            throw new SignatureError('Not a minisign public key');
        }
        return ['id' => substr($raw, 2, 8), 'key' => substr($raw, 10, 32)];
    }

    public static function keyIdHex(string $publicKeyText): string
    {
        return strtoupper(bin2hex(strrev(self::parsePublicKey($publicKeyText)['id'])));
    }

    /**
     * Verifies $data against a .minisig text. Returns the trusted comment.
     *
     * @throws SignatureError
     */
    public static function verify(string $data, string $signatureText, string $publicKeyText): string
    {
        if (!self::available()) {
            throw new SignatureError('PHP has no sodium extension to check signatures');
        }
        $pk = self::parsePublicKey($publicKeyText);
        $lines = preg_split('/\R/', trim($signatureText)) ?: [];
        if (count($lines) < 4 || !str_starts_with($lines[0], 'untrusted comment:') || !str_starts_with($lines[2], 'trusted comment: ')) {
            throw new SignatureError('Malformed signature file');
        }
        $sig = base64_decode(trim($lines[1]), true);
        $global = base64_decode(trim($lines[3]), true);
        $trusted = substr($lines[2], strlen('trusted comment: '));
        if ($sig === false || strlen($sig) !== 74 || $global === false || strlen($global) !== 64) {
            throw new SignatureError('Malformed signature');
        }
        $alg = substr($sig, 0, 2);
        if (!hash_equals($pk['id'], substr($sig, 2, 8))) {
            throw new SignatureError('Signed with a different key (key id mismatch)');
        }
        $message = match ($alg) {
            'ED' => sodium_crypto_generichash($data, '', 64),
            'Ed' => $data,
            default => throw new SignatureError('Unknown signature algorithm'),
        };
        if (!sodium_crypto_sign_verify_detached(substr($sig, 10, 64), $message, $pk['key'])) {
            throw new SignatureError('Signature does not match the data');
        }
        if (!sodium_crypto_sign_verify_detached($global, substr($sig, 10, 64) . $trusted, $pk['key'])) {
            throw new SignatureError('Trusted comment signature does not match');
        }
        return $trusted;
    }

    /** @return array{public:string,secret:string,id:string} files' texts; the secret key is unencrypted */
    public static function generate(string $comment = 'Exponential Installer release key'): array
    {
        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);
        $id = random_bytes(8);
        $checksum = sodium_crypto_generichash('Ed' . $id . $sk, '', 32);
        $secret = 'Ed' . "\0\0" . 'B2' . str_repeat("\0", 32) . str_repeat("\0", 8) . str_repeat("\0", 8) . $id . $sk . $checksum;
        $hex = strtoupper(bin2hex(strrev($id)));
        return [
            'public' => "untrusted comment: minisign public key $hex\n" . base64_encode('Ed' . $id . $pk) . "\n",
            'secret' => "untrusted comment: $comment (unencrypted; keep 0600)\n" . base64_encode($secret) . "\n",
            'id' => $hex,
        ];
    }

    public static function sign(string $data, string $secretKeyText, string $trustedComment, string $untrustedComment = 'signature from the Exponential Installer release key'): string
    {
        $raw = base64_decode(self::payloadLine($secretKeyText), true);
        if ($raw === false || strlen($raw) !== 158 || substr($raw, 0, 2) !== 'Ed') {
            throw new SignatureError('Not a minisign secret key');
        }
        if (substr($raw, 2, 2) !== "\0\0") {
            throw new SignatureError('Encrypted secret keys are signed with the minisign tool');
        }
        $id = substr($raw, 54, 8);
        $sk = substr($raw, 62, 64);
        if (!hash_equals(substr($raw, 126, 32), sodium_crypto_generichash('Ed' . $id . $sk, '', 32))) {
            throw new SignatureError('Secret key checksum mismatch');
        }
        if (str_contains($trustedComment, "\n")) {
            throw new SignatureError('The trusted comment is one line');
        }
        $sig = sodium_crypto_sign_detached(sodium_crypto_generichash($data, '', 64), $sk);
        $global = sodium_crypto_sign_detached($sig . $trustedComment, $sk);
        return "untrusted comment: $untrustedComment\n" . base64_encode('ED' . $id . $sig) . "\ntrusted comment: $trustedComment\n" . base64_encode($global) . "\n";
    }

    private static function payloadLine(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', trim($text)) ?: []), fn ($l) => $l !== ''));
        if ($lines === []) {
            throw new SignatureError('Empty key');
        }
        return str_starts_with($lines[0], 'untrusted comment:') ? ($lines[1] ?? '') : $lines[0];
    }
}
