<?php

namespace Tests\Feature;

use App\Models\MonthlyWinner;
use App\Models\User;
use App\Support\LeaderboardService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DemoDataSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_five_employees_with_every_feature_used(): void
    {
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(5, User::query()->where('id', 'like', 'usr_demo_%')->count());

        foreach (['presensi', 'logbook_harian', 'pengajuan_izin', 'tugas_proyek', 'topik_diskusi', 'pesan_diskusi', 'riwayat_poin', 'pemenang_bulanan'] as $table) {
            $this->assertGreaterThan(0, app('db')->table($table)->count(), "Tabel {$table} kosong.");
        }

        $ranking = app(LeaderboardService::class)->ranking(app(LeaderboardService::class)->currentPeriod());
        $this->assertGreaterThan(0, $ranking[0]['total_poin']);
    }

    public function test_seeder_can_run_twice_without_duplicates(): void
    {
        $this->seed(DemoDataSeeder::class);
        $winnersBefore = MonthlyWinner::query()->count();
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(5, User::query()->where('id', 'like', 'usr_demo_%')->count());
        $this->assertSame($winnersBefore, MonthlyWinner::query()->count());
    }
}
