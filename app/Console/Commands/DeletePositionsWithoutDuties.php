<?php

namespace App\Console\Commands;

use App\Models\Category;
use App\Models\Project;
use App\Services\DictionaryService;
use App\Services\PositionsWithoutDutiesService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Usuwa stanowiska bez czynności, których nic nie używa. Bez --delete tylko pokazuje podgląd.
 *
 * Stanowiska używane w ofertach, tagach lub ewidencji kandydatów są zawsze pomijane: baza skasowałaby tagi
 * kaskadowo, ewidencja straciłaby nazwę stanowiska, a formularz edycji oferty nie wczytałby czynności.
 */
class DeletePositionsWithoutDuties extends Command
{
    protected $signature = 'app:delete-positions-without-duties
        {--with-inherited : Także stanowiska, które przejmują czynności z zawodu (status Z ZAWODU)}
        {--ids= : Tylko te stanowiska, ID po przecinku (dowolny status)}
        {--except= : Zostaw te stanowiska, ID po przecinku}
        {--delete : Usuń po potwierdzeniu; bez tej opcji komenda tylko pokazuje podgląd}';

    protected $description = 'Usuwa nieużywane stanowiska bez czynności (domyślnie tylko podgląd).';

    public function handle(PositionsWithoutDutiesService $service, DictionaryService $dictionaryService): int
    {
        $ids = $this->idsOption('ids');
        $except = $this->idsOption('except');

        if ($ids === false || $except === false) {
            return self::FAILURE;
        }

        $all = $service->positions();

        if ($unknown = array_diff([...$ids ?? [], ...$except ?? []], $all->pluck('id')->all())) {
            $this->error('To nie są stanowiska bez czynności (albo nie istnieją): '.implode(', ', $unknown));

            return self::FAILURE;
        }

        $selected = $all
            ->when($ids !== null, fn (Collection $positions) => $positions->whereIn('id', $ids))
            ->when($ids === null && ! $this->option('with-inherited'), fn (Collection $positions) => $positions->where('status', PositionsWithoutDutiesService::STATUS_MISSING))
            ->whereNotIn('id', $except ?? []);

        [$deletable, $blocked] = $selected->partition(fn (array $position) => $this->isDeletable($position));

        $this->showDeletable($deletable);
        $this->showBlocked($blocked);
        $this->showEmptiedParents($deletable);

        $this->newLine();
        $this->info("Do usunięcia: {$deletable->count()}, pominięte: {$blocked->count()}");

        if ($deletable->isEmpty()) {
            return self::SUCCESS;
        }

        if (! $this->option('delete')) {
            $this->comment('To tylko podgląd, nic nie zostało usunięte. Aby usunąć, dodaj --delete.');

            return self::SUCCESS;
        }

        if (! $this->confirm("Usunąć {$deletable->count()} stanowisk?")) {
            $this->comment('Przerwano, nic nie zostało usunięte.');

            return self::SUCCESS;
        }

        return $this->delete($deletable->pluck('id'), $service, $dictionaryService);
    }

    /**
     * @return int[]|null|false null - opcji nie podano, false - błędna wartość
     */
    private function idsOption(string $name): array|null|false
    {
        $value = $this->option($name);

        if ($value === null) {
            // "--ids=$PUSTA_ZMIENNA" nie może po cichu oznaczać "wszystkie"
            if (! $this->input->hasParameterOption("--{$name}")) {
                return null;
            }

            $value = '';
        }

        if (! preg_match('/^\s*\d+(\s*,\s*\d+)*\s*$/', $value)) {
            $this->error("Opcja --{$name} wymaga listy ID po przecinku, np. --{$name}=128,611");

            return false;
        }

        return array_map('intval', explode(',', $value));
    }

    private function isDeletable(array $position): bool
    {
        // Pusta branża lub podbranża też jest kategorią bez podkategorii, ale to nie stanowisko
        return $position['depth'] >= PositionsWithoutDutiesService::PROFESSION_DEPTH
            && ! $position['offer_ids'] && ! $position['tags'] && ! $position['evidence'];
    }

    private function showDeletable(Collection $positions): void
    {
        if ($positions->isEmpty()) {
            return;
        }

        $this->info('Nieużywane, można usunąć:');
        $this->table(
            ['ID', 'Stanowisko', 'Kategoria nadrzędna', 'Status'],
            $positions->map(fn (array $position) => [$position['id'], $position['title'], $position['path'], $position['status']])->all(),
        );
    }

    private function showBlocked(Collection $positions): void
    {
        if ($positions->isEmpty()) {
            return;
        }

        $this->warn('Pominięte, bo są używane:');
        $this->table(
            ['ID', 'Stanowisko', 'Status', 'Powód'],
            $positions->map(fn (array $position) => [
                $position['id'],
                $position['title'],
                $position['status'],
                implode(', ', array_filter([
                    $position['depth'] < PositionsWithoutDutiesService::PROFESSION_DEPTH ? 'to pusta branża/podbranża, nie stanowisko' : null,
                    $position['offer_ids'] ? 'oferty: '.count($position['offer_ids']).' (aktywne: '.count($position['active_offer_ids']).')' : null,
                    $position['tags'] ? "tagi kandydatów: {$position['tags']}" : null,
                    $position['evidence'] ? "ewidencja kandydatów: {$position['evidence']}" : null,
                ])),
            ])->all(),
        );

        $this->showOffers($positions);
    }

    private function showOffers(Collection $positions): void
    {
        $offers = Project::with('user:id,name')
            ->whereIn('id', $positions->pluck('offer_ids')->flatten()->unique())
            ->get(['id', 'user_id', 'title', 'is_active', 'created_at'])
            ->keyBy('id');

        if ($offers->isEmpty()) {
            return;
        }

        $this->warn('Oferty z tymi stanowiskami:');
        $this->table(
            ['Oferta', 'Tytuł', 'Firma', 'Aktywna', 'Dodana', 'ID stanowiska'],
            $positions->flatMap(fn (array $position) => collect($position['offer_ids'])
                ->filter(fn (int $id) => $offers->has($id))
                ->map(fn (int $id) => [
                    $id,
                    $offers[$id]->getTranslatedAttribute('title', 'pl'),
                    $offers[$id]->user?->name ?? '-',
                    $offers[$id]->is_active ? 'TAK' : 'nie',
                    $offers[$id]->created_at?->format('Y-m-d') ?? '-',
                    $position['id'],
                ]))->all(),
        );
    }

    /**
     * Zawód, który traci ostatnie stanowisko, sam staje się stanowiskiem - bez czynności trafi do następnego raportu.
     */
    private function showEmptiedParents(Collection $positions): void
    {
        $emptied = Category::whereIn('id', $positions->pluck('parent_id')->unique())
            ->whereDoesntHave('children', fn ($query) => $query->whereNotIn('id', $positions->pluck('id')))
            ->withCount('detailprojects')
            ->get();

        if ($emptied->isEmpty()) {
            return;
        }

        $this->warn('Te kategorie stracą wszystkie podkategorie:');
        $this->table(
            ['ID', 'Kategoria', 'Własne czynności'],
            $emptied->map(fn (Category $category) => [
                $category->id,
                $category->getTranslation('title', 'pl') ?: $category->name,
                $category->detailprojects_count ?: 'brak',
            ])->all(),
        );
    }

    private function delete(Collection $confirmedIds, PositionsWithoutDutiesService $service, DictionaryService $dictionaryService): int
    {
        // Między podglądem a potwierdzeniem ktoś mógł dodać ofertę albo czynność - usuwamy tylko to, co nadal jest wolne
        $positions = $service->positions()->whereIn('id', $confirmedIds)->filter(fn (array $position) => $this->isDeletable($position));
        $ids = $positions->pluck('id');

        // Kopia pozwala odtworzyć wiersze, bo samego usunięcia nie da się cofnąć
        $backup = storage_path('app/usuniete-stanowiska-'.now()->format('Y-m-d-His').'.json');
        $rows = Category::whereIn('id', $ids)->toBase()->get();

        if (@file_put_contents($backup, $rows->toJson(JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            $this->error("Nie można zapisać kopii do {$backup}, nic nie zostało usunięte.");

            return self::FAILURE;
        }

        DB::transaction(fn () => Category::whereIn('id', $ids)->get()->each->delete());

        $dictionaryService->clearCategories();

        foreach (config('langsShorts', []) as $locale) {
            foreach ($positions->pluck('parent_id')->unique() as $parentId) {
                Cache::forget("recruit_professions_{$parentId}_{$locale}");
                Cache::forget("recruit_positions_{$parentId}_{$locale}");
            }
        }

        $this->info("Usunięto {$ids->count()} stanowisk i odświeżono cache.");
        $this->line("Kopia usuniętych stanowisk: {$backup}");

        if ($ids->count() < $confirmedIds->count()) {
            $this->warn('Pominięto stanowiska, które w międzyczasie zaczęły być używane: '.$confirmedIds->diff($ids)->implode(', '));
        }

        return self::SUCCESS;
    }
}
