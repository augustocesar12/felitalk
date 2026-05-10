<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->call(ProductionStarterSeeder::class);

        if ((bool) env('SEED_DEMO_DATA', false)) {
            $this->call(SchoolSupportBaseSeeder::class);
            $this->call(SchoolSupportUserSeeder::class);
        }
    }
}
