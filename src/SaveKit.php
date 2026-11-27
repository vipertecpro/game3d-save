<?php

namespace Vipertecpro\Game3dSave;

use Closure;
use Vipertecpro\Game3d\Kit;
use Vipertecpro\Game3d\Scene;

/**
 * The save add-on's kit: a `checkpoint()` builder on every scene, so a
 * command list (a level's finish line, a contact rule) can save from the
 * engine with no round trip of its own.
 *
 *     ->body('flag', options: ['onContact' => ['player' => [['cmd' => 'emit', 'name' => 'kit.save.checkpoint', 'data' => ['slot' => 'main']]]]])
 *     ->checkpoint('main')   // or now, from PHP
 */
final class SaveKit implements Kit
{
    /** @param  SaveManager|Closure(): SaveManager  $saves  the manager, or how to find it when a checkpoint comes (the app's, however often it is rebuilt) */
    public function __construct(private readonly SaveManager|Closure $saves) {}

    private function saves(): SaveManager
    {
        return $this->saves instanceof SaveManager ? $this->saves : ($this->saves)();
    }

    public function name(): string
    {
        return 'save';
    }

    public function register(): void
    {
        Scene::macro('checkpoint', function (string $slot = 'main', array $data = []): Scene {
            /** @var Scene $this */
            return $this->emit('kit.save.checkpoint', ['slot' => $slot] + ($data === [] ? [] : ['data' => $data]));
        });
    }

    public function events(): array
    {
        return ['checkpoint' => 'a scene asked to save a slot now (its data, or its autosave)'];
    }

    public function handle(string $event, array $data): void
    {
        if ($event === 'checkpoint') {
            $this->saves()->checkpoint(is_string($data['slot'] ?? null) ? $data['slot'] : 'main', is_array($data['data'] ?? null) ? $data['data'] : null);
        }
    }
}
