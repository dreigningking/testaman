<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrganizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_an_organization_and_becomes_an_admin(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();

        $response = $this->actingAs($user)->post(route('organizations.store'), [
            'name' => 'Acme Research',
            'logo' => 'https://example.com/logo.png',
        ]);
        $organization = Organization::firstOrFail();

        $response->assertRedirect(route('projects.index', ['organization_id' => $organization->id]));
        $this->assertDatabaseHas('organizations', [
            'id' => $organization->id,
            'name' => 'Acme Research',
            'logo' => 'https://example.com/logo.png',
        ]);
        $this->assertDatabaseHas('organization_members', [
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'ADMIN',
        ]);
    }

    public function test_user_cannot_create_an_organization_when_their_free_limit_is_reached(): void
    {
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $organization = Organization::create([
            'name' => 'Existing Organization',
            'created_by_id' => $user->id,
        ]);
        OrganizationMember::create([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'role' => 'ADMIN',
        ]);

        $response = $this->actingAs($user)->from(route('organizations.index'))
            ->post(route('organizations.store'), ['name' => 'Second Organization']);

        $response->assertSessionHasErrors([
            'organization' => 'You have reached the organization limit on your current plan. Upgrade to create another organization.',
        ]);
        $this->assertDatabaseCount('organizations', 1);
    }
}
