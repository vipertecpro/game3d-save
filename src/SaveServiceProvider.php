<?php

namespace Vipertecpro\Game3dSave;

use Illuminate\Support\ServiceProvider;
use Vipertecpro\Game3d\Facades\Game3d;

/** One SaveManager for the app, writing under storage/app/game3d-save; its kit registered with game3d. */
final class SaveServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SaveManager::class, fn (): SaveManager => new SaveManager(new FileStore(storage_path('app/game3d-save'))));
    }

    public function boot(): void
    {
        // Found when a checkpoint comes, so the kit never holds a manager of an app rebuilt since.
        Game3d::kit(new SaveKit(fn (): SaveManager => $this->app->make(SaveManager::class)));
    }
}
