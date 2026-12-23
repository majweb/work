<?php

namespace App\Console\Commands;

use App\Services\PositionsWithoutDutiesService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Raport stanowisk bez własnych czynności (obowiązków). Komenda tylko czyta - niczego nie zmienia w bazie.
 */
class ReportPositionsWithoutDuties extends Command
{
    private const HEADERS = ['ID', 'Stanowisko', 'Kategoria nadrzędna', 'Status', 'Oferty', 'Oferty aktywne', 'Tagi kandydatów', 'Ewidencja'];

    protected $signature = 'app:positions-without-duties
        {--only-missing : Tylko stanowiska bez żadnych czynności (status BRAK), bez tych, które przejmują je z zawodu}
        {--csv= : Zapisz listę do pliku CSV; bez podania ścieżki trafia do storage/app}';

    protected $description = 'Wypisuje stanowiska bez przypisanych czynności (tylko odczyt).';

    public function handle(PositionsWithoutDutiesService $service): int
    {
        $positions = $service->positions();
        $missing = $positions->where('status', PositionsWithoutDutiesService::STATUS_MISSING);

        $rows = ($this->option('only-missing') ? $missing : $positions)->map(fn (array $position) => [
            $position['id'],
            $position['title'],
            $position['path'],
            $position['status'],
            count($position['offer_ids']),
            count($position['active_offer_ids']),
            $position['tags'],
            $position['evidence'],
        ])->values();

        if ($rows->isNotEmpty()) {
            $this->table(self::HEADERS, $rows->all());
        }

        $this->info("Stanowiska: {$service->countPositions()}, bez własnych czynności: {$positions->count()}");
        $this->line('- '.PositionsWithoutDutiesService::STATUS_MISSING." (oferty nie da się opublikować): {$missing->count()}");
        $this->line('- '.PositionsWithoutDutiesService::STATUS_INHERITED.' (działają czynności zawodu nadrzędnego): '.($positions->count() - $missing->count()));

        // --csv bez wartości i brak opcji dają tu ten sam null, dlatego sprawdzamy samo wystąpienie opcji
        if ($this->input->hasParameterOption('--csv')) {
            return $this->writeCsv($rows);
        }

        return self::SUCCESS;
    }

    private function writeCsv(Collection $rows): int
    {
        $path = $this->option('csv') ?: storage_path('app/stanowiska-bez-czynnosci-'.now()->format('Y-m-d-His').'.csv');

        // "x" nie nadpisuje istniejącego pliku - mogą w nim być już naniesione poprawki
        $file = @fopen($path, 'x');

        if (! $file) {
            $this->error("Nie można utworzyć pliku {$path} (już istnieje albo katalog jest niedostępny).");

            return self::FAILURE;
        }

        // BOM i średnik: polski Excel otwiera plik od razu w kolumnach i z polskimi znakami
        fwrite($file, "\xEF\xBB\xBF");
        fputcsv($file, self::HEADERS, ';', '"', '');

        foreach ($rows as $row) {
            fputcsv($file, $row, ';', '"', '');
        }

        fclose($file);
        $this->info("Zapisano {$rows->count()} pozycji do {$path}");

        return self::SUCCESS;
    }
}
