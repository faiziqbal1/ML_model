<?php

namespace Tests\Feature;

use App\Exceptions\SpreadsheetValidationException;
use App\Http\Controllers\Api\DatasetController;
use App\Models\Dataset;
use App\Models\Organization;
use App\Models\User;
use App\Services\DatasetAnalysisService;
use App\Support\XlsxZipPreflight;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DatasetUploadAndAnalysisTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_upload_and_analyze_dataset(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Dataset Org',
            'slug' => 'dataset-org',
            'status' => 'active',
            'registration_policy' => 'open',
            'trial_ends_at' => now()->addDays(14),
            'settings' => [],
        ]);

        $organization->memberships()->create([
            'user_id' => $user->id,
            'role' => 'organization_owner',
            'status' => 'active',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->createWithContent('students.csv', "name,age,score\nAlice,20,80\nBob,22,90\nAlice,20,80\n");

        $response = $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'name' => 'Students',
            'file' => $file,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('dataset.name', 'Students')
            ->assertJsonPath('dataset.metadata.row_count', 3)
            ->assertJsonPath('dataset.metadata.column_count', 3)
            ->assertJsonPath('dataset.metadata.duplicate_rows', 1)
            ->assertJsonPath('dataset.metadata.missing_total', 0)
            ->assertJsonPath('dataset.metadata.preview.0.name', 'Alice')
            ->assertJsonPath('dataset.metadata.column_info.1.type', 'numeric');

        $this->assertDatabaseHas('datasets', [
            'organization_id' => $organization->id,
            'name' => 'Students',
        ]);
    }

    public function test_storage_failure_creates_no_dataset_and_never_deletes_existing_files(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('datasets/existing.csv', 'existing');
        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Storage failure', 'slug' => 'storage-failure', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('t')->plainTextToken;

        $storage = \Mockery::mock(Filesystem::class);
        $storage->shouldReceive('exists')->andReturn(false);
        $storage->shouldReceive('putFileAs')->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($storage);

        $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'file' => UploadedFile::fake()->createWithContent('new.csv', "name,value\nAlice,1\n"),
        ])->assertStatus(500);

        $this->assertDatabaseCount('datasets', 0);
        $this->assertSame('existing', $disk->get('datasets/existing.csv'));
    }

    public function test_database_failure_rolls_back_dataset_and_removes_only_new_uploaded_file(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('datasets/existing.csv', 'existing');
        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'DB failure', 'slug' => 'db-failure', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('t')->plainTextToken;
        DB::listen(function ($query): void {
            if (str_starts_with(strtolower(trim((string) $query->sql)), 'insert into "datasets"') || str_starts_with(strtolower(trim((string) $query->sql)), 'insert into `datasets`')) {
                throw new \RuntimeException('forced database failure');
            }
        });

        $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'file' => UploadedFile::fake()->createWithContent('new.csv', "name,value\nAlice,1\n"),
        ])->assertStatus(500);

        $this->assertDatabaseCount('datasets', 0);
        $this->assertSame(['datasets/existing.csv'], $disk->allFiles('datasets'));
        $this->assertSame('existing', $disk->get('datasets/existing.csv'));
    }

    public function test_dataset_upload_uses_unpredictable_server_generated_safe_single_filenames(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        // This focused filename test intentionally performs more than ten uploads; rate limits are tested separately.
        $this->withoutMiddleware(ThrottleRequests::class);

        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Secure names', 'slug' => 'secure-names', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('test')->plainTextToken;

        $originalNames = [
            'normal.csv',
            'normal.csv',
            'duplicate.csv',
            'duplicate.csv',
            '../../evil.csv',
            '..\\..\\evil.csv',
            'C:\\fakepath\\..\\evil.csv',
            '\\\\server\\share\\evil.csv',
            'nested/name.csv',
            'evil.csv\\..\\evil.csv',
            'UPPER.CSV',
        ];
        foreach ($originalNames as $index => $originalName) {
            $this->withToken($token)->postJson('/api/datasets', [
                'organization_id' => $organization->id,
                'name' => 'upload-'.$index,
                'file' => UploadedFile::fake()->createWithContent($originalName, "name,value\nAlice,1\n"),
            ])->assertCreated();
        }

        $storedPaths = Dataset::query()->pluck('file_path')->all();
        $this->assertCount(count($originalNames), array_unique($storedPaths));
        $this->assertCount(count($originalNames), Storage::disk('local')->allFiles('datasets'));
        foreach ($storedPaths as $storedPath) {
            $this->assertMatchesRegularExpression('/^datasets\\/[0-9a-f-]{36}\\.csv$/', $storedPath);
            $this->assertSame('datasets/'.basename($storedPath), $storedPath);
            $this->assertTrue(Storage::disk('local')->exists($storedPath));
            $this->assertStringNotContainsString('evil', $storedPath);
            $this->assertStringNotContainsString('duplicate', $storedPath);
            $this->assertStringNotContainsString('normal', $storedPath);
        }

        // Unsupported original extensions are rejected; no client extension reaches storage.
        foreach (['evil.php', 'evil.csv.php', 'evil.xlsx.foo', 'evil.xlsm', 'evil', 'evil.CSVX', 'evil.csv\\..\\evil.php'] as $originalName) {
            $this->withToken($token)->postJson('/api/datasets', [
                'organization_id' => $organization->id,
                'file' => UploadedFile::fake()->createWithContent($originalName, "name,value\nAlice,1\n"),
            ])->assertStatus(422);
        }
    }

    public function test_normal_xlsx_upload_uses_supported_generated_extension(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');

        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'XLSX', 'slug' => 'xlsx-secure', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('test')->plainTextToken;

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'name');
        $spreadsheet->getActiveSheet()->setCellValue('B1', 'value');
        $spreadsheet->getActiveSheet()->setCellValue('A2', 'Alice');
        $spreadsheet->getActiveSheet()->setCellValue('B2', 1);
        $temporaryFile = tempnam(sys_get_temp_dir(), 'modelforge-xlsx-');
        (new Xlsx($spreadsheet))->save($temporaryFile);

        try {
            $upload = new UploadedFile($temporaryFile, '..\\..\\workbook.xlsx', null, null, true);
            $this->withToken($token)->postJson('/api/datasets', [
                'organization_id' => $organization->id,
                'file' => $upload,
            ])->assertCreated();

            $dataset = Dataset::query()->firstOrFail();
            $this->assertMatchesRegularExpression('/^datasets\\/[0-9a-f-]{36}\\.xlsx$/', $dataset->file_path);
            $this->assertTrue(Storage::disk('local')->exists($dataset->file_path));
            $this->assertSame(1, $dataset->metadata['row_count'] ?? null);
        } finally {
            @unlink($temporaryFile);
        }
    }

    public function test_normal_xls_upload_uses_supported_generated_extension(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');

        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'XLS', 'slug' => 'xls-secure', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('test')->plainTextToken;

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'name');
        $spreadsheet->getActiveSheet()->setCellValue('B1', 'value');
        $spreadsheet->getActiveSheet()->setCellValue('A2', 'Alice');
        $spreadsheet->getActiveSheet()->setCellValue('B2', 1);
        $temporaryFile = tempnam(sys_get_temp_dir(), 'modelforge-xls-');
        (new Xls($spreadsheet))->save($temporaryFile);

        try {
            $upload = new UploadedFile($temporaryFile, '..\\..\\workbook.xls', null, null, true);
            $this->withToken($token)->postJson('/api/datasets', [
                'organization_id' => $organization->id,
                'file' => $upload,
            ])->assertCreated();

            $dataset = Dataset::query()->firstOrFail();
            $this->assertMatchesRegularExpression('/^datasets\\/[0-9a-f-]{36}\\.xls$/', $dataset->file_path);
            $this->assertSame('datasets/'.basename($dataset->file_path), $dataset->file_path);
            $this->assertTrue(Storage::disk('local')->exists($dataset->file_path));
            $this->assertSame(1, $dataset->metadata['row_count'] ?? null);
        } finally {
            @unlink($temporaryFile);
        }
    }

    public function test_dataset_inspection_handles_missing_duplicate_categorical_numeric_and_wide_data(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'dataset-inspection-').'.csv';
        $columns = ['name', 'age', 'score', 'city'];
        for ($i = 0; $i < 12; $i++) {
            $columns[] = 'wide_'.$i;
        }
        $header = implode(',', $columns).',note';
        $wide = implode(',', array_fill(0, 12, 'x'));
        $csv = $header."\nAlice,20,80,Paris,".$wide.",ok\nBob,22,90,,".$wide.",ok\nAlice,20,80,Paris,".$wide.",ok\nCarol,,95,Lyon,".$wide.",ok\n";
        file_put_contents($path, $csv);

        try {
            $metadata = app(DatasetAnalysisService::class)->analyze($path);
        } finally {
            @unlink($path);
        }

        $this->assertSame(4, $metadata['row_count']);
        $this->assertSame(17, $metadata['column_count']);
        $this->assertSame(1, $metadata['duplicate_rows']);
        $this->assertSame(2, $metadata['missing_total']); // missing score + missing city
        $this->assertCount(4, $metadata['preview']);
        $this->assertCount(17, $metadata['preview_rows'][0]);
        $this->assertSame('numeric', $metadata['data_types']['age']);
        $this->assertSame('numeric', $metadata['data_types']['score']);
        $this->assertSame('string', $metadata['data_types']['city']);
        $this->assertSame(['Paris', 'Lyon'], $metadata['column_info'][3]['sample_values']);
        $this->assertNotEmpty($metadata['quality_warnings']);
    }

    public function test_valid_xlsx_xls_and_formula_safe_ingestion(): void
    {
        $service = app(DatasetAnalysisService::class);
        $xlsx = tempnam(sys_get_temp_dir(), 'valid-xlsx-');
        $xls = tempnam(sys_get_temp_dir(), 'valid-xls-');

        @unlink($xlsx);
        @unlink($xls);
        $xlsx .= '.xlsx';
        $xls .= '.xls';

        $makeWorkbook = function (string $path, string $writerClass): void {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setCellValue('A1', 'name');
            $sheet->setCellValue('B1', 'value');
            $sheet->setCellValue('A2', 'Alice');
            $sheet->setCellValue('B2', '=1+1');
            $writer = new $writerClass($spreadsheet);
            $writer->save($path);
        };

        try {
            $makeWorkbook($xlsx, XlsxWriter::class);
            $makeWorkbook($xls, Xls::class);
            $xlsxMetadata = $service->analyze($xlsx);
            $xlsMetadata = $service->analyze($xls);

            $this->assertSame(1, $xlsxMetadata['row_count']);
            $this->assertSame(1, $xlsMetadata['row_count']);
            // Formula is not calculated during ingestion.
            $this->assertSame('=1+1', $xlsxMetadata['preview'][0]['value']);
            $this->assertSame('=1+1', $xlsMetadata['preview'][0]['value']);
        } finally {
            @unlink($xlsx);
            @unlink($xls);
        }
    }

    public function test_valid_xlsx_and_xls_quality_warnings_are_preserved(): void
    {
        $service = app(DatasetAnalysisService::class);

        foreach ([XlsxWriter::class => 'xlsx', Xls::class => 'xls'] as $writerClass => $extension) {
            $path = tempnam(sys_get_temp_dir(), 'valid-quality-warnings-').'.'.$extension;
            @unlink($path);
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setCellValue('A1', 'name');
            $sheet->setCellValue('B1', 'value');
            $sheet->setCellValue('A2', 'Alice');
            $sheet->setCellValue('B2', 1);
            $sheet->setCellValue('A3', 'Bob'); // missing numeric value
            $sheet->setCellValue('A4', 'Alice');
            $sheet->setCellValue('B4', 1); // duplicate of row 2
            $sheet->setCellValue('A5', 'Carol');
            $sheet->setCellValue('B5', 'not-a-number'); // type issue
            (new $writerClass($spreadsheet))->save($path);

            try {
                $metadata = $service->analyze($path);

                $this->assertSame(4, $metadata['row_count']);
                $this->assertSame(1, $metadata['missing_total']);
                $this->assertSame(1, $metadata['duplicate_rows']);
                $this->assertSame('string', $metadata['data_types']['value']);
                $warningMessages = array_column($metadata['quality_warnings'], 'message');
                $this->assertTrue(collect($warningMessages)->contains(fn (string $message): bool => str_contains($message, 'missing value')));
                $this->assertTrue(collect($warningMessages)->contains(fn (string $message): bool => str_contains($message, 'duplicate record')));
            } finally {
                @unlink($path);
            }
        }
    }

    public function test_corrupt_xlsx_and_invalid_xls_are_rejected_with_safe_parser_errors(): void
    {
        $service = app(DatasetAnalysisService::class);
        $xlsx = tempnam(sys_get_temp_dir(), 'corrupt-xlsx-').'.xlsx';
        $xls = tempnam(sys_get_temp_dir(), 'invalid-xls-').'.xls';
        file_put_contents($xlsx, 'not a real xlsx; secret parser detail');
        file_put_contents($xls, 'not a real xls; secret parser detail');

        try {
            foreach ([
                [$xlsx, 'The XLSX workbook could not be safely validated.'],
                [$xls, 'The XLS workbook could not be safely validated.'],
            ] as [$path, $safeMessage]) {
                try {
                    $service->analyze($path);
                    $this->fail('Corrupt spreadsheet was accepted.');
                } catch (SpreadsheetValidationException $error) {
                    $this->assertSame([$safeMessage], $error->errors()['file'] ?? null);
                    $rendered = json_encode(['message' => $error->getMessage(), 'errors' => $error->errors()], JSON_THROW_ON_ERROR);
                    $this->assertStringNotContainsString('secret parser detail', $rendered);
                    $this->assertStringNotContainsString('not a real', $rendered);
                    $this->assertStringNotContainsString($path, $rendered);
                }
            }
        } finally {
            @unlink($xlsx);
            @unlink($xls);
        }
    }

    public function test_failed_corrupt_spreadsheet_upload_creates_no_dataset_or_orphan_and_preserves_existing_files(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('datasets/existing.csv', 'name,value\nExisting,1\n');

        $user = User::factory()->create();
        $organization = Organization::query()->create(['name' => 'Corrupt spreadsheet', 'slug' => 'corrupt-spreadsheet', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $token = $user->createToken('test')->plainTextToken;
        $filesBefore = $disk->allFiles('datasets');

        $response = $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'file' => UploadedFile::fake()->createWithContent('corrupt.xlsx', 'not a real xlsx; secret parser detail'),
        ]);

        $response->assertStatus(422);
        $this->assertStringNotContainsString('secret parser detail', $response->getContent());
        $this->assertStringNotContainsString('not a real xlsx', $response->getContent());
        $this->assertStringNotContainsString('datasets/', $response->getContent());
        $this->assertStringNotContainsString('corrupt.xlsx', $response->getContent());
        $this->assertDatabaseCount('datasets', 0);
        $this->assertSame($filesBefore, $disk->allFiles('datasets'));
        $this->assertSame('name,value\nExisting,1\n', $disk->get('datasets/existing.csv'));
    }

    public function test_xlsx_zip_preflight_rejects_excessive_entries_uncompressed_size_and_missing_workbook(): void
    {
        $service = app(DatasetAnalysisService::class);
        $xlsx = tempnam(sys_get_temp_dir(), 'preflight-xlsx-').'.xlsx';
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->setCellValue('A1', 'name');
        (new XlsxWriter($spreadsheet))->save($xlsx);

        try {
            // A valid base workbook remains readable.
            $this->assertSame(0, $service->analyze($xlsx)['row_count']);

            // Small synthetic fixture: too many entries without creating a huge file.
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($xlsx));
            for ($i = 0; $i < XlsxZipPreflight::MAX_ZIP_ENTRY_COUNT; $i++) {
                $zip->addFromString('__filler'.$i.'.txt', '');
            }
            $zip->close();
            try {
                $service->analyze($xlsx);
                $this->fail('Excessive ZIP entry count was accepted.');
            } catch (SpreadsheetValidationException) {
                $this->assertTrue(true);
            }
        } finally {
            @unlink($xlsx);
        }

        $xlsx = tempnam(sys_get_temp_dir(), 'ratio-xlsx-').'.xlsx';
        (new XlsxWriter((new Spreadsheet)))->save($xlsx);
        try {
            // Small synthetic expansion; conservative total-uncompressed cap rejects before PhpSpreadsheet loads it.
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($xlsx));
            $zip->addFromString('__evil.txt', str_repeat(' ', 1000));
            $zip->close();
            try {
                (new XlsxZipPreflight(maxTotalUncompressedBytes: 100))->validate($xlsx);
                $this->fail('Excessive uncompressed size was accepted.');
            } catch (SpreadsheetValidationException) {
                $this->assertTrue(true);
            }
        } finally {
            @unlink($xlsx);
        }

        $xlsx = tempnam(sys_get_temp_dir(), 'missing-workbook-').'.xlsx';
        (new XlsxWriter((new Spreadsheet)))->save($xlsx);
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($xlsx));
            $zip->deleteName('xl/workbook.xml');
            $zip->close();
            try {
                $service->analyze($xlsx);
                $this->fail('Missing workbook structure was accepted.');
            } catch (SpreadsheetValidationException $error) {
                $this->assertSame(['file' => ['The XLSX workbook could not be safely validated.']], $error->errors());
            }
        } finally {
            @unlink($xlsx);
        }
    }

    public function test_empty_dataset_inspection_does_not_crash_and_invalid_xlsx_is_rejected(): void
    {
        $service = app(DatasetAnalysisService::class);
        $empty = tempnam(sys_get_temp_dir(), 'empty-dataset-').'.csv';
        $invalid = tempnam(sys_get_temp_dir(), 'invalid-dataset-').'.xlsx';
        file_put_contents($empty, '');
        file_put_contents($invalid, 'not a real xlsx');

        try {
            $emptyMetadata = $service->analyze($empty);
            $this->assertSame(0, $emptyMetadata['row_count']);
            $this->assertSame(0, $emptyMetadata['column_count']);
            $this->assertSame([], $emptyMetadata['preview']);
            $this->assertSame([], $emptyMetadata['column_info']);
            $this->assertNotEmpty($emptyMetadata['quality_warnings']);

            $this->expectException(SpreadsheetValidationException::class);
            $this->expectExceptionMessage('The XLSX workbook could not be safely validated.');
            $service->analyze($invalid);
        } finally {
            @unlink($empty);
            @unlink($invalid);
        }
    }

    public function test_analysis_enforces_row_column_and_total_cell_limits_and_allows_normal_data(): void
    {
        $service = app(DatasetAnalysisService::class);
        $normal = tempnam(sys_get_temp_dir(), 'normal-limits-').'.csv';
        $rows = tempnam(sys_get_temp_dir(), 'row-limit-').'.csv';
        $columns = tempnam(sys_get_temp_dir(), 'column-limit-').'.csv';
        $cells = tempnam(sys_get_temp_dir(), 'cell-limit-').'.csv';
        file_put_contents($normal, "name,value\nAlice,1\n");
        file_put_contents($rows, 'name'.str_repeat("\nname", DatasetAnalysisService::MAX_ROWS + 1));
        file_put_contents($columns, implode(',', array_fill(0, DatasetAnalysisService::MAX_COLUMNS + 1, 'name')));
        $cellHeader = implode(',', array_fill(0, DatasetAnalysisService::MAX_COLUMNS, 'name'));
        $cellData = implode(',', array_fill(0, DatasetAnalysisService::MAX_COLUMNS, 'x'));
        file_put_contents($cells, $cellHeader."\n".str_repeat($cellData."\n", intdiv(DatasetAnalysisService::MAX_CELLS, DatasetAnalysisService::MAX_COLUMNS)));

        try {
            $this->assertSame(1, $service->analyze($normal)['row_count']);
            foreach ([[$rows, 413], [$columns, 413], [$cells, 413]] as [$path, $status]) {
                try {
                    $service->analyze($path);
                    $this->fail('Resource limit was not enforced.');
                } catch (HttpException $error) {
                    $this->assertSame($status, $error->getStatusCode());
                    $this->assertStringNotContainsString(sys_get_temp_dir(), $error->getMessage());
                }
            }
        } finally {
            @unlink($normal);
            @unlink($rows);
            @unlink($columns);
            @unlink($cells);
        }
    }

    public function test_dataset_show_requires_same_organization_and_active_membership(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);

        $organization = Organization::query()->create(['name' => 'Org A', 'slug' => 'dataset-show-a', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $otherOrganization = Organization::query()->create(['name' => 'Org B', 'slug' => 'dataset-show-b', 'status' => 'active', 'registration_policy' => 'open', 'settings' => []]);
        $user = User::factory()->create();
        $membership = $organization->memberships()->create(['user_id' => $user->id, 'role' => 'organization_owner', 'status' => 'active']);
        $dataset = Dataset::query()->create(['organization_id' => $organization->id, 'name' => 'same-org', 'status' => 'uploaded', 'metadata' => ['columns' => ['a']]]);
        $foreignDataset = Dataset::query()->create(['organization_id' => $otherOrganization->id, 'name' => 'other-org', 'status' => 'uploaded', 'metadata' => []]);
        $token = $user->createToken('test')->plainTextToken;

        // Valid same-organization dataset access retains the existing response structure.
        $this->withToken($token)->getJson('/api/datasets/'.$dataset->id)
            ->assertOk()
            ->assertJsonPath('id', $dataset->id)
            ->assertJsonPath('organization_id', $organization->id)
            ->assertJsonPath('name', 'same-org')
            ->assertJsonPath('metadata.columns.0', 'a')
            ->assertJsonPath('usage.status', 'No protected usage — eligible for deletion');

        // Another organization's dataset cannot be accessed by manipulating its id.
        $this->withToken($token)->getJson('/api/datasets/'.$foreignDataset->id)->assertForbidden();

        // A null organization can never fall through to an unauthenticated/shared dataset.
        $request = Request::create('/api/datasets/null-organization', 'GET');
        $request->setUserResolver(fn (): User => $user);
        $nullOrganizationDataset = new Dataset(['organization_id' => null, 'name' => 'null-org', 'status' => 'uploaded', 'metadata' => []]);
        $response = app(DatasetController::class)->show($request, $nullOrganizationDataset);
        $this->assertSame(403, $response->getStatusCode());

        // Revoked membership is not active membership.
        $membership->update(['status' => 'revoked']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/datasets/'.$dataset->id)->assertForbidden();

        // No membership at all is denied.
        $outsider = User::factory()->create();
        $this->actingAs($outsider, 'sanctum')->getJson('/api/datasets/'.$dataset->id)->assertForbidden();
    }

    public function test_dataset_cannot_be_attached_to_another_organizations_project(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);

        $user = User::factory()->create();
        $organization = Organization::create([
            'name' => 'Org A',
            'slug' => 'org-a',
            'status' => 'active',
            'registration_policy' => 'open',
            'trial_ends_at' => now()->addDays(14),
            'settings' => [],
        ]);
        $organization->memberships()->create([
            'user_id' => $user->id,
            'role' => 'organization_owner',
            'status' => 'active',
        ]);

        $otherOrganization = Organization::create([
            'name' => 'Org B',
            'slug' => 'org-b',
            'status' => 'active',
            'registration_policy' => 'open',
            'trial_ends_at' => now()->addDays(14),
            'settings' => [],
        ]);
        $foreignProject = $otherOrganization->projects()->create(['name' => 'Foreign', 'status' => 'draft']);

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->createWithContent('students.csv', "name,age,score\nAlice,20,80\n");

        $this->withToken($token)->postJson('/api/datasets', [
            'organization_id' => $organization->id,
            'project_id' => $foreignProject->id,
            'name' => 'Students',
            'file' => $file,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('datasets', ['project_id' => $foreignProject->id]);
    }
}
