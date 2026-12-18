<?php

declare(strict_types=1);

use App\Gateway\Server\ServiceState;
use TheVosCache\McpSuite\Common\Secrets\SecretProblem;
use TheVosCache\McpSuite\Common\Secrets\SecretStore;

// The store itself is the common package's (tested there); this checks how the gateway sets it up.

it('keeps the gateway\'s secrets in its home with the common package\'s store', function (): void {
    $secrets = app(ServiceState::class)->secrets;

    $secrets->set('search', 'tw_live_abc123');

    expect($secrets)->toBeInstanceOf(SecretStore::class)
        ->and(file_exists($this->home.'/secrets.json'))->toBeTrue()
        ->and(file_exists($this->home.'/secret.key'))->toBeTrue()
        ->and(SecretStore::inFolder($this->home)->get('search'))->toBe('tw_live_abc123');
});

it('reads the secrets an earlier gateway wrote', function (): void {
    // secrets.json and secret.key as the gateway's own store wrote them before 0.3.0: the same format.
    $key = sodium_crypto_aead_xchacha20poly1305_ietf_keygen();
    $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
    file_put_contents($this->home.'/secret.key', base64_encode($key)."\n");
    file_put_contents($this->home.'/secrets.json', json_encode(['version' => 1, 'secrets' => ['search' => [
        'nonce' => base64_encode($nonce),
        'value' => base64_encode(sodium_crypto_aead_xchacha20poly1305_ietf_encrypt('tw_live_abc123', 'search', $nonce, $key)),
        'set_at' => '2026-12-16T09:00:00Z',
    ]]]));

    expect(app(ServiceState::class)->secrets->get('search'))->toBe('tw_live_abc123');
});

it('names the gateway and its forget command when the key is gone', function (): void {
    $secrets = app(ServiceState::class)->secrets;
    $secrets->set('search', 'tw_live_abc123');
    unlink($this->home.'/secret.key');
    $secrets->wipe();

    expect(fn () => $secrets->set('other', 'x'))
        ->toThrow(SecretProblem::class, 'forget those secrets (mcp-gateway secret:forget <name>) before setting new ones');
});
