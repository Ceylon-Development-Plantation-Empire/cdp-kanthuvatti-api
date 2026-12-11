<?php

namespace App\Http\Controllers\V1;

use App\Http\Controllers\Controller;
use App\Services\Settings\SettingResolver;
use App\Traits\ActivityLogTrait;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Validator;

class SettingController extends Controller implements HasMiddleware
{
    use ActivityLogTrait, ApiResponse;

    public static function middleware(): array
    {
        return [new Middleware('permission:settings.manage')];
    }

    public function index(SettingResolver $settings)
    {
        return $this->success(collect(SettingResolver::definitions())->map(fn (array $d, string $key) => [
            'key' => $key, 'value' => $settings->get($key), 'default' => $d[0], 'rules' => $d[1],
        ])->values(), 'Settings retrieved');
    }

    public function update(Request $request, SettingResolver $settings, string $key)
    {
        $definition = SettingResolver::definitions()[$key] ?? abort(404, 'Setting not found');
        $rules = ['value' => ['present', ...$definition[1]]] + (isset($definition[2]) ? ['value.*' => $definition[2]] : []);
        $value = Validator::make($request->only('value'), $rules)->validate()['value'];
        $old = $settings->get($key);
        $settings->set($key, $value, $request->user()->id);
        $this->logActivity('UPDATE', 'Setting', "Changed setting: {$key}", ['key' => $key, 'old' => $old, 'new' => $value]);

        return $this->success(['key' => $key, 'value' => $value], 'Setting saved');
    }
}
