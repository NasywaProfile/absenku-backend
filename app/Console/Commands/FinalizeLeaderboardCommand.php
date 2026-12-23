<?php

namespace App\Console\Commands;

use App\Support\LeaderboardService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class FinalizeLeaderboardCommand extends Command
{
    protected $signature = 'leaderboard:finalize {--month= : Periode YYYY-MM yang dikunci (default: bulan lalu)}';

    protected $description = 'Mengunci 3 besar leaderboard poin karyawan untuk bulan yang sudah selesai.';

    public function handle(LeaderboardService $leaderboardService): int
    {
        $period = (string) ($this->option('month')
            ?: CarbonImmutable::now(LeaderboardService::TIMEZONE)->startOfMonth()->subMonth()->format('Y-m'));

        if (! $leaderboardService->isValidPeriod($period)) {
            $this->error('Format periode tidak valid (gunakan YYYY-MM).');

            return self::FAILURE;
        }

        if ($period >= $leaderboardService->currentPeriod()) {
            $this->error('Periode '.$period.' belum selesai sehingga belum bisa dikunci.');

            return self::FAILURE;
        }

        $winners = $leaderboardService->finalizeWinners($period);

        if ($winners === []) {
            $this->info('Tidak ada karyawan dengan poin pada periode '.$period.'.');

            return self::SUCCESS;
        }

        foreach ($winners as $winner) {
            $this->line('#'.$winner['rank'].' '.$winner['nama'].' — '.$winner['total_poin'].' poin');
        }
        $this->info('Pemenang periode '.$period.' berhasil dikunci.');

        return self::SUCCESS;
    }
}
