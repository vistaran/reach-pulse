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
        $employee = User::where('email', 'employee@vistaran.com')->firstOrFail();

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

    public function test_import_handles_banner_row_header_aliases_and_groups(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'employee@vistaran.com')->firstOrFail();

        $csv = "\"\n        Customers     \",,,,,,,\n"
            . "#,Company,Primary Contact,Primary Email,Phone,Active,Groups,Date Created\n"
            . "7,Person - View Profile,Aditi Panchal,adaart789@gmail.com,+91 9904730540,Yes,,10/07/2026 17:58:51\n"
            . "8,Person - View Profile,Hari /,hari@mailinator.com,+91 9879295787,Yes,,10/07/2026 17:58:51\n"
            . "94,24 Carats,Dhimahi Pandya,pandyadhimahi@gmail.com,+91 98981 79064,Yes,Business Support Group,18/07/2026 13:51:39\n";

        $file = UploadedFile::fake()->createWithContent('customers.csv', $csv);

        $this->actingAs($employee, 'sanctum')
            ->post('/api/contacts/import-csv', ['file' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('report.total_rows', 3)
            ->assertJsonPath('report.imported', 3)
            ->assertJsonPath('report.invalid_emails', 0);

        $this->assertDatabaseHas('contacts', [
            'email' => 'adaart789@gmail.com',
            'first_name' => 'Aditi',
            'last_name' => 'Panchal',
            'company' => null,
            'phone' => '+91 9904730540',
        ]);
        $this->assertDatabaseHas('contacts', [
            'email' => 'hari@mailinator.com',
            'first_name' => 'Hari',
            'last_name' => null,
            'company' => null,
        ]);
        $dhimahi = Contact::where('email', 'pandyadhimahi@gmail.com')->firstOrFail();
        $this->assertSame('24 Carats', $dhimahi->company);
        $this->assertTrue($dhimahi->groups()->where('name', 'Business Support Group')->exists());
    }

    public function test_import_accepts_xlsx_excel_files(): void
    {
        $this->seed(DatabaseSeeder::class);
        $employee = User::where('email', 'employee@vistaran.com')->firstOrFail();

        $xlsxPath = tempnam(sys_get_temp_dir(), 'contacts_') . '.xlsx';
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($xlsxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/sharedStrings.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sharedStrings+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheets><sheet name="Sheet1" sheetId="1" r:id="rId1" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/sharedStrings" Target="sharedStrings.xml"/>'
            . '</Relationships>');

        $sharedStrings = [
            'Customers',
            'Company',
            'Primary Contact',
            'Primary Email',
            'Groups',
            'Ampli5 Pulse',
            'Darshan Gajjar',
            'gajjardarshan29@gmail.com',
            'Business Support Group',
        ];
        $siXml = '';
        foreach ($sharedStrings as $s) {
            $siXml .= '<si><t>' . htmlspecialchars($s, ENT_XML1) . '</t></si>';
        }
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="9" uniqueCount="9">' . $siXml . '</sst>');

        $sheetXml = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            . '<row r="1"><c r="A1" t="s"><v>0</v></c></row>'
            . '<row r="2"><c r="B2" t="s"><v>1</v></c><c r="C2" t="s"><v>2</v></c><c r="D2" t="s"><v>3</v></c><c r="E2" t="s"><v>4</v></c></row>'
            . '<row r="3"><c r="B3" t="s"><v>5</v></c><c r="C3" t="s"><v>6</v></c><c r="D3" t="s"><v>7</v></c><c r="E3" t="s"><v>8</v></c></row>'
            . '</sheetData></worksheet>';
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        try {
            $file = new UploadedFile(
                $xlsxPath,
                'customers.xlsx',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                null,
                true
            );

            $this->actingAs($employee, 'sanctum')
                ->post('/api/contacts/import-csv', ['file' => $file], ['Accept' => 'application/json'])
                ->assertOk()
                ->assertJsonPath('report.total_rows', 1)
                ->assertJsonPath('report.imported', 1);

            $darshan = Contact::where('email', 'gajjardarshan29@gmail.com')->firstOrFail();
            $this->assertSame('Darshan', $darshan->first_name);
            $this->assertSame('Gajjar', $darshan->last_name);
            $this->assertSame('Ampli5 Pulse', $darshan->company);
            $this->assertTrue($darshan->groups()->where('name', 'Business Support Group')->exists());
        } finally {
            @unlink($xlsxPath);
        }
    }
}
