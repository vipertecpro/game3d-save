# game3d-save

Save slots for games made with game3d: versioned, checksummed, migrated as
the game changes, and recovered when a slot is damaged. PHP only, MIT.

```php
use Vipertecpro\Game3dSave\Save;

Save::schema(2)->migrate(1, fn (array $d) => ['coins' => $d['gold']]);

Save::slot('main')->write(['level' => 3, 'coins' => 120]);
$loaded = Save::slot('main')->load();     // ->status, ->data, ->savedAt

Save::autosave('main', fn () => $this->state(), minSeconds: 2);
Save::touch('main');                      // at most once every 2 s
Save::flush();                            // what waits, now
```

In a scene, `->checkpoint('main')` saves from the engine: in a command list
(a finish line's contact rule) it needs no round trip of its own.

- **Where:** `storage/app/game3d-save`, the app's own files on the phone.
- **Safe writes:** a temporary file renamed into place; the slot before it is kept as `<slot>.bak`.
- **Damage:** a slot cut short or edited (its checksum fails) loads its backup: `Recovered`. With both damaged it is `Corrupt`, kept as `<slot>.corrupt`.
- **Versions:** `schema()` is the data version now; each `migrate($from, $up)` step runs on load. A slot from a newer game is read (`Newer`) and never written over.
- **Not a lock:** the checksum finds damage; it does not stop players editing their own saves.
