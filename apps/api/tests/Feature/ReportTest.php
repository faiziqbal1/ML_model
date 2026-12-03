<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\Organization;
use App\Models\User;
use App\Support\CsvCell;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReportTest extends TestCase
{
    use RefreshDatabase;

    private function org(string $slug): Organization
    {
        return Organization::create(['name' => $slug, 'slug' => $slug, 'status' => 'active', 'registration_policy' => 'open', 'trial_ends_at' => now()->addDays(14), 'settings' => []]);
    }

    private function member(Organization $org, string $role): User
    {
        $user = User::factory()->create();
        $org->memberships()->create(['user_id' => $user->id, 'role' => $role, 'status' => 'active']);

        return $user;
    }

    public function test_report_lifecycle_org_scoped_permission_and_no_mass_assignment(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('a');
        $orgB = $this->org('b');
        $admin = $this->member($orgA, 'organization_admin');
        $member = $this->member($orgA, 'organization_member');
        $other = $this->member($orgB, 'organization_admin');

        $dataset = Dataset::create(['organization_id' => $orgA->id, 'name' => 'd', 'status' => 'uploaded', 'metadata' => ['row_count' => 1]]);
        $foreignDataset = Dataset::create(['organization_id' => $orgB->id, 'name' => 'x', 'status' => 'uploaded', 'metadata' => []]);

        $tokenMember = $member->createToken('t')->plainTextToken;
        $this->withToken($tokenMember)->postJson("/api/organizations/{$orgA->id}/reports", ['name' => 'x'])->assertForbidden();

        app('auth')->forgetGuards();
        $token = $admin->createToken('t')->plainTextToken;
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", ['name' => 'x', 'source_id' => $foreignDataset->id, 'organization_id' => $orgB->id])->assertStatus(422);

        $created = $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [
            'name' => 'R', 'source_type' => 'dataset', 'source_id' => $dataset->id, 'organization_id' => $orgB->id, 'result' => ['ok' => true],
        ])->assertCreated();
        $id = $created->json('id');
        $this->assertDatabaseHas('saved_reports', ['id' => $id, 'organization_id' => $orgA->id]);

        app('auth')->forgetGuards();
        $this->withToken($other->createToken('t')->plainTextToken)->getJson("/api/organizations/{$orgB->id}/reports/{$id}")->assertNotFound();

        $dataset->delete();
        app('auth')->forgetGuards();
        $this->withToken($token)->getJson("/api/organizations/{$orgA->id}/reports")->assertOk();
        $this->withToken($token)->deleteJson("/api/organizations/{$orgA->id}/reports/{$id}")->assertOk();
    }

    public function test_report_sources_are_whitelisted_and_scoped_to_current_organization(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $orgA = $this->org('source-a');
        $orgB = $this->org('source-b');
        $admin = $this->member($orgA, 'organization_admin');
        $datasetA = Dataset::create(['organization_id' => $orgA->id, 'name' => 'a', 'status' => 'uploaded', 'metadata' => []]);
        $datasetB = Dataset::create(['organization_id' => $orgB->id, 'name' => 'b', 'status' => 'uploaded', 'metadata' => []]);
        $token = $admin->createToken('t')->plainTextToken;
        $base = ['name' => 'scoped report', 'source_type' => 'dataset', 'source_id' => $datasetA->id, 'result' => ['ok' => true]];

        // Valid organization-owned dataset source; caller organization_id is ignored.
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [
            ...$base,
            'organization_id' => $orgB->id,
        ])->assertCreated()
            ->assertJsonPath('source_type', 'dataset')
            ->assertJsonPath('source_id', $datasetA->id)
            ->assertJsonPath('result.ok', true);

        // Unsupported source types are rejected even with a valid source id.
        foreach (['project', 'prediction', 'model', 'organization', 'unknown'] as $sourceType) {
            $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [
                ...$base,
                'source_type' => $sourceType,
            ])->assertStatus(422);
        }

        // Missing source ids cannot bypass organization-source validation.
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", collect($base)->except('source_id')->all())->assertStatus(422);
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [...$base, 'source_id' => null])->assertStatus(422);
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [
            'name' => 'missing source type and id',
        ])->assertStatus(422);

        // A source id from another organization is rejected.
        $this->withToken($token)->postJson("/api/organizations/{$orgA->id}/reports", [
            ...$base,
            'source_id' => $datasetB->id,
            'organization_id' => $orgB->id,
        ])->assertStatus(422);

        $this->assertDatabaseCount('saved_reports', 1);
    }

    public function test_dataset_report_fails_closed_for_unsafe_missing_and_symlinked_files(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $disk = Storage::disk('local');
        $disk->put('datasets/safe.csv', "name,value\nsafe,1\n");
        $outsidePath = $disk->path('outside-secret.csv');
        file_put_contents($outsidePath, "name,value\nsecret,999\n");

        $org = $this->org('safe-report');
        $user = $this->member($org, 'organization_owner');
        $dataset = Dataset::create([
            'organization_id' => $org->id,
            'name' => 'safe',
            'status' => 'uploaded',
            'file_path' => 'datasets/safe.csv',
            'metadata' => ['row_count' => 1, 'columns' => ['name', 'value']],
        ]);
        $token = $user->createToken('t')->plainTextToken;

        // Valid existing path is used.
        $this->withToken($token)->getJson("/api/organizations/{$org->id}/datasets/{$dataset->id}/report")
            ->assertOk()
            ->assertJsonPath('records_analyzed', 1)
            ->assertJsonPath('numeric.value.sum', 1);

        $unsafePaths = [
            'datasets/../outside-secret.csv',
            'datasets/..\\outside-secret.csv',
            'datasets/%2e%2e%2foutside-secret.csv',
            'datasets/%252e%252e%252foutside-secret.csv',
            'datasets/outside-secret.csv',
            'datasets/missing.csv',
            'datasets/.',
            'datasets/..',
            'datasets//safe.csv',
            'datasets/safe.csv\\..\\outside-secret.csv',
            'datasets/C:\\outside-secret.csv',
            'datasets/C:/outside-secret.csv',
            '/datasets/safe.csv',
            'datasets\\safe.csv',
            'datasets/safe.csv%00',
            'datasets/safe.csv%',
            'datasets/safe.csv ',
        ];
        foreach ($unsafePaths as $unsafePath) {
            $dataset->update(['file_path' => $unsafePath]);
            $response = $this->withToken($token)->getJson("/api/organizations/{$org->id}/datasets/{$dataset->id}/report");
            $response->assertOk();
            $this->assertStringNotContainsString('secret', $response->getContent(), 'Unsafe/missing source was read: '.$unsafePath);
            $this->assertStringNotContainsString('999', $response->getContent(), 'Unsafe/missing source was read: '.$unsafePath);
        }

        // Symlinks fail closed; targets are neither read nor required to be inside datasets.
        $dataset->update(['file_path' => 'datasets/safe.csv']);
        $symlink = $disk->path('datasets/link.csv');
        if (@symlink($outsidePath, $symlink)) {
            $dataset->update(['file_path' => 'datasets/link.csv']);
            $response = $this->withToken($token)->getJson("/api/organizations/{$org->id}/datasets/{$dataset->id}/report");
            $response->assertOk();
            $this->assertStringNotContainsString('secret', $response->getContent());
            $this->assertStringNotContainsString('999', $response->getContent());
        }
    }

    public function test_dataset_report_csv_sanitizes_formula_prefixes_and_preserves_numbers_and_structure(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        Storage::fake('local');
        $org = $this->org('csv-injection');
        $user = $this->member($org, 'organization_owner');
        $csv = implode("\n", [
            "safe,negative,=1+1,@sum(1),+1+1,-1+1,\t=2,\x1F+x,\x7F-x, =3",
            "safe,-5,=1+1,@sum(1),+1+1,-1+1,\t=2,\x1F+x,\x7F-x, =3",
            "safe,-10,=1+1,@sum(1),+1+1,-1+1,\t=2,\x1F+x,\x7F-x, =3",
        ]);
        Storage::disk('local')->put('datasets/injection.csv', $csv);
        $dataset = Dataset::create(['organization_id' => $org->id, 'name' => 'injection', 'status' => 'uploaded', 'file_path' => 'datasets/injection.csv', 'metadata' => []]);

        $response = $this->withToken($user->createToken('t')->plainTextToken)
            ->get("/api/organizations/{$org->id}/datasets/{$dataset->id}/report?format=csv");
        $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $output = $response->streamedContent();
        $lines = array_values(array_filter(array_map('trim', preg_split('/\\r\\n|\\n|\\r/', $output) ?: [])));
        $rows = array_map(static fn (string $line): array => str_getcsv($line), $lines);
        $header = $rows[0];

        $this->assertSame(['Column', 'Type', 'Count', 'Average', 'Min', 'Max', 'Sum', 'Median', 'Missing', 'Unique', 'MostFrequent'], $header);
        $this->assertContains('safe', array_column($rows, 0));
        $this->assertContains('negative', array_column($rows, 0));
        // Malicious column names and categorical values are neutralized; normal fields remain intact.
        foreach (['=1+1', '@sum(1)', '+1+1', '-1+1', '=2', '+x', '-x', '=3'] as $unsafe) {
            $this->assertNotContains($unsafe, array_merge(...array_map(static fn (array $row): array => array_map('strval', $row), $rows)));
        }
        $flat = array_merge(...array_map(static fn (array $row): array => array_map('strval', $row), $rows));
        $this->assertContains("'=1+1", $flat);
        $this->assertContains("'@sum(1)", $flat);
        $this->assertContains("'+1+1", $flat);
        $this->assertContains("'-1+1", $flat);
        $this->assertContains("'\t=2", $flat);
        $this->assertContains("' =3", $flat);
        $this->assertContains('safe', $flat);

        // Numeric reports, especially negative values, are not converted to formula-safe text.
        $negativeRow = array_values(array_filter($rows, static fn (array $row): bool => ($row[0] ?? '') === 'negative'))[0];
        $this->assertSame('-10', $negativeRow[4]); // Min
        $this->assertSame('-7.5', $negativeRow[3]); // Average
        $this->assertSame('2', $negativeRow[1 + 1]); // Count, numeric structure preserved
    }

    public function test_csv_cell_sanitizer_handles_control_prefixes_without_corrupting_numbers(): void
    {
        $this->assertSame("'\r@x", CsvCell::sanitize("\r@x"));
        $this->assertSame("'\x00=1+1", CsvCell::sanitize("\x00=1+1"));
        $this->assertSame("'\x1F+x", CsvCell::sanitize("\x1F+x"));
        $this->assertSame("'\x7F-x", CsvCell::sanitize("\x7F-x"));
        $this->assertSame("' =3", CsvCell::sanitize(' =3'));
        $this->assertSame('-1', CsvCell::sanitize(-1));
        $this->assertSame('-1.5', CsvCell::sanitize(-1.5));
        $this->assertSame('-1', CsvCell::sanitize('-1'));
        $this->assertSame('+1', CsvCell::sanitize('+1'));
        $this->assertSame('normal text', CsvCell::sanitize('normal text'));
    }

    public function test_dataset_report_calculations_on_synthetic_dataset(): void
    {
        $this->seed(RoleSeeder::class);
        $this->seed(PlanSeeder::class);
        $org = $this->org('calc');
        $user = $this->member($org, 'organization_owner');
        Storage::disk('local')->put('datasets/calc-test.csv', "name,category,value\na,X,1\nb,Y,2\nc,X,3\nd,Y,\n");
        $dataset = Dataset::create(['organization_id' => $org->id, 'name' => 'calc', 'status' => 'uploaded', 'file_path' => 'datasets/calc-test.csv', 'metadata' => []]);

        $res = $this->withToken($user->createToken('t')->plainTextToken)->getJson("/api/organizations/{$org->id}/datasets/{$dataset->id}/report")->assertOk();
        $res->assertJsonPath('records_analyzed', 4)->assertJsonPath('columns_analyzed', 3)
            ->assertJsonPath('numeric.value.count', 3)->assertJsonPath('numeric.value.average', 2)->assertJsonPath('numeric.value.min', 1)
            ->assertJsonPath('numeric.value.max', 3)->assertJsonPath('numeric.value.sum', 6)->assertJsonPath('numeric.value.median', 2)->assertJsonPath('numeric.value.missing', 1)
            ->assertJsonPath('categorical.category.unique', 2)->assertJsonPath('categorical.category.missing', 0)
            ->assertJsonPath('missing.value', 1)->assertJsonPath('missing_total', 1);
        $this->assertSame(2, $res->json('categorical.category.distribution.X'));
        $this->assertSame(2, $res->json('categorical.category.most_frequent.X'));
    }
}
