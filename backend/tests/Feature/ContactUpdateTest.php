<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContactUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_employee_can_update_own_contact_and_not_someone_elses(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $other = User::where('email', 'sales.rep@vistaran.com')->first();
        $group = ContactGroup::create(['owner_id' => $employee->id, 'name' => 'Edited Group']);

        $contact = Contact::create([
            'owner_id' => $employee->id,
            'first_name' => 'Alice',
            'email' => 'alice@example.com',
            'company' => 'Old Co',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/contacts/{$contact->id}", [
                'first_name' => 'Alicia',
                'last_name' => 'Shah',
                'email' => 'alicia@example.com',
                'company' => 'New Co',
                'group_ids' => [$group->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.email', 'alicia@example.com')
            ->assertJsonPath('data.company', 'New Co')
            ->assertJsonPath('data.groups.0.name', 'Edited Group');

        $this->assertSame($employee->id, $contact->fresh()->owner_id);

        Contact::create([
            'owner_id' => $employee->id,
            'email' => 'taken@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($other, 'sanctum')
            ->putJson("/api/contacts/{$contact->id}", [
                'email' => 'hacked@example.com',
            ])
            ->assertForbidden();

        $this->actingAs($employee, 'sanctum')
            ->putJson("/api/contacts/{$contact->id}", [
                'email' => 'taken@example.com',
            ])
            ->assertStatus(422);
    }

    public function test_contacts_can_be_filtered_by_group_id_and_none(): void
    {
        $this->seed(DatabaseSeeder::class);

        $employee = User::where('email', 'employee@vistaran.com')->first();
        $groupA = ContactGroup::create(['owner_id' => $employee->id, 'name' => 'Group A']);
        $groupB = ContactGroup::create(['owner_id' => $employee->id, 'name' => 'Group B']);

        $inA = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'ina@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $inA->groups()->attach($groupA->id);

        $inB = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'inb@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);
        $inB->groups()->attach($groupB->id);

        $ungrouped = Contact::create([
            'owner_id' => $employee->id,
            'email' => 'nogroup@example.com',
            'status' => 'active',
            'consent_status' => 'opted_in',
        ]);

        $this->actingAs($employee, 'sanctum')
            ->getJson("/api/contacts?group_id={$groupA->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'ina@example.com');

        $this->actingAs($employee, 'sanctum')
            ->getJson('/api/contacts?group_id=none')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'nogroup@example.com');
    }
}
