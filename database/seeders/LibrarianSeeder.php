<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class LibrarianSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
            ['phone' => '0999999999'],
            [
                'name'     => 'صاحب المكتبة',
                'email'    => 'owner@kitabi.local',
                'password' => Hash::make('123456'),
                'role'     => 'owner',
                'locale'   => 'ar',
            ]
        );
    }
}
