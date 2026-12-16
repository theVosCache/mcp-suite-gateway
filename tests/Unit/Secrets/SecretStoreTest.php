<?php

declare(strict_types=1);

use App\Secrets\SecretProblem;
use App\Secrets\SecretStore;

function store(string $home): SecretStore
{
    return new SecretStore($home.'/secrets.json', $home.'/secret.key');
}

it('creates its key with the first secret, and keeps every value encrypted in a private file', function (): void {
    $store = store($this->home);
    expect(file_exists($this->home.'/secret.key'))->toBeFalse();

    $store->set('traceway', 'tw_live_abc123');

    clearstatcache();
    $file = (string) file_get_contents($this->home.'/secrets.json');
    expect(fileperms($this->home.'/secret.key') & 0777)->toBe(0600)
        ->and(fileperms($this->home.'/secrets.json') & 0777)->toBe(0600)
        ->and($file)->not->toContain('tw_live_abc123')->not->toContain(base64_encode('tw_live_abc123'))
        ->and(store($this->home)->get('traceway'))->toBe('tw_live_abc123');
});

it('lists names, when they were set and the last four characters only', function (): void {
    $store = store($this->home);
    $store->set('traceway', 'tw_live_abc123');
    $store->set('short', 'abc');

    $list = $store->list();

    expect(array_column($list, 'name'))->toBe(['short', 'traceway'])
        ->and($list[1]['last4'])->toBe('…c123')
        ->and($list[0]['last4'])->toBeNull()
        ->and($list[1]['readable'])->toBeTrue()
        ->and(json_encode($list))->not->toContain('tw_live');
});

it('forgets a secret', function (): void {
    $store = store($this->home);
    $store->set('traceway', 'x1234');

    $store->forget('traceway');

    expect($store->get('traceway'))->toBeNull()->and($store->list())->toBe([]);
});

it('binds a value to its name: a value moved to another name does not decrypt', function (): void {
    $store = store($this->home);
    $store->set('a', 'value-a');
    $store->set('b', 'value-b');
    $data = json_decode((string) file_get_contents($this->home.'/secrets.json'), true);
    $data['secrets']['b'] = $data['secrets']['a'];
    file_put_contents($this->home.'/secrets.json', json_encode($data));

    expect(store($this->home)->get('b'))->toBeNull()
        ->and(store($this->home)->list()[1]['readable'])->toBeFalse();
});

it('never makes a new key over secrets that need the old one', function (): void {
    store($this->home)->set('traceway', 'tw_live_abc123');
    unlink($this->home.'/secret.key');
    $store = store($this->home);

    expect(fn () => $store->set('other', 'x'))->toThrow(SecretProblem::class, 'secret.key is gone')
        ->and(file_exists($this->home.'/secret.key'))->toBeFalse()
        ->and($store->list()[0])->toMatchArray(['name' => 'traceway', 'readable' => false])
        ->and($store->get('traceway'))->toBeNull();
});

it('refuses a name that is not a plain name', function (): void {
    store($this->home)->set('bad name', 'x');
})->throws(SecretProblem::class, "'bad name' cannot be a secret name");
