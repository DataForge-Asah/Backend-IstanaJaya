<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $defaultPassword = app()->environment(['local', 'testing']) ? 'owner123' : '';
        $password = (string) env('SEED_OWNER_PASSWORD', $defaultPassword);

        if ($password === '') {
            $this->command?->warn('SEED_OWNER_PASSWORD belum diatur. Melewati UserSeeder di environment non-lokal.');

            return;
        }

        $username = (string) env('SEED_OWNER_USERNAME', 'owner');

        User::firstOrCreate(
            ['username' => $username],
            [
                'name' => (string) env('SEED_OWNER_NAME', 'Pemilik Toko'),
                'email' => (string) env('SEED_OWNER_EMAIL', 'owner@istanajaya.com'),
                'password' => $password,
                'role' => 'owner',
                'is_active' => true,
            ]
        );
    }
}
