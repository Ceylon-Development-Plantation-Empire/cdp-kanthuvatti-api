<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** English or Tamil, as chosen on screen. Also translates the message of every JSON reply. */
class SetLocale
{
    public function handle(Request $request, Closure $next)
    {
        $locale = str_starts_with(strtolower((string) $request->header('Accept-Language')), 'ta') ? 'ta' : 'en';
        app()->setLocale($locale);

        $response = $next($request);

        if ($locale === 'ta' && $response instanceof JsonResponse) {
            $data = $response->getData();
            if (is_object($data) && isset($data->message) && is_string($data->message)) {
                $data->message = __($data->message);
                $response->setData($data);
            }
        }

        return $response;
    }
}
