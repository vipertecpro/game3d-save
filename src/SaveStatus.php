<?php

namespace Vipertecpro\Game3dSave;

/** How a slot loaded. */
enum SaveStatus: string
{
    /** Read as written (and migrated to the current schema if it was older). */
    case Ok = 'ok';

    /** Never written, or deleted. */
    case Missing = 'missing';

    /** The slot was damaged; the copy before the last write was read instead. */
    case Recovered = 'recovered';

    /** Both the slot and its backup were damaged: kept aside as `<slot>.corrupt`, nothing loaded. */
    case Corrupt = 'corrupt';

    /** Written by a newer version of the game: read, but never overwritten by this one. */
    case Newer = 'newer';
}
