<?php

namespace Vipertecpro\Game3dSave;

use Illuminate\Support\Facades\Facade;

/**
 * @method static Slot slot(string $name = 'main')
 * @method static list<string> slots()
 * @method static SaveManager schema(int $version)
 * @method static SaveManager migrate(int $from, \Closure $up)
 * @method static SaveManager autosave(string $slot, \Closure $state, float $minSeconds = 2.0)
 * @method static void touch(string $slot)
 * @method static void flush()
 *
 * @see SaveManager
 */
final class Save extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return SaveManager::class;
    }
}
