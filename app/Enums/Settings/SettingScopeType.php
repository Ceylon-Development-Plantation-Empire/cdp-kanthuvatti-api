<?php

namespace App\Enums\Settings;

enum SettingScopeType: string
{
    case Global = 'global';
    case Branch = 'branch';
    case Product = 'product';
    case Group = 'group';
}
