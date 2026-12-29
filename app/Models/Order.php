<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    protected $fillable = [
        'order_number',
        'user_id',
        'location_details',
        'payment_info',
        'payment_method',
        'transaction_reference',
        'status',
        'rejection_reason',
        'payment_status',
        'stock_deducted',
    ];

    protected function casts(): array
    {
        return [
            'stock_deducted' => 'boolean',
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}