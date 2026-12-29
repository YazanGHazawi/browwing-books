<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class WalletTransaction extends Model
{
    use HasFactory;

    public const TYPE_TOPUP         = 'topup';
    public const TYPE_ORDER_PAYMENT = 'order_payment';
    public const TYPE_REFUND        = 'refund';

    protected $fillable = [
        'user_id',
        'type',
        'amount',
        'balance_after',
        'description_ar',
        'description_en',
        'reference',
    ];

    protected function casts(): array
    {
        return [
            'amount'        => 'float',
            'balance_after' => 'float',
        ];
    }

    public function isCredit(): bool
    {
        return in_array($this->type, [self::TYPE_TOPUP, self::TYPE_REFUND], true);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
