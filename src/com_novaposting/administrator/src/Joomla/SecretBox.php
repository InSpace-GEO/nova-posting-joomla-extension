<?php

declare(strict_types=1);

namespace InSpace\Component\NovaPosting\Administrator\Joomla;

\defined('_JEXEC') or die;

/**
 * Encrypts the API token and webhook secret at rest with libsodium. The key is derived from the
 * site's own secret in configuration.php, so a database copy alone does not reveal them.
 * Changing that secret makes stored values unreadable; the admin then enters them again.
 */
final class SecretBox
{
    private const PREFIX = 'sbx1:';

    public function __construct(private readonly string $siteSecret)
    {
    }

    public static function available(): bool
    {
        return \function_exists('sodium_crypto_secretbox');
    }

    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key()));
    }

    public function open(string $sealed): ?string
    {
        if (strncmp($sealed, self::PREFIX, \strlen(self::PREFIX)) !== 0) {
            return null;
        }

        $raw = base64_decode(substr($sealed, \strlen(self::PREFIX)), true);

        if ($raw === false || \strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key()
        );

        return $plain === false ? null : $plain;
    }

    private function key(): string
    {
        if ($this->siteSecret === '') {
            throw new \RuntimeException('the site secret in configuration.php is empty');
        }

        return hash_hkdf('sha256', $this->siteSecret, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'novaposting-settings-v1');
    }
}
