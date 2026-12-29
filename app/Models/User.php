<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'phone',
        'email',
        'password',
        'role',
        'locale',
        'location_details',
        'latitude',
        'longitude',
        'payment_info',
        'wallet_balance',
        'avatar_url',
        'sham_cash_image_url',
        'fcm_token',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password'       => 'hashed',
            'latitude'       => 'float',
            'longitude'      => 'float',
            'wallet_balance' => 'float',
        ];
    }

    public function getLocationAttribute(): ?string
    {
        return $this->location_details;
    }

    public function setLocationAttribute(?string $value): void
    {
        $this->attributes['location_details'] = $value;
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    public function favorites()
    {
        return $this->belongsToMany(Book::class, 'favorites')->withTimestamps();
    }

    public function walletTopupRequests()
    {
        return $this->hasMany(WalletTopupRequest::class);
    }

    public function walletTransactions()
    {
        return $this->hasMany(WalletTransaction::class);
    }
}