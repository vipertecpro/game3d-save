<?php

use Vipertecpro\Game3d\Doctor;
use Vipertecpro\Game3d\DoctorLevel;
use Vipertecpro\Game3d\Game3d;
use Vipertecpro\Game3d\KitRegistry;
use Vipertecpro\Game3d\Scene;
use Vipertecpro\Game3dSave\FileStore;
use Vipertecpro\Game3dSave\SaveKit;
use Vipertecpro\Game3dSave\SaveManager;

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/game3d-save-kit-'.bin2hex(random_bytes(6));
    mkdir($this->dir);
    $this->saves = new SaveManager(new FileStore($this->dir));
    KitRegistry::add(new SaveKit($this->saves));
});

it('registers as the kit `save` and gives every scene a checkpoint() that the engine sends back', function () {
    $commands = (new Scene(new Game3d, 'w'))->checkpoint('main', ['level' => 2])->checkpoint()->toArray();

    expect(KitRegistry::all())->toHaveKey('save')
        ->and($commands)->toBe([
            ['cmd' => 'emit', 'name' => 'kit.save.checkpoint', 'data' => ['slot' => 'main', 'data' => ['level' => 2]]],
            ['cmd' => 'emit', 'name' => 'kit.save.checkpoint', 'data' => ['slot' => 'main']],
        ]);
});

it('saves when a checkpoint comes back: its data, or the slot\'s autosave', function () {
    // The registry keeps the first SaveKit it was given (one per app), so this test's own.
    $kit = new SaveKit($this->saves);
    $kit->handle('checkpoint', ['slot' => 'main', 'data' => ['level' => 2]]);
    $first = $this->saves->slot('main')->load()->data;
    $this->saves->autosave('settings', fn (): array => ['music' => false], minSeconds: 0);
    $kit->handle('checkpoint', ['slot' => 'settings']);

    expect($first)->toBe(['level' => 2])->and($this->saves->slot('settings')->load()->data)->toBe(['music' => false]);
});

it('is listed by game3d:doctor as an add-on with its kit', function () {
    $app = $this->dir.'/app';
    mkdir($app.'/vendor/composer', 0777, true);
    file_put_contents($app.'/vendor/composer/installed.json', json_encode(['packages' => [[
        'name' => 'vipertecpro/game3d-save', 'version' => '0.1.0',
        'require' => ['vipertecpro/game3d' => '0.1.0'],
        'extra' => ['game3d' => ['kit' => SaveKit::class]],
    ]]]));

    $findings = (new Doctor($app, $app, [], [], false, ['vipertecpro/game3d' => '0.1.0']))->findings(['addons']);
    $listed = array_filter($findings, fn ($f) => str_contains($f->message, 'vipertecpro/game3d-save') && $f->level === DoctorLevel::Ok);

    expect($listed)->not->toBeEmpty();
});
