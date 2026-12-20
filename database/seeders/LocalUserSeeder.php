<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;

class LocalUserSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->isLocal()) {
            throw new \LogicException('Local environment only');
        }
        $data = ['email' => $this->command->ask('Local email'), 'password' => $this->command->secret('Password (12+ characters)')];
        Validator::make($data, ['email' => 'required|email|unique:users', 'password' => 'required|string|min:12'])->validate();
        User::create(['name' => strstr($data['email'], '@', true)] + $data);
    }
}
