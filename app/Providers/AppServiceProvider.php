<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $tooManyAttemptsResponse = function (Request $request, array $headers) {
            $isAr = app()->getLocale() === 'ar'
                || str_starts_with(strtolower((string) $request->header('Accept-Language', '')), 'ar');
            $msg = $isAr
                ? 'لقد تجاوزت الحد المسموح من المحاولات، يرجى الانتظار قليلاً ثم المحاولة مجدداً.'
                : 'Too many attempts. Please wait a moment before trying again.';

            return response()->json([
                'message' => $msg,
                'errors'  => ['otp' => [$msg]],
            ], 429, $headers);
        };

        RateLimiter::for('otp-send', function (Request $request) use ($tooManyAttemptsResponse) {
            $phone = preg_replace('/\s+/', '', trim((string) $request->input('phone', ''))) ?? '';
            return [
                Limit::perMinute(5)->by('otp-send-ip:' . $request->ip())->response($tooManyAttemptsResponse),
                Limit::perMinutes(10, 5)->by('otp-send-phone:' . $phone)->response($tooManyAttemptsResponse),
            ];
        });

        RateLimiter::for('otp-verify', function (Request $request) use ($tooManyAttemptsResponse) {
            $phone = preg_replace('/\s+/', '', trim((string) $request->input('phone', ''))) ?? '';
            return [
                Limit::perMinute(10)->by('otp-verify-ip:' . $request->ip())->response($tooManyAttemptsResponse),
                Limit::perMinute(10)->by('otp-verify-phone:' . $phone)->response($tooManyAttemptsResponse),
            ];
        });

        RateLimiter::for('auth-login', function (Request $request) use ($tooManyAttemptsResponse) {
            $phone = preg_replace('/\s+/', '', trim((string) $request->input('phone', ''))) ?? '';
            return [
                Limit::perMinute(10)->by('login:' . $request->ip() . '|' . $phone)->response($tooManyAttemptsResponse),
            ];
        });
    }
}
