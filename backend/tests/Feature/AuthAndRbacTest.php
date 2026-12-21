<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuthAndRbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_users_can_login_and_rbac_is_enforced(): void
    {
        $this->seed(DatabaseSeeder::class);

        // Employee login
        $loginRes = $this->postJson('/api/auth/login', [
            'email' => 'vandanaba@vistaran.com',
            'password' => 'Employee@123456',
        ]);

        $loginRes->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'email', 'role']]);
        $employeeToken = $loginRes->json('token');

        // Employee cannot access Super Admin SES settings
        $this->withHeader('Authorization', "Bearer {$employeeToken}")
            ->getJson('/api/settings/ses')
            ->assertStatus(403);

        // Super Admin can access SES settings
        $admin = User::where('email', 'admin@vistaran.com')->first();
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/settings/ses')
            ->assertOk()
            ->assertJsonPath('mock_mode', true);
    }
}
