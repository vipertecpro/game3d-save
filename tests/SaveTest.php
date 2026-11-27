<?php

use Vipertecpro\Game3dSave\FileStore;
use Vipertecpro\Game3dSave\SaveManager;
use Vipertecpro\Game3dSave\SaveStatus;

function saveFolder(): string
{
    $dir = sys_get_temp_dir().'/game3d-save-'.bin2hex(random_bytes(6));
    mkdir($dir);

    return $dir;
}

beforeEach(function () {
    $this->dir = saveFolder();
    $this->now = 1_000_000.0;
    $this->saves = new SaveManager(new FileStore($this->dir), fn (): float => $this->now);
});

afterEach(function () {
    foreach (glob($this->dir.'/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->dir);
});

it('writes a slot and reads it back as it was, with when', function () {
    $this->saves->slot('main')->write(['level' => 3, 'coins' => 120, 'name' => 'Ásta', 'speed' => 1.0]);

    $loaded = $this->saves->slot('main')->load();

    expect($loaded->status)->toBe(SaveStatus::Ok)
        ->and($loaded->data)->toBe(['level' => 3, 'coins' => 120, 'name' => 'Ásta', 'speed' => 1.0])
        ->and($loaded->savedAt)->toBe(1_000_000)
        ->and($this->saves->slots())->toBe(['main']);
});

it('says a slot never written is missing', function () {
    expect($this->saves->slot('nope')->load()->status)->toBe(SaveStatus::Missing)
        ->and($this->saves->slot('nope')->exists())->toBeFalse();
});

it('migrates an older slot through every step to the schema now', function () {
    $this->saves->slot('main')->write(['gold' => 5]);
    $this->saves->schema(3)
        ->migrate(1, fn (array $d): array => ['coins' => $d['gold']])
        ->migrate(2, fn (array $d): array => $d + ['gems' => 0]);

    $loaded = $this->saves->slot('main')->load();

    expect($loaded->data)->toBe(['coins' => 5, 'gems' => 0])->and($loaded->schema)->toBe(3);
});

it('refuses a schema step it was never given, loudly', function () {
    $this->saves->slot('main')->write(['gold' => 5]);
    $this->saves->schema(2);

    $this->saves->slot('main')->load();
})->throws(LogicException::class, "no migration of 'main' from schema 1 to 2");

it('loads the copy before the last write when the slot is cut short', function () {
    $this->saves->slot('main')->write(['level' => 1]);
    $this->saves->slot('main')->write(['level' => 2]);
    file_put_contents($this->dir.'/main', substr((string) file_get_contents($this->dir.'/main'), 0, 20));

    $loaded = $this->saves->slot('main')->load();

    expect($loaded->status)->toBe(SaveStatus::Recovered)->and($loaded->data)->toBe(['level' => 1]);
});

it('finds a slot edited by hand (its checksum no longer holds) and recovers the one before', function () {
    $this->saves->slot('main')->write(['coins' => 10]);
    $this->saves->slot('main')->write(['coins' => 20]);
    file_put_contents($this->dir.'/main', str_replace('20', '99999', (string) file_get_contents($this->dir.'/main')));

    expect($this->saves->slot('main')->load()->data)->toBe(['coins' => 10]);
});

it('keeps a slot damaged past recovery aside and loads nothing', function () {
    $this->saves->slot('main')->write(['level' => 1]);
    $this->saves->slot('main')->write(['level' => 2]);
    file_put_contents($this->dir.'/main', '{broken');
    file_put_contents($this->dir.'/main.bak', 'also broken');

    $loaded = $this->saves->slot('main')->load();

    expect($loaded->status)->toBe(SaveStatus::Corrupt)->and($loaded->usable())->toBeFalse()
        ->and(file_exists($this->dir.'/main.corrupt'))->toBeTrue()
        ->and(file_exists($this->dir.'/main'))->toBeFalse();
});

it('reads a slot from a newer game version but never writes over it', function () {
    (new SaveManager(new FileStore($this->dir), fn (): float => $this->now))->schema(5)->slot('main')->write(['future' => true]);

    $loaded = $this->saves->slot('main')->load();
    $written = $this->saves->slot('main')->write(['past' => true]);

    expect($loaded->status)->toBe(SaveStatus::Newer)->and($loaded->data)->toBe(['future' => true])
        ->and($written->status)->toBe(SaveStatus::Newer)
        ->and($this->saves->schema(5)->slot('main')->load()->data)->toBe(['future' => true]);
});

it('autosaves at most once every few seconds, and a flush writes what waits', function () {
    $state = ['score' => 1];
    $this->saves->autosave('main', function () use (&$state): array {
        return $state;
    }, minSeconds: 2.0);

    $this->saves->touch('main');
    $state = ['score' => 2];
    $this->now += 0.5;
    $this->saves->touch('main');
    $early = $this->saves->slot('main')->load()->data;
    $this->saves->flush();

    expect($early)->toBe(['score' => 1])->and($this->saves->slot('main')->load()->data)->toBe(['score' => 2]);
});

it('deletes a slot with its backup', function () {
    $this->saves->slot('main')->write(['a' => 1]);
    $this->saves->slot('main')->write(['a' => 2]);
    $this->saves->slot('main')->delete();

    expect(glob($this->dir.'/*'))->toBe([]);
});

it('keeps a slot\'s schema and migrations to that slot: the game\'s never touch another\'s', function () {
    $this->saves->slot('economy')->write(['wallet' => ['coins' => 7]]);
    $this->saves->slot('main')->write(['gold' => 5]);
    $this->saves->schema(2)->migrate(1, fn (array $d): array => ['coins' => $d['gold']]);

    expect($this->saves->slot('main')->load()->data)->toBe(['coins' => 5])
        ->and($this->saves->slot('economy')->load()->data)->toBe(['wallet' => ['coins' => 7]]);
});

it('counts a damaged schema number as damage, not as a newer game', function () {
    $this->saves->slot('main')->write(['level' => 1]);
    $this->saves->slot('main')->write(['level' => 2]);
    file_put_contents($this->dir.'/main', str_replace('"schema":1', '"schema":9', (string) file_get_contents($this->dir.'/main')));

    $loaded = $this->saves->slot('main')->load();

    expect($loaded->status)->toBe(SaveStatus::Recovered)->and($loaded->data)->toBe(['level' => 1]);
});

it('never writes over a newer game\'s backup when the slot itself is damaged', function () {
    $newer = (new SaveManager(new FileStore($this->dir), fn (): float => $this->now))->schema(5);
    $newer->slot('main')->write(['v' => 1]);
    $newer->slot('main')->write(['v' => 2]);
    file_put_contents($this->dir.'/main', 'damaged');

    $this->saves->slot('main')->write(['old' => true]);
    $this->saves->slot('main')->write(['old' => true]);

    expect($newer->slot('main')->load()->data)->toBe(['v' => 1]);
});

it('refuses a slot name that is not a plain name', function (string $name) {
    $this->saves->slot($name);
})->with(['main.bak', '../etc', '', 'a b'])->throws(InvalidArgumentException::class);

it('autosaves when the clock is set back rather than waiting for it to catch up', function () {
    $state = ['score' => 1];
    $this->saves->autosave('main', function () use (&$state): array {
        return $state;
    }, minSeconds: 2.0);
    $this->saves->touch('main');
    $state = ['score' => 2];
    $this->now -= 3600;
    $this->saves->touch('main');

    expect($this->saves->slot('main')->load()->data)->toBe(['score' => 2]);
});
