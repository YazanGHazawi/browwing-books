<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class LibrarianSeeder extends Seeder
{
    public function run(): void
    {
        User::firstOrCreate(
            ['phone' => '0999999999'],
            [
                'name'     => 'صاحب المكتبة',
                'email'    => 'librarian@library.local',
                'password' => '123456',
                'role'     => 'librarian',
            ]
        );
    }
}
