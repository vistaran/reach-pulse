<?php

namespace Tests\Feature;

use App\Models\Contact;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class ContactCsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_accepts_bom_headers_and_uneven_rows(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'vandanaba@vistaran.com')->firstOrFail();

        $csv = "\xEF\xBB\xBFemail,first_name,extra\n"
            . "alice@example.com,Alice,ignore-me\n"
            . "bob@example.com\n"
            . "not-an-email,Bad,x\n";

        $file = UploadedFile::fake()->createWithContent('contacts.csv', $csv);

        $this->actingAs($employee, 'sanctum')
            ->post('/api/contacts/import-csv', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('report.total_rows', 3)
            ->assertJsonPath('report.imported', 2)
            ->assertJsonPath('report.invalid_emails', 1);

        $this->assertDatabaseHas('contacts', [
            'email' => 'alice@example.com',
            'first_name' => 'Alice',
            'owner_id' => $employee->id,
        ]);
        $this->assertDatabaseHas('contacts', [
            'email' => 'bob@example.com',
            'first_name' => null,
            'owner_id' => $employee->id,
        ]);
        $this->assertSame(2, Contact::whereIn('email', ['alice@example.com', 'bob@example.com'])->count());
    }
}
