<?php

declare(strict_types=1);

namespace App\Secrets;

use DateTimeImmutable;
use DateTimeZone;
use TheVosCache\McpSuite\Common\Support\AtomicFile;

/**
 * The token store: `<home>/secrets.json`, every value encrypted with libsodium XChaCha20-Poly1305 (the entry's name
 * as additional data, so a value moved to another name does not decrypt), written atomically with mode 0600. The key
 * is 32 random bytes in `<home>/secret.key` (0600), made by the first secret set, never over secrets that need an
 * older key. Only the service uses it; a value is never logged or sent to a management client.
 */
final class SecretStore
{
    private ?string $key = null;

    public function __construct(private readonly string $path, private readonly string $keyPath) {}

    public static function checkName(string $name): void
    {
        throw_if(preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]*$/', $name) !== 1, SecretProblem::class, "'{$name}' cannot be a secret name: letters, digits, _, . and -.");
    }

    public function set(string $name, string $value): void
    {
        self::checkName($name);
        throw_if($value === '', SecretProblem::class, "The secret {$name} cannot be empty; forget it instead.");
        $key = $this->writingKey();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, $name, $nonce, $key);

        $secrets = $this->read();
        $secrets[$name] = [
            'nonce' => base64_encode($nonce),
            'value' => base64_encode($cipher),
            'set_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
        ];
        $this->write($secrets);
    }

    public function forget(string $name): bool
    {
        $secrets = $this->read();
        if (! isset($secrets[$name])) {
            return false;
        }
        unset($secrets[$name]);
        $this->write($secrets);

        return true;
    }

    /** The value, or null when it is not set or cannot be read (another key). */
    public function get(string $name): ?string
    {
        $entry = $this->read()[$name] ?? null;
        $key = $this->key();
        if ($entry === null || $key === null) {
            return null;
        }
        $nonce = base64_decode($entry['nonce'], true);
        $cipher = base64_decode($entry['value'], true);
        if ($nonce === false || $cipher === false || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }
        $value = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($cipher, $name, $nonce, $key);

        return $value === false ? null : $value;
    }

    public function has(string $name): bool
    {
        return isset($this->read()[$name]);
    }

    /**
     * Names, when they were set, and the last four characters (only for values of 8 or more characters).
     *
     * @return list<array{name: string, set_at: string, last4: string|null, readable: bool}>
     */
    public function list(): array
    {
        $list = [];
        $secrets = $this->read();
        ksort($secrets);
        foreach ($secrets as $name => $entry) {
            $value = $this->get($name);
            $list[] = [
                'name' => $name,
                'set_at' => $entry['set_at'],
                'last4' => $value !== null && mb_strlen($value) >= 8 ? '…'.mb_substr($value, -4) : null,
                'readable' => $value !== null,
            ];
            if ($value !== null) {
                sodium_memzero($value);
            }
        }

        return $list;
    }

    /** Wipes the key from memory (when the service stops). */
    public function wipe(): void
    {
        if ($this->key !== null) {
            sodium_memzero($this->key);
        }
        $this->key = null;
    }

    /** The key, when there is one. */
    private function key(): ?string
    {
        if ($this->key !== null) {
            return $this->key;
        }
        if (! is_file($this->keyPath)) {
            return null;
        }
        $key = base64_decode(trim((string) file_get_contents($this->keyPath)), true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new SecretProblem("{$this->keyPath} is not a key mcp-gateway made. Put the right one back, or move it away and forget the secrets.");
        }

        return $this->key = $key;
    }

    /** The key to write with: made with the first secret, never over secrets that need an older key. */
    private function writingKey(): string
    {
        $key = $this->key();
        if ($key !== null) {
            return $key;
        }
        throw_if($this->read() !== [], SecretProblem::class, 'secret.key is gone, and secrets.json holds secrets made with it. Put the key back, or forget those secrets (mcp-gateway secret:forget <name>) before setting new ones.');
        $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
        AtomicFile::write($this->keyPath, base64_encode($key)."\n", 0600);

        return $this->key = $key;
    }

    /**
     * @return array<string, array{nonce: string, value: string, set_at: string}>
     */
    private function read(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($this->path), true);
        $secrets = is_array($data) && is_array($data['secrets'] ?? null) ? $data['secrets'] : [];
        $valid = [];
        foreach ($secrets as $name => $entry) {
            if (is_array($entry) && is_string($entry['nonce'] ?? null) && is_string($entry['value'] ?? null)) {
                $valid[(string) $name] = ['nonce' => $entry['nonce'], 'value' => $entry['value'], 'set_at' => (string) ($entry['set_at'] ?? '')];
            }
        }

        return $valid;
    }

    /**
     * @param  array<string, array{nonce: string, value: string, set_at: string}>  $secrets
     */
    private function write(array $secrets): void
    {
        ksort($secrets);
        AtomicFile::write($this->path, (string) json_encode(['version' => 1, 'secrets' => $secrets], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n", 0600);
    }
}
