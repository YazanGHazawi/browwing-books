<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Category extends Model
{
    protected $fillable = [
        'name_ar',
        'name_en',
        'icon_key',
        'slug',
    ];

    public function books()
    {
        return $this->hasMany(Book::class);
    }
}