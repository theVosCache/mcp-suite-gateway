<?php

declare(strict_types=1);

use App\Gateway\Config\ConfigStore;
use App\Gateway\Config\GatewayConfig;
use App\Gateway\Config\ServerConfig;

it('starts empty without a file, and writes config.yaml privately and atomically', function (): void {
    $store = new ConfigStore($this->home.'/config.yaml');

    expect($store->current()->servers)->toBe([]);

    $store->save($store->current()->withServer(ServerConfig::fromArray('aibus', ['type' => 'stdio', 'command' => '/bin/aibus'])));

    clearstatcache();
    expect(fileperms($this->home.'/config.yaml') & 0777)->toBe(0600)
        ->and(file_get_contents($this->home.'/config.yaml'))->toContain("aibus:\n")
        ->and((new ConfigStore($this->home.'/config.yaml'))->current()->servers)->toHaveKey('aibus');
});

it('picks up a hand edit, and says when it changed', function (): void {
    $path = $this->home.'/config.yaml';
    $store = new ConfigStore($path);
    $store->save(new GatewayConfig);

    file_put_contents($path, "servers:\n  aibus:\n    type: stdio\n    command: /bin/aibus\n");
    touch($path, time() + 2);

    expect($store->refresh())->toBeTrue()
        ->and($store->current()->servers)->toHaveKey('aibus')
        ->and($store->refresh())->toBeFalse();
});

it('keeps the last good config when a hand edit is broken, and says what is wrong', function (string $content, string $problem): void {
    $path = $this->home.'/config.yaml';
    $store = new ConfigStore($path);
    $store->save((new GatewayConfig)->withServer(ServerConfig::fromArray('aibus', ['type' => 'stdio', 'command' => '/bin/aibus'])));

    file_put_contents($path, $content);
    touch($path, time() + 2);
    $store->refresh();

    expect($store->current()->servers)->toHaveKey('aibus')
        ->and($store->problem())->toContain($problem);

    file_put_contents($path, "servers: {}\n");
    touch($path, time() + 4);
    $store->refresh();

    expect($store->problem())->toBeNull()->and($store->current()->servers)->toBe([]);
})->with([
    'not YAML' => ["servers: [\n", 'config.yaml is not valid YAML'],
    'a bad server' => ["servers:\n  aibus:\n    type: nope\n", "Server 'aibus' needs a type: stdio or http."],
    'not a mapping' => ["- a\n- b\n", 'config.yaml holds no servers and profiles'],
]);
