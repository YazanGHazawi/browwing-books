<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Session;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $headerLocale = $request->header('Accept-Language');
        $parsedHeader = null;
        if (is_string($headerLocale) && trim($headerLocale) !== '') {
            $primary = strtolower(substr(trim(explode(',', $headerLocale)[0]), 0, 2));
            if (in_array($primary, ['ar', 'en'], true)) {
                $parsedHeader = $primary;
            }
        }

        $sessionLocale = $request->hasSession() ? Session::get('locale') : null;
        $locale = $request->query('lang')
            ?? $parsedHeader
            ?? $sessionLocale
            ?? config('app.locale', 'ar');

        if (! in_array($locale, ['ar', 'en'], true)) {
            $locale = 'ar';
        }

        if ($request->hasSession()) {
            Session::put('locale', $locale);
        }
        App::setLocale($locale);

        return $next($request);
    }
}
