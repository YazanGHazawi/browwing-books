<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Book extends Model
{
    protected $fillable = [
        'category_id',
        'title',
        'author',
        'stock_quantity',
        'price',
        'description',
        'cover_url',
    ];

    public function getAvailableQuantityAttribute(): int
    {
        return (int) ($this->attributes['stock_quantity'] ?? 0);
    }

    public function setAvailableQuantityAttribute($value): void
    {
        $this->attributes['stock_quantity'] = (int) $value;
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }

    public function favoritedBy()
    {
        return $this->belongsToMany(User::class, 'favorites')->withTimestamps();
    }
}