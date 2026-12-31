<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Support\Options;

/** The choices of every dropdown. Any signed-in user may read them: they hold no records. */
class OptionsController extends Controller
{
    public function index()
    {
        return response()->json(['status' => 'success', 'data' => Options::all()]);
    }
}
