<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('products')->insertOrIgnore([
            ['id' => 1, 'name' => 'Copper Kite', 'available_stock' => 10],
            ['id' => 2, 'name' => 'Paper Lantern', 'available_stock' => 3],
        ]);
    }
}
