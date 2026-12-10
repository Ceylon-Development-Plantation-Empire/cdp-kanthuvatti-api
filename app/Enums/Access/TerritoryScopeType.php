<?php

namespace App\Enums\Access;

enum TerritoryScopeType: string
{
    case Branch = 'branch';
    case Region = 'region';
    case Zonal = 'zonal';
    case Province = 'province';
    case All = 'all';
}
