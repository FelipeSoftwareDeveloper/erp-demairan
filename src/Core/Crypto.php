<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Encryption at rest for secrets (integration keys, cookies) with AES-256-GCM.
 * The key comes from APP_KEY in .env, written as "base64:<32 random bytes>" (see `php erp key:generate`).
 * Ciphertext format: "v1:" . base64(iv[12] . tag[16] . ciphertext).
 * Changing APP_KEY makes every stored secret unreadable: generate new integration keys after that.
 */
final class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'v1:';

    private function __construct(private readonly string $key)
    {
    }

    /** Builds from the APP_KEY value. Throws when it is missing or malformed. */
    public static function fromKey(?string $appKey): self
    {
        $appKey = trim((string) $appKey);
        if (!str_starts_with($appKey, 'base64:')) {
            throw new RuntimeException('APP_KEY ausente ou inválida no .env. Gere uma com: php erp key:generate');
        }
        $raw = base64_decode(substr($appKey, 7), true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new RuntimeException('APP_KEY deve ter 32 bytes em base64. Gere uma com: php erp key:generate');
        }
        return new self($raw);
    }

    public static function fromEnv(): self
    {
        return self::fromKey(Env::get('APP_KEY'));
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(32));
    }

    /** $context is authenticated but not stored (binds a ciphertext to its purpose, e.g. a key_id). */
    public function encrypt(string $plain, string $context = ''): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
        if ($cipher === false) {
            throw new RuntimeException('Falha ao cifrar.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public function decrypt(string $payload, string $context = ''): string
    {
        if (!str_starts_with($payload, self::PREFIX)) {
            throw new RuntimeException('Formato de dado cifrado desconhecido.');
        }
        $raw = base64_decode(substr($payload, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 28) {
            throw new RuntimeException('Dado cifrado corrompido.');
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
        if ($plain === false) {
            throw new RuntimeException('Não foi possível decifrar (APP_KEY trocada ou dado adulterado).');
        }
        return $plain;
    }
}
