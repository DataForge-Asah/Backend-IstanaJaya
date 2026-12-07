<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            return;
        }

        User::firstOrCreate(
            ['username' => 'owner'],
            [
                'name' => 'Pemilik Toko',
                'email' => 'owner@istanajaya.com',
                'password' => 'owner123',
                'role' => 'owner',
                'is_active' => true,
            ]
        );
    }
}
