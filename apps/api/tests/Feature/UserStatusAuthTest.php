<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserStatusAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_inactive_users_cannot_login_or_use_existing_tokens(): void
    {
        $user = User::factory()->create([
            'email' => 'status@example.test',
            'password' => 'password123',
            'email_verified_at' => now(),
            'status' => 'active',
        ]);
        $token = $user->createToken('test')->plainTextToken;

        $this->postJson('/api/login', ['email' => 'status@example.test', 'password' => 'password123'])->assertOk();

        app('auth')->forgetGuards();
        $user->update(['status' => 'inactive']);

        $this->postJson('/api/login', ['email' => 'status@example.test', 'password' => 'password123'])->assertUnauthorized();

        app('auth')->forgetGuards();
        $this->withToken($token)->getJson('/api/user')->assertForbidden();
    }
}
