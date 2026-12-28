<?php

declare(strict_types=1);

use App\Gateway\SessionName;

it('makes one short, plain line of what an AI wrote', function (mixed $given, ?string $name): void {
    expect(SessionName::clean($given))->toBe($name);
})->with([
    'plain' => ['LAN-1200: order mapping', 'LAN-1200: order mapping'],
    'line breaks and tabs' => ["  fix\n\nthe\ttests ", 'fix the tests'],
    'escape codes' => ["\e[31mred\e[0m \e]0;title\x07name", 'red name'],
    'control characters' => ["a\x00b\x7Fc\u{202E}d", 'a b c d'],
    'emoji' => ["🚀 Release\u{FE0F} 0.4.0 👍🏽", 'Release 0.4.0'],
    'accents stay' => ['Geïmporteerde orders', 'Geïmporteerde orders'],
    'an accent apart from its letter' => ["Bestellingen Belgie\u{0308}", 'Bestellingen België'],
    'marks without a width' => ["\u{0E17}\u{0E35}\u{0E48}", "\u{0E17}"],
    'too long' => [str_repeat('a', 200), str_repeat('a', 39).'…'],
    'wide characters count double' => [str_repeat('界', 50), str_repeat('界', 19).'…'],
    'broken UTF-8' => ["caf\xE9 work", 'caf? work'],
    'only spaces' => [" \n ", null],
    'only emoji' => ['🚀', null],
    'not a text' => [['a'], null],
    'nothing' => [null, null],
]);

it('titles a session by its name, else its folder and id, else its client and id', function (array $session, string $title): void {
    expect(SessionName::title($session))->toBe($title);
})->with([
    'name' => [['id' => 's-1', 'name' => 'Orders', 'folder' => '/code/shop', 'client' => 'codex'], 'Orders'],
    'folder' => [['id' => 's-1', 'name' => null, 'folder' => '/code/shop', 'client' => 'codex'], 'shop · s-1'],
    'client' => [['id' => 's-1', 'name' => null, 'folder' => null, 'client' => 'codex'], 'codex · s-1'],
    'an older service' => [['id' => 's-1'], '? · s-1'],
]);
