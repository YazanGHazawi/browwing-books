<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seeds only the single Library Owner account required for managing the
     * library (no dummy books, categories, borrowers, or orders).
     */
    public function run(): void
    {
        $this->call([
            LibrarianSeeder::class,
        ]);
    }
}
