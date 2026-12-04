<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FirmPurgeService;
use Illuminate\Console\Command;

class PurgeFirm extends Command
{
    protected $signature = 'firm:purge {user : ID konta firmy} {--dry-run : Tylko pokaż, co zostanie usunięte} {--force : Bez pytania o potwierdzenie}';

    protected $description = 'Całkowicie usuwa firmę z portalu: rekruterów, ogłoszenia, aplikacje, kandydatów, artykuły, banery i pliki.';

    public function handle(FirmPurgeService $purgeService): int
    {
        $firm = User::find($this->argument('user'));

        if (! $firm) {
            $this->error('Nie ma użytkownika o takim ID.');

            return self::FAILURE;
        }

        $preview = $purgeService->preview($firm);
        $blockers = $preview['blockers'];
        unset($preview['blockers']);

        $this->info("Firma #{$firm->id}: {$firm->name} <{$firm->email}>");
        $this->table(['Co', 'Ile'], collect($preview)->map(fn ($count, $key) => [$key, $count])->values()->all());

        if ($blockers) {
            $this->error('Nie można usunąć: '.implode(' ', $blockers));

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->comment('Tryb --dry-run: nic nie zostało usunięte.');

            return self::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Usunąć tę firmę razem z całą zawartością? Tej operacji nie można cofnąć.')) {
            $this->comment('Przerwano.');

            return self::SUCCESS;
        }

        $purgeService->purge($firm);
        $this->info('Firma została usunięta.');

        return self::SUCCESS;
    }
}
