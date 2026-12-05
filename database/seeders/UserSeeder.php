<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\User;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        User::updateOrCreate(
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
