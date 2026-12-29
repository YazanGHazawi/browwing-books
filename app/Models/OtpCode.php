<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OtpCode extends Model
{
    public const PURPOSE_REGISTER = 'register';
    public const PURPOSE_PASSWORD_RESET = 'password_reset';

    protected $fillable = [
        'phone',
        'purpose',
        'code',
        'attempts',
        'max_attempts',
        'locked_until',
        'last_sent_at',
        'ip_address',
        'reset_token',
        'expires_at',
        'verified_at',
    ];

    protected $hidden = [
        'code',
        'reset_token',
    ];

    protected function casts(): array
    {
        return [
            'attempts'     => 'integer',
            'max_attempts' => 'integer',
            'locked_until' => 'datetime',
            'last_sent_at' => 'datetime',
            'expires_at'   => 'datetime',
            'verified_at'  => 'datetime',
        ];
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasExhaustedAttempts(): bool
    {
        return $this->attempts >= max(1, (int) $this->max_attempts);
    }

    public function resendSecondsRemaining(int $cooldownSeconds): int
    {
        if ($this->last_sent_at === null || $cooldownSeconds <= 0) {
            return 0;
        }
        $allowedAt = $this->last_sent_at->copy()->addSeconds($cooldownSeconds);
        if ($allowedAt->isPast()) {
            return 0;
        }
        return max(1, (int) now()->diffInSeconds($allowedAt, false));
    }
}
