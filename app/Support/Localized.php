<?php

namespace App\Support;

/** Picks the Tamil or English version of a name, falling back to whichever exists. */
class Localized
{
    public static function name(?object $row): ?string
    {
        if (! $row) {
            return null;
        }

        return app()->getLocale() === 'ta' ? ($row->name_ta ?: $row->name_en) : ($row->name_en ?: $row->name_ta);
    }
}
