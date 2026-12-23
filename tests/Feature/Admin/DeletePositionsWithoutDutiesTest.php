<?php

namespace Tests\Feature\Admin;

use App\Models\Candidate;
use App\Models\Category;
use App\Models\DetailProject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesProjects;
use Tests\TestCase;

class DeletePositionsWithoutDutiesTest extends TestCase
{
    use CreatesProjects;
    use RefreshDatabase;

    private const COMMAND = 'app:delete-positions-without-duties';

    private Category $subIndustry;

    private Category $missing;

    private Category $inheriting;

    private Category $withDuties;

    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();

        // Kopia usuniętych stanowisk trafia do storage/app - testy piszą do katalogu tymczasowego
        $this->originalStorage = storage_path();
        $storage = sys_get_temp_dir().'/work-storage-'.uniqid();
        mkdir($storage.'/app', 0777, true);
        $this->app->useStoragePath($storage);

        $this->subIndustry = $this->category('Kierowcy', $this->category('Transport'));
        $this->missing = $this->category('Kurier', $this->subIndustry);
        $this->withDuties = $this->category('Kierowca ciężarówki', $this->subIndustry, withDuty: true);
        $this->inheriting = $this->category('Kierowca cysterny', $this->withDuties);
    }

    protected function tearDown(): void
    {
        array_map('unlink', $this->backups());
        rmdir(storage_path('app'));
        rmdir(storage_path());
        $this->app->useStoragePath($this->originalStorage);

        parent::tearDown();
    }

    private function backups(): array
    {
        return glob(storage_path('app/usuniete-stanowiska-*.json'));
    }

    private function category(string $title, ?Category $parent = null, bool $withDuty = false): Category
    {
        $category = Category::create(['title' => ['pl' => $title], 'parent_id' => $parent?->id]);

        if ($withDuty) {
            $category->detailprojects()->attach(DetailProject::create(['name' => ['pl' => "Czynność: {$title}"]]));
        }

        return $category;
    }

    private function runDelete(array $options = [], string $answer = 'yes', int $count = 1)
    {
        return $this->artisan(self::COMMAND, ['--delete' => true] + $options)
            ->expectsConfirmation("Usunąć {$count} stanowisk?", $answer);
    }

    public function test_preview_and_rejected_confirmation_delete_nothing(): void
    {
        $before = Category::count();

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Do usunięcia: 1, pominięte: 0')
            ->expectsOutputToContain('To tylko podgląd')
            ->assertSuccessful();
        $this->runDelete(answer: 'no')->assertSuccessful();

        $this->assertSame($before, Category::count());
        $this->assertSame([], $this->backups());
    }

    public function test_deletes_only_missing_positions_with_backup_and_clears_cache(): void
    {
        Cache::forever('all_positions_search_pl', 'stare');
        Cache::put("recruit_professions_{$this->subIndustry->id}_pl", 'stare');

        $this->runDelete()->assertSuccessful();

        $this->assertModelMissing($this->missing);
        $this->assertModelExists($this->inheriting);
        $this->assertModelExists($this->withDuties);
        $this->assertFalse(Cache::has('all_positions_search_pl'));
        $this->assertFalse(Cache::has("recruit_professions_{$this->subIndustry->id}_pl"));

        $this->assertCount(1, $this->backups());
        $backup = json_decode(file_get_contents($this->backups()[0]), true);
        $this->assertSame([$this->missing->id], array_column($backup, 'id'));
        $this->assertSame('Kurier', json_decode($backup[0]['title'], true)['pl']);
    }

    public function test_options_choose_positions(): void
    {
        $kept = $this->category('Taksówkarz', $this->subIndustry);

        $this->runDelete(['--ids' => (string) $this->inheriting->id])->assertSuccessful();
        $this->assertModelMissing($this->inheriting);
        $this->assertModelExists($this->missing);

        $inheriting = $this->category('Kierowca chłodni', $this->withDuties);
        $this->runDelete(['--with-inherited' => true, '--except' => (string) $kept->id], count: 2)->assertSuccessful();
        $this->assertModelMissing($this->missing);
        $this->assertModelMissing($inheriting);
        $this->assertModelExists($kept);
    }

    public function test_wrong_ids_stop_the_command(): void
    {
        foreach ([(string) $this->withDuties->id, '999999', 'abc', '', null] as $ids) {
            $this->artisan(self::COMMAND, ['--delete' => true, '--ids' => $ids])->assertFailed();
        }
        $this->artisan(self::COMMAND, ['--delete' => true, '--except' => '999999'])->assertFailed();

        $this->assertModelExists($this->missing);
        $this->assertModelExists($this->withDuties);
    }

    public function test_used_positions_are_skipped_and_offers_listed(): void
    {
        $firm = User::factory()->create(['name' => 'Firma Testowa']);
        $json = fn (Category $category) => ['value' => $category->id, 'name' => 'Test'];
        $tagged = $this->category('Oznaczony', $this->subIndustry);
        $recorded = $this->category('W ewidencji', $this->subIndustry);
        // Pusta podbranża też nie ma podkategorii, ale nie jest stanowiskiem
        $emptySubIndustry = $this->category('Pusta podbranża', $this->category('Logistyka'));

        // Nieaktywna oferta też blokuje usunięcie
        $this->createProject($firm, ['title' => ['pl' => 'Szukamy kuriera'], 'profession' => $json($this->missing), 'is_active' => false]);
        $candidate = Candidate::forceCreate(['name' => 'Jan', 'surname' => 'Kowalski', 'email' => 'jan@example.com', 'phone' => '123', 'created_by_id' => $firm->id]);
        DB::table('candidate_tag')->insert(['candidate_id' => $candidate->id, 'category_id' => $tagged->id]);
        DB::table('candidate_evidence')->insert(['candidate_id' => $candidate->id, 'external_company' => '{}', 'position' => json_encode($json($recorded))]);

        $this->artisan(self::COMMAND, ['--delete' => true])
            ->expectsOutputToContain('oferty: 1 (aktywne: 0)')
            ->expectsOutputToContain('Szukamy kuriera')
            ->expectsOutputToContain('Do usunięcia: 0, pominięte: 4')
            ->assertSuccessful();

        foreach ([$this->missing, $tagged, $recorded, $emptySubIndustry] as $category) {
            $this->assertModelExists($category);
        }
    }

    public function test_warns_about_profession_losing_all_positions(): void
    {
        $profession = $this->category('Motorniczy', $this->subIndustry);
        $this->category('Motorniczy nocny', $profession);

        $this->artisan(self::COMMAND)
            ->expectsOutputToContain('Te kategorie stracą wszystkie podkategorie')
            ->assertSuccessful();
    }
}
