<?php

namespace Tests\Feature\Admin;

use App\Models\Candidate;
use App\Models\Category;
use App\Models\DetailProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesProjects;
use Tests\TestCase;

class ReportPositionsWithoutDutiesTest extends TestCase
{
    use CreatesProjects;
    use RefreshDatabase;

    private Category $subIndustry;

    private string $csv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->subIndustry = $this->category('Kierowcy', $this->category('Transport'));
        $this->csv = sys_get_temp_dir().'/stanowiska-'.uniqid().'.csv';
    }

    protected function tearDown(): void
    {
        @unlink($this->csv);

        parent::tearDown();
    }

    private function category(string $title, ?Category $parent = null, bool $withDuty = false): Category
    {
        $category = Category::create(['title' => ['pl' => $title], 'parent_id' => $parent?->id]);

        if ($withDuty) {
            $category->detailprojects()->attach(DetailProject::create(['name' => ['pl' => "Czynność: {$title}"]]));
        }

        return $category;
    }

    /**
     * Wiersze raportu odczytane z CSV, kluczem jest ID stanowiska.
     */
    private function report(array $options = []): array
    {
        @unlink($this->csv);
        $this->assertSame(0, Artisan::call('app:positions-without-duties', ['--csv' => $this->csv] + $options));

        $content = file_get_contents($this->csv);
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);

        $rows = array_map(fn ($line) => str_getcsv($line, ';', '"', ''), explode("\n", trim(substr($content, 3))));
        $headers = array_shift($rows);

        return collect($rows)->map(fn ($row) => array_combine($headers, $row))->keyBy('ID')->all();
    }

    public function test_lists_only_leaf_categories_without_own_duties_with_status(): void
    {
        $emptyProfession = $this->category('Kurier', $this->subIndustry);
        $this->category('Taksówkarz', $this->subIndustry, withDuty: true);

        $withDuties = $this->category('Kierowca ciężarówki', $this->subIndustry, withDuty: true);
        $inheriting = $this->category('Kierowca cysterny', $withDuties);
        $this->category('Kierowca chłodni', $withDuties, withDuty: true);

        $withoutDuties = $this->category('Motorniczy', $this->subIndustry);
        $missing = $this->category('Motorniczy nocny', $withoutDuties);

        $report = $this->report();

        $this->assertSame([$emptyProfession->id, $missing->id, $inheriting->id], array_keys($report));
        $this->assertSame('BRAK', $report[$emptyProfession->id]['Status']);
        $this->assertSame('BRAK', $report[$missing->id]['Status']);
        $this->assertSame('Z ZAWODU', $report[$inheriting->id]['Status']);
        $this->assertSame('Kierowca cysterny', $report[$inheriting->id]['Stanowisko']);
        $this->assertSame('Transport > Kierowcy > Kierowca ciężarówki', $report[$inheriting->id]['Kategoria nadrzędna']);

        $this->assertSame([$emptyProfession->id, $missing->id], array_keys($this->report(['--only-missing' => true])));
    }

    public function test_duties_of_sub_industry_are_not_inherited(): void
    {
        // Formularz oferty sięga tylko do zawodu, czynności przypięte do podbranży nic nie dają
        $subIndustry = $this->category('Magazyn', $this->category('Logistyka'), withDuty: true);
        $profession = $this->category('Magazynier', $subIndustry);

        $this->assertSame('BRAK', $this->report()[$profession->id]['Status']);
    }

    public function test_counts_offers_tags_and_evidence(): void
    {
        $profession = $this->category('Kurier', $this->subIndustry);
        $parent = $this->category('Motorniczy', $this->subIndustry);
        $position = $this->category('Motorniczy nocny', $parent);
        $firm = User::factory()->create();
        $json = fn (Category $category) => ['value' => $category->id, 'name' => 'Test'];

        $this->createProject($firm, ['profession' => $json($parent), 'position' => $json($position)]);
        $this->createProject($firm, ['profession' => $json($parent), 'position' => ['id' => $position->id], 'is_active' => false]);
        // JSON zapisany podwójnie
        $this->createProject($firm, ['profession' => json_encode($json($profession)), 'position' => null]);
        // To samo ID w obu polach to nadal jedna oferta
        $this->createProject($firm, ['profession' => $json($profession), 'position' => $json($profession)]);

        $candidate = Candidate::forceCreate(['name' => 'Jan', 'surname' => 'Kowalski', 'email' => 'jan@example.com', 'phone' => '123', 'created_by_id' => $firm->id]);
        DB::table('candidate_tag')->insert(['candidate_id' => $candidate->id, 'category_id' => $position->id]);
        DB::table('candidate_evidence')->insert(['candidate_id' => $candidate->id, 'external_company' => '{}', 'position' => json_encode($json($position))]);

        $report = $this->report();
        $counts = fn (Category $category) => array_values(array_slice($report[$category->id], 4));

        $this->assertSame(['2', '1', '1', '1'], $counts($position));
        $this->assertSame(['2', '2', '0', '0'], $counts($profession));
    }

    public function test_only_runs_select_queries(): void
    {
        $this->category('Kurier', $this->subIndustry);

        DB::enableQueryLog();
        $this->artisan('app:positions-without-duties')
            ->expectsOutputToContain('bez własnych czynności: 1')
            ->assertSuccessful();

        $queries = array_column(DB::getQueryLog(), 'query');
        $this->assertNotEmpty($queries);
        foreach ($queries as $query) {
            $this->assertStringStartsWith('select', $query);
        }
    }

    public function test_does_not_overwrite_existing_csv(): void
    {
        file_put_contents($this->csv, 'moje poprawki');

        $this->artisan('app:positions-without-duties', ['--csv' => $this->csv])->assertFailed();

        $this->assertSame('moje poprawki', file_get_contents($this->csv));
    }
}
