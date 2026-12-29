<?php

namespace App\Services;

use App\Models\OtpCode;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Hardened server-side OTP service:
 * - Generates cryptographically random 6-digit codes via `random_int`.
 * - Stores ONLY HMAC-SHA256 digests bound to `(phone, purpose, code)` + `APP_KEY`
 *   (never plaintext OTPs in the database).
 * - Never returns OTP codes in HTTP API responses (even in APP_DEBUG mode).
 * - Enforces server-side resend cooldowns, atomic brute-force attempt limits,
 *   temporary lockouts (committed even on error), single-use consumption, and
 *   mandatory hashed reset tokens.
 */
class OtpService
{
    /**
     * Unit-test-only delivery observer so automated tests can verify backend
     * delivery without leaking OTPs into API responses or plaintext DB rows.
     */
    public static ?Closure $testDeliveryObserver = null;

    public function expiresSeconds(): int
    {
        return max(60, (int) config('services.otp.expires_seconds', 300));
    }

    public function resendSeconds(): int
    {
        return max(15, (int) config('services.otp.resend_seconds', 60));
    }

    public function maxAttempts(): int
    {
        return max(3, (int) config('services.otp.max_attempts', 5));
    }

    public function lockoutSeconds(): int
    {
        return max(60, (int) config('services.otp.lockout_seconds', 900));
    }

    /**
     * Issues a new 6-digit OTP for `(phone, purpose)`, enforces lockout &
     * resend cooldown, persists ONLY its HMAC-SHA256 hash, and delivers the
     * plain code exclusively on the backend channel (never to the HTTP client).
     *
     * @return array{expires_in: int, resend_after: int}
     */
    public function issue(string $phone, string $purpose, ?string $ipAddress = null): array
    {
        $expiresSeconds = $this->expiresSeconds();
        $resendSeconds = $this->resendSeconds();
        $maxAttempts = $this->maxAttempts();

        $outcome = DB::transaction(function () use (
            $phone,
            $purpose,
            $ipAddress,
            $expiresSeconds,
            $resendSeconds,
            $maxAttempts
        ): array {
            $existing = OtpCode::where('phone', $phone)
                ->where('purpose', $purpose)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($existing !== null) {
                if ($existing->isLocked()) {
                    $retryAfter = max(1, (int) now()->diffInSeconds($existing->locked_until, false));
                    return ['status' => 'locked', 'retry_after' => $retryAfter];
                }

                $remainingCooldown = $existing->resendSecondsRemaining($resendSeconds);
                if ($remainingCooldown > 0) {
                    return ['status' => 'cooldown', 'retry_after' => $remainingCooldown];
                }
            }

            OtpCode::where('phone', $phone)
                ->where('purpose', $purpose)
                ->delete();

            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $now = now();

            OtpCode::create([
                'phone'        => $phone,
                'purpose'      => $purpose,
                'code'         => $this->hashOtp($phone, $purpose, $code),
                'attempts'     => 0,
                'max_attempts' => $maxAttempts,
                'locked_until' => null,
                'last_sent_at' => $now,
                'ip_address'   => $ipAddress,
                'expires_at'   => $now->copy()->addSeconds($expiresSeconds),
            ]);

            return ['status' => 'ok', 'code' => $code];
        });

        if ($outcome['status'] === 'locked') {
            $this->throwTooManyRequests((int) $outcome['retry_after'], locked: true);
        }
        if ($outcome['status'] === 'cooldown') {
            $this->throwTooManyRequests((int) $outcome['retry_after'], locked: false);
        }

        $this->deliverOnBackend($phone, $purpose, (string) $outcome['code'], $expiresSeconds);

        return [
            'expires_in'   => $expiresSeconds,
            'resend_after' => $resendSeconds,
        ];
    }

    /**
     * Verifies and immediately consumes a registration OTP (strictly single-use).
     * Failed attempt increments and lockouts commit before exceptions are thrown.
     */
    public function verifyAndConsumeRegistration(string $phone, string $plainOtp): void
    {
        $outcome = DB::transaction(function () use ($phone, $plainOtp): array {
            $check = $this->evaluateVerificationLocked($phone, OtpCode::PURPOSE_REGISTER, $plainOtp);
            if ($check['status'] !== 'ok') {
                return $check;
            }

            OtpCode::where('phone', $phone)
                ->where('purpose', OtpCode::PURPOSE_REGISTER)
                ->delete();

            return ['status' => 'ok'];
        });

        $this->throwIfVerificationFailed($outcome);
    }

    /**
     * Verifies a password-reset OTP and issues a single-use cryptographic
     * reset token (stored in DB strictly as its SHA-256 hash).
     */
    public function verifyPasswordResetOtp(string $phone, string $plainOtp): string
    {
        $outcome = DB::transaction(function () use ($phone, $plainOtp): array {
            $check = $this->evaluateVerificationLocked($phone, OtpCode::PURPOSE_PASSWORD_RESET, $plainOtp);
            if ($check['status'] !== 'ok') {
                return $check;
            }

            /** @var OtpCode $record */
            $record = $check['record'];
            $plainResetToken = bin2hex(random_bytes(32));
            $record->update([
                'reset_token' => $this->hashResetToken($plainResetToken),
                'verified_at' => now(),
                'expires_at'  => now()->addMinutes(10),
            ]);

            return ['status' => 'ok', 'reset_token' => $plainResetToken];
        });

        $this->throwIfVerificationFailed($outcome);

        return (string) $outcome['reset_token'];
    }

    /**
     * Atomically validates the verified OTP + mandatory hashed reset token and
     * consumes the record so it cannot be replayed.
     */
    public function consumePasswordReset(string $phone, string $plainOtp, string $plainResetToken): void
    {
        $trimmedToken = trim($plainResetToken);

        $outcome = DB::transaction(function () use ($phone, $plainOtp, $trimmedToken): array {
            $record = OtpCode::where('phone', $phone)
                ->where('purpose', OtpCode::PURPOSE_PASSWORD_RESET)
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if ($record === null) {
                return ['status' => 'invalid'];
            }

            if ($record->isLocked()) {
                $retryAfter = max(1, (int) now()->diffInSeconds($record->locked_until, false));
                return ['status' => 'locked', 'retry_after' => $retryAfter];
            }

            if (
                $record->isExpired() ||
                $record->verified_at === null ||
                $record->reset_token === null ||
                $trimmedToken === ''
            ) {
                return ['status' => 'invalid'];
            }

            $expectedOtpHash = $this->hashOtp($phone, OtpCode::PURPOSE_PASSWORD_RESET, $plainOtp);
            $expectedTokenHash = $this->hashResetToken($trimmedToken);

            if (
                ! hash_equals((string) $record->code, $expectedOtpHash) ||
                ! hash_equals((string) $record->reset_token, $expectedTokenHash)
            ) {
                $lockedNow = $this->recordFailedAttempt($record);
                return $lockedNow
                    ? ['status' => 'locked', 'retry_after' => $this->lockoutSeconds()]
                    : ['status' => 'invalid'];
            }

            OtpCode::where('phone', $phone)
                ->where('purpose', OtpCode::PURPOSE_PASSWORD_RESET)
                ->delete();

            return ['status' => 'ok'];
        });

        $this->throwIfVerificationFailed($outcome);
    }

    /**
     * Must be called inside an active DB transaction. Never throws on invalid
     * code so failed attempt increments and lockouts always commit safely.
     *
     * @return array{status: string, record?: OtpCode, retry_after?: int}
     */
    private function evaluateVerificationLocked(string $phone, string $purpose, string $plainOtp): array
    {
        $record = OtpCode::where('phone', $phone)
            ->where('purpose', $purpose)
            ->lockForUpdate()
            ->latest('id')
            ->first();

        if ($record === null) {
            return ['status' => 'invalid'];
        }

        if ($record->isLocked()) {
            $retryAfter = max(1, (int) now()->diffInSeconds($record->locked_until, false));
            return ['status' => 'locked', 'retry_after' => $retryAfter];
        }

        if ($record->isExpired() || $record->hasExhaustedAttempts()) {
            return ['status' => 'invalid'];
        }

        $expectedHash = $this->hashOtp($phone, $purpose, $plainOtp);
        if (! hash_equals((string) $record->code, $expectedHash)) {
            $lockedNow = $this->recordFailedAttempt($record);
            return $lockedNow
                ? ['status' => 'locked', 'retry_after' => $this->lockoutSeconds()]
                : ['status' => 'invalid'];
        }

        return ['status' => 'ok', 'record' => $record];
    }

    private function throwIfVerificationFailed(array $outcome): void
    {
        if ($outcome['status'] === 'locked') {
            $this->throwTooManyRequests((int) ($outcome['retry_after'] ?? $this->lockoutSeconds()), locked: true);
        }
        if ($outcome['status'] !== 'ok') {
            $this->throwInvalidOtp();
        }
    }

    /**
     * Increments failed verification attempts. Once `max_attempts` is reached,
     * locks the record and invalidates the OTP digest permanently.
     */
    private function recordFailedAttempt(OtpCode $record): bool
    {
        $nextAttempts = ((int) $record->attempts) + 1;
        $maxAttempts = max(1, (int) $record->max_attempts);

        if ($nextAttempts >= $maxAttempts) {
            $record->update([
                'attempts'     => $nextAttempts,
                'locked_until' => now()->addSeconds($this->lockoutSeconds()),
                // Replace digest with an unmatchable random value so the old OTP can never succeed.
                'code'         => hash('sha256', 'LOCKED|' . bin2hex(random_bytes(16))),
                'reset_token'  => null,
            ]);
            return true;
        }

        $record->update(['attempts' => $nextAttempts]);
        return false;
    }

    private function hashOtp(string $phone, string $purpose, string $plainOtp): string
    {
        return hash_hmac(
            'sha256',
            "{$phone}|{$purpose}|{$plainOtp}",
            (string) config('app.key')
        );
    }

    private function hashResetToken(string $plainResetToken): string
    {
        return hash('sha256', $plainResetToken);
    }

    /**
     * Delivers the OTP strictly on the backend (SMS webhook or server-only log /
     * local backend console). NEVER sent back in HTTP API payloads.
     */
    private function deliverOnBackend(
        string $phone,
        string $purpose,
        string $plainCode,
        int $expiresSeconds
    ): void {
        if (app()->runningUnitTests() && self::$testDeliveryObserver !== null) {
            (self::$testDeliveryObserver)($phone, $purpose, $plainCode);
            return;
        }

        $driver = (string) config('services.otp.driver', 'log');
        $webhookUrl = config('services.otp.webhook_url');

        if ($driver === 'webhook' && is_string($webhookUrl) && trim($webhookUrl) !== '') {
            $request = Http::timeout(8)->acceptJson();
            $token = config('services.otp.webhook_token');
            if (is_string($token) && trim($token) !== '') {
                $request = $request->withToken(trim($token));
            }
            $response = $request->post(trim($webhookUrl), [
                'phone'      => $phone,
                'purpose'    => $purpose,
                'code'       => $plainCode,
                'expires_in' => $expiresSeconds,
            ]);

            if (! $response->successful()) {
                Log::error('Kitabi OTP webhook delivery failed', [
                    'phone'   => $phone,
                    'purpose' => $purpose,
                    'status'  => $response->status(),
                ]);
            }
            return;
        }

        // Default backend delivery channel: dedicated server-side log file `storage/logs/otp.log`
        Log::channel('otp')->info('Kitabi Backend OTP', [
            'phone'      => $phone,
            'purpose'    => $purpose,
            'otp'        => $plainCode,
            'expires_in' => $expiresSeconds,
        ]);

        // Also print cleanly in the local `php artisan serve` terminal so the developer
        // sees the code immediately on the backend server without exposing it to Flutter.
        if (! app()->runningUnitTests() && app()->environment('local')) {
            $purposeLabel = $purpose === OtpCode::PURPOSE_REGISTER ? 'REGISTER' : 'PASSWORD_RESET';
            $banner = "\n[KITABI BACKEND OTP] Phone: {$phone} | Purpose: {$purposeLabel} | Code: {$plainCode} (valid {$expiresSeconds}s)\n";
            @file_put_contents('php://stderr', $banner);
        }
    }

    private function throwInvalidOtp(): never
    {
        $msg = app()->getLocale() === 'ar'
            ? 'رمز التحقق غير صحيح أو منتهي الصلاحية.'
            : 'The verification code is invalid or expired.';
        throw ValidationException::withMessages(['otp' => [$msg]]);
    }

    private function throwTooManyRequests(int $retryAfterSeconds, bool $locked): never
    {
        $isAr = app()->getLocale() === 'ar';
        if ($locked) {
            $minutes = max(1, (int) ceil($retryAfterSeconds / 60));
            $msg = $isAr
                ? "تم تعليق التحقق مؤقتاً بعد عدة محاولات خاطئة. يرجى المحاولة بعد {$minutes} دقيقة."
                : "Verification is temporarily locked after too many failed attempts. Please try again in {$minutes} minute(s).";
        } else {
            $msg = $isAr
                ? "يرجى الانتظار {$retryAfterSeconds} ثانية قبل طلب رمز تحقق جديد."
                : "Please wait {$retryAfterSeconds} second(s) before requesting a new verification code.";
        }

        throw new HttpResponseException(
            response()->json([
                'message'     => $msg,
                'retry_after' => $retryAfterSeconds,
                'errors'      => ['otp' => [$msg]],
            ], 429, ['Retry-After' => (string) $retryAfterSeconds])
        );
    }
}
