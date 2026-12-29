<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\ContactGroup;
use App\Models\Suppression;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use ZipArchive;

class ContactImportService
{
    /**
     * Canonical field aliases keyed by normalized header string.
     *
     * @var array<string, string>
     */
    private const HEADER_ALIASES = [
        'email' => 'email',
        'e mail' => 'email',
        'email address' => 'email',
        'primary email' => 'email',
        'primary email address' => 'email',

        'first name' => 'first_name',
        'firstname' => 'first_name',
        'given name' => 'first_name',

        'last name' => 'last_name',
        'lastname' => 'last_name',
        'surname' => 'last_name',
        'family name' => 'last_name',

        'primary contact' => 'full_name',
        'contact name' => 'full_name',
        'full name' => 'full_name',
        'fullname' => 'full_name',
        'name' => 'full_name',
        'contact' => 'full_name',

        'company' => 'company',
        'company name' => 'company',
        'organization' => 'company',
        'organisation' => 'company',
        'business' => 'company',
        'account' => 'company',

        'job title' => 'job_title',
        'title' => 'job_title',
        'role' => 'job_title',
        'position' => 'job_title',
        'designation' => 'job_title',

        'phone' => 'phone',
        'phone number' => 'phone',
        'mobile' => 'phone',
        'telephone' => 'phone',
        'tel' => 'phone',
        'contact number' => 'phone',

        'website' => 'website',
        'url' => 'website',
        'web' => 'website',
        'site' => 'website',

        'country' => 'country',
        'city' => 'city',
        'town' => 'city',

        'groups' => 'groups',
        'group' => 'groups',
    ];

    /**
     * @return array{total_rows: int, imported: int, duplicates: int, invalid_emails: int, suppressed: int}
     */
    public function importFile(UploadedFile $file, User $user, ?int $groupId): array
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'csv');
        $rows = $extension === 'xlsx'
            ? $this->readXlsxRows($file->getRealPath())
            : $this->readCsvRows($file->getRealPath());

        return $this->importRows($rows, $user, $groupId, $extension === 'xlsx' ? 'excel_import' : 'csv_import');
    }

    /**
     * @return array<int, array<int, string|null>>
     */
    private function readCsvRows(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException('Unable to read the CSV file.');
        }

        $rows = [];
        try {
            while (($row = fgetcsv($handle)) !== false) {
                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        return $rows;
    }

    /**
     * Parse the first worksheet of an .xlsx archive into a 2D array of strings.
     *
     * @return array<int, array<int, string|null>>
     */
    private function readXlsxRows(string $path): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('Unable to open the Excel (.xlsx) file.');
        }

        try {
            $sharedStrings = $this->parseSharedStrings($zip->getFromName('xl/sharedStrings.xml'));
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false) {
                throw new RuntimeException('No worksheet found in the Excel file.');
            }

            $xml = @simplexml_load_string($sheetXml);
            if ($xml === false || !isset($xml->sheetData->row)) {
                throw new RuntimeException('Invalid or empty Excel worksheet.');
            }

            $rows = [];
            foreach ($xml->sheetData->row as $rowNode) {
                $row = [];
                foreach ($rowNode->c as $cell) {
                    $ref = (string) ($cell['r'] ?? '');
                    $colIndex = $ref !== '' ? $this->columnLettersToIndex($ref) : count($row);
                    while (count($row) < $colIndex) {
                        $row[] = null;
                    }
                    $row[$colIndex] = $this->extractCellValue($cell, $sharedStrings);
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<int, string>
     */
    private function parseSharedStrings(string|false $xmlContent): array
    {
        if ($xmlContent === false) {
            return [];
        }

        $xml = @simplexml_load_string($xmlContent);
        if ($xml === false) {
            return [];
        }

        $strings = [];
        foreach ($xml->si as $si) {
            if (isset($si->t)) {
                $strings[] = (string) $si->t;
            } elseif (isset($si->r)) {
                $text = '';
                foreach ($si->r as $run) {
                    $text .= (string) ($run->t ?? '');
                }
                $strings[] = $text;
            } else {
                $strings[] = '';
            }
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    private function extractCellValue(\SimpleXMLElement $cell, array $sharedStrings): ?string
    {
        $type = (string) ($cell['t'] ?? '');

        if ($type === 's') {
            $index = (int) ((string) ($cell->v ?? -1));
            return $sharedStrings[$index] ?? null;
        }

        if ($type === 'inlineStr') {
            if (isset($cell->is->t)) {
                return (string) $cell->is->t;
            }
            if (isset($cell->is->r)) {
                $text = '';
                foreach ($cell->is->r as $run) {
                    $text .= (string) ($run->t ?? '');
                }
                return $text;
            }
            return null;
        }

        if ($type === 'b') {
            return ((string) ($cell->v ?? '0')) === '1' ? 'true' : 'false';
        }

        return isset($cell->v) ? (string) $cell->v : null;
    }

    private function columnLettersToIndex(string $cellRef): int
    {
        if (!preg_match('/^([A-Z]+)/i', $cellRef, $matches)) {
            return 0;
        }

        $letters = strtoupper($matches[1]);
        $index = 0;
        for ($i = 0; $i < strlen($letters); $i++) {
            $index = $index * 26 + (ord($letters[$i]) - ord('A') + 1);
        }

        return $index - 1;
    }

    /**
     * @param  array<int, array<int, string|null>>  $rows
     * @return array{total_rows: int, imported: int, duplicates: int, invalid_emails: int, suppressed: int}
     */
    private function importRows(array $rows, User $user, ?int $groupId, string $consentSource): array
    {
        $nonEmptyRows = array_values(array_filter($rows, fn (array $row) => !$this->isRowEmpty($row)));
        if ($nonEmptyRows === []) {
            throw new RuntimeException('Empty or invalid file.');
        }

        $headerRowIndex = 0;
        if (
            count($nonEmptyRows) >= 2
            && $this->nonEmptyCellCount($nonEmptyRows[0]) <= 1
            && $this->nonEmptyCellCount($nonEmptyRows[1]) >= 2
        ) {
            // Skip a leading merged title/banner row (e.g. "Customers" above the actual header row).
            $headerRowIndex = 1;
        }

        $rawHeaders = $nonEmptyRows[$headerRowIndex];
        $headers = $this->mapHeaders($rawHeaders);
        $headerCount = count($headers);

        $report = [
            'total_rows' => 0,
            'imported' => 0,
            'duplicates' => 0,
            'invalid_emails' => 0,
            'suppressed' => 0,
        ];

        $ownerId = $user->id;
        $groupCache = [];

        for ($i = $headerRowIndex + 1; $i < count($nonEmptyRows); $i++) {
            $row = $nonEmptyRows[$i];
            $report['total_rows']++;

            if (count($row) > $headerCount) {
                $row = array_slice($row, 0, $headerCount);
            } else {
                $row = array_pad($row, $headerCount, null);
            }

            $data = $this->combineRow($headers, $row);
            $email = strtolower(trim((string) ($data['email'] ?? '')));

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $report['invalid_emails']++;
                continue;
            }

            if (Suppression::isSuppressed($email)) {
                $report['suppressed']++;
                continue;
            }

            $existing = Contact::withTrashed()->whereRaw('LOWER(email) = ?', [$email])->first();
            if ($existing && !$existing->trashed()) {
                $report['duplicates']++;
                continue;
            }

            if ($existing && !$user->canManageRecord((int) $existing->owner_id)) {
                $report['duplicates']++;
                continue;
            }

            [$firstName, $lastName] = $this->resolveNames($data);
            $company = $this->cleanCompany($data['company'] ?? null);

            $attributes = [
                'owner_id' => $existing?->owner_id ?? $ownerId,
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'company' => $company,
                'job_title' => $this->nullIfBlank($data['job_title'] ?? null),
                'phone' => $this->nullIfBlank($data['phone'] ?? null),
                'website' => $this->nullIfBlank($data['website'] ?? null),
                'country' => $this->nullIfBlank($data['country'] ?? null),
                'city' => $this->nullIfBlank($data['city'] ?? null),
                'status' => 'active',
                'consent_status' => 'opted_in',
                'consent_source' => $consentSource,
                'consent_timestamp' => now(),
            ];

            if ($existing) {
                $existing->restore();
                $existing->update($attributes);
                $contact = $existing;
            } else {
                $contact = Contact::create($attributes);
            }

            $groupIdsToAttach = $this->resolveRowGroupIds($data['groups'] ?? null, $groupId, $user, $groupCache);
            if ($groupIdsToAttach !== []) {
                $contact->groups()->syncWithoutDetaching($groupIdsToAttach);
            }

            $report['imported']++;
        }

        return $report;
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function isRowEmpty(array $row): bool
    {
        return $this->nonEmptyCellCount($row) === 0;
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function nonEmptyCellCount(array $row): int
    {
        return count(array_filter($row, fn ($v) => trim((string) $v) !== ''));
    }

    /**
     * @param  array<int, string|null>  $rawHeaders
     * @return array<int, string>
     */
    private function mapHeaders(array $rawHeaders): array
    {
        if (isset($rawHeaders[0])) {
            $rawHeaders[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $rawHeaders[0]) ?? '';
        }

        return array_map(function ($header) {
            $normalized = strtolower(trim((string) $header));
            $normalized = preg_replace('/[_\-]+/', ' ', $normalized) ?? $normalized;
            $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
            $normalized = trim($normalized);

            return self::HEADER_ALIASES[$normalized] ?? str_replace(' ', '_', $normalized);
        }, $rawHeaders);
    }

    /**
     * @param  array<int, string>  $headers
     * @param  array<int, string|null>  $row
     * @return array<string, string|null>
     */
    private function combineRow(array $headers, array $row): array
    {
        $combined = [];
        foreach ($headers as $index => $key) {
            if ($key === '') {
                continue;
            }
            // Keep the first non-empty value if duplicate mapped headers exist.
            if (!array_key_exists($key, $combined) || $this->nullIfBlank($combined[$key]) === null) {
                $combined[$key] = $row[$index] ?? null;
            }
        }

        return $combined;
    }

    /**
     * @param  array<string, string|null>  $data
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveNames(array $data): array
    {
        $firstName = $this->cleanNamePart($data['first_name'] ?? null);
        $lastName = $this->cleanNamePart($data['last_name'] ?? null);

        if ($firstName === null && $lastName === null) {
            $fullName = $this->cleanNamePart($data['full_name'] ?? null);
            if ($fullName !== null) {
                $parts = preg_split('/\s+/', $fullName, 2);
                $firstName = $this->cleanNamePart($parts[0] ?? null);
                $lastName = $this->cleanNamePart($parts[1] ?? null);
            }
        }

        return [$firstName, $lastName];
    }

    private function cleanNamePart(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        // Strip trailing slash/dash separators common in CRM exports (e.g. "Hari /").
        $trimmed = trim(preg_replace('/[\s\/\-]+$/', '', $trimmed) ?? $trimmed);

        return $trimmed === '' ? null : $trimmed;
    }

    private function cleanCompany(?string $value): ?string
    {
        $trimmed = $this->nullIfBlank($value);
        if ($trimmed === null) {
            return null;
        }

        if (strtolower($trimmed) === 'person - view profile') {
            return null;
        }

        return $trimmed;
    }

    private function nullIfBlank(?string $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array<string, int>  $groupCache
     * @return array<int>
     */
    private function resolveRowGroupIds(?string $groupsCell, ?int $selectedGroupId, User $user, array &$groupCache): array
    {
        $ids = $selectedGroupId ? [$selectedGroupId] : [];
        $raw = $this->nullIfBlank($groupsCell);
        if ($raw === null) {
            return $ids;
        }

        $ownerIds = $user->accessibleOwnerIds();
        $names = array_filter(array_map('trim', explode(',', $raw)), fn ($n) => $n !== '');

        foreach ($names as $name) {
            $cacheKey = strtolower($name);
            if (!isset($groupCache[$cacheKey])) {
                $query = ContactGroup::query()->whereRaw('LOWER(name) = ?', [$cacheKey]);
                if ($ownerIds !== null) {
                    $query->whereIn('owner_id', $ownerIds);
                }
                $group = $query->first();
                if (!$group) {
                    $group = ContactGroup::create([
                        'owner_id' => $user->id,
                        'name' => $name,
                    ]);
                }
                $groupCache[$cacheKey] = $group->id;
            }
            $ids[] = $groupCache[$cacheKey];
        }

        return array_values(array_unique($ids));
    }
}
