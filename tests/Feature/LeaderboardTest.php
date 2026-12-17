<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\DailyTaskLog;
use App\Models\MonthlyWinner;
use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LeaderboardTest extends TestCase
{
    use RefreshDatabase;

    private User $andi;

    private User $budi;

    private User $citra;

    private User $admin;

    private User $pendingEmployee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::create(2026, 12, 17, 18, 0, 0, 'Asia/Jakarta'));

        $this->andi = $this->makeUser('usr_andi', 'Andi', 'EMPLOYEE');
        $this->budi = $this->makeUser('usr_budi', 'Budi', 'EMPLOYEE');
        $this->citra = $this->makeUser('usr_citra', 'Citra', 'EMPLOYEE');
        $this->admin = $this->makeUser('usr_admin', 'Admin', 'ADMIN');
        $this->pendingEmployee = $this->makeUser('usr_pending', 'Pending', 'EMPLOYEE', 'PENDING');
    }

    public function test_attendance_points_only_for_on_time_days(): void
    {
        foreach ($this->workdaysOfNovember() as $workday) {
            $this->attendance($this->andi, $workday);
            $this->attendance($this->admin, $workday);
            $this->attendance($this->pendingEmployee, $workday);

            if ($workday === '2026-11-03') {
                $this->attendance($this->budi, $workday, 'LATE', 20);
            } elseif ($workday !== '2026-11-10') {
                $this->attendance($this->budi, $workday);
            }
        }

        $this->attendance($this->citra, '2026-11-02');
        $this->attendance($this->citra, '2026-11-04', 'LATE', 10);
        $this->attendance($this->citra, '2026-11-05', 'ON_TIME', 0, 'OUT_OF_RANGE');

        Sanctum::actingAs($this->citra);
        $response = $this->getJson('/api/leaderboard?periode=2026-11')->assertOk();

        $ranking = collect($response->json('peringkat'))->keyBy('user_id');
        $this->assertSame(['usr_andi', 'usr_budi', 'usr_citra'], $ranking->keys()->all());

        $this->assertSame(105, $ranking['usr_andi']['total_poin']);
        $this->assertSame(['PRESENSI' => 105, 'LOGBOOK' => 0, 'TUGAS' => 0, 'KOREKSI' => 0], $ranking['usr_andi']['rincian']);
        $this->assertSame(21, $ranking['usr_andi']['hari_tepat_waktu']);

        $this->assertSame(95, $ranking['usr_budi']['total_poin']);
        $this->assertSame(19, $ranking['usr_budi']['hari_tepat_waktu']);

        $this->assertSame(5, $ranking['usr_citra']['total_poin']);
    }

    public function test_logbook_points_only_for_same_day_entries_with_two_words(): void
    {
        $this->dailyLog($this->andi, '2026-12-17', 'Selesai desain landing');
        $this->dailyLog($this->budi, '2026-12-16', 'Selesai desain landing');
        $this->dailyLog($this->citra, '2026-12-17', 'Selesai');

        Sanctum::actingAs($this->andi);
        $ranking = collect($this->getJson('/api/leaderboard')->assertOk()->json('peringkat'))->keyBy('user_id');

        $this->assertSame(2, $ranking['usr_andi']['rincian']['LOGBOOK']);
        $this->assertSame(0, $ranking['usr_budi']['total_poin']);
        $this->assertSame(0, $ranking['usr_citra']['total_poin']);
    }

    public function test_tiebreak_prefers_more_task_points_then_more_on_time_days(): void
    {
        $this->attendance($this->andi, '2026-12-01');
        $this->attendance($this->andi, '2026-12-02');
        $this->adjustment($this->budi, 'TUGAS', 10);
        $this->attendance($this->citra, '2026-12-01');
        $this->adjustment($this->citra, 'KOREKSI', 5);

        Sanctum::actingAs($this->andi);
        $ranking = $this->getJson('/api/leaderboard?periode=2026-12')->assertOk()->json('peringkat');

        $this->assertSame([10, 10, 10], array_column($ranking, 'total_poin'));
        $this->assertSame(['usr_budi', 'usr_andi', 'usr_citra'], array_column($ranking, 'user_id'));
    }

    public function test_rank_movement_compares_with_one_week_earlier(): void
    {
        $this->attendance($this->budi, '2026-12-01');
        foreach (['2026-12-11', '2026-12-14', '2026-12-15', '2026-12-16'] as $date) {
            $this->attendance($this->andi, $date);
        }

        Sanctum::actingAs($this->andi);
        $ranking = collect($this->getJson('/api/leaderboard')->assertOk()->json('peringkat'))->keyBy('user_id');

        $this->assertSame(1, $ranking['usr_andi']['rank']);
        $this->assertNull($ranking['usr_andi']['perubahan']);
        $this->assertSame(2, $ranking['usr_budi']['rank']);
        $this->assertSame(1, $ranking['usr_budi']['peringkat_sebelumnya']);
        $this->assertSame(-1, $ranking['usr_budi']['perubahan']);
    }

    public function test_task_points_follow_review_revision_and_deletion(): void
    {
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/kanban-tasks', [
            'id' => 'tsk_landing',
            'judul_tugas' => 'Landing page',
            'prioritas' => 'HIGH',
            'ditugaskan_ke' => $this->andi->id,
            'daftar_anggota' => [['id' => $this->budi->id], $this->admin->id],
            'tenggat_waktu' => '2026-12-20',
        ])->assertCreated();

        $this->setTaskStatus($this->andi, 'DONE');
        $this->setTaskStatus($this->admin, 'REVISION');
        $this->setTaskStatus($this->andi, 'DONE');
        $this->assertSame(0, PointEntry::count());

        $this->setTaskStatus($this->admin, 'REVIEWED');
        $this->assertSame(
            ['usr_andi' => 30, 'usr_budi' => 30],
            PointEntry::orderBy('pengguna_id')->pluck('poin', 'pengguna_id')->all()
        );

        $this->setTaskStatus($this->admin, 'IN_PROGRESS');
        $this->assertSame(0, PointEntry::count());

        $this->setTaskStatus($this->admin, 'REVIEWED');
        $this->assertSame(2, PointEntry::where('poin', 30)->count());

        Sanctum::actingAs($this->admin);
        $this->deleteJson('/api/kanban-tasks/tsk_landing')->assertOk();
        $this->assertSame(0, PointEntry::count());
    }

    public function test_task_points_follow_priority_deadline_and_revision(): void
    {
        Sanctum::actingAs($this->admin);
        foreach (['tsk_clean' => '2026-12-20', 'tsk_late' => '2026-12-10'] as $id => $deadline) {
            $this->postJson('/api/kanban-tasks', [
                'id' => $id,
                'judul_tugas' => 'Laporan '.$id,
                'prioritas' => 'LOW',
                'ditugaskan_ke' => $this->andi->id,
                'tenggat_waktu' => $deadline,
                'status_tugas' => 'REVIEWED',
            ])->assertCreated();
        }

        $this->assertSame(25, PointEntry::where('referensi', 'tsk_clean')->value('poin'));
        $this->assertSame(20, PointEntry::where('referensi', 'tsk_late')->value('poin'));
    }

    public function test_notifications_list_new_points_since_given_time(): void
    {
        $this->attendance($this->andi, '2026-12-17');
        $this->attendance($this->andi, '2026-12-16', 'LATE', 10);
        $this->dailyLog($this->andi, '2026-12-17', 'Selesai desain landing');
        $this->adjustment($this->andi, 'TUGAS', 30);
        $this->attendance($this->budi, '2026-12-17');

        Sanctum::actingAs($this->andi);
        $response = $this->getJson('/api/leaderboard/notifications?sejak='.urlencode('2026-12-17T10:00:00+07:00'))->assertOk();

        $this->assertSame([5, 2, 30], array_column($response->json('poin_baru'), 'poin'));

        $this->getJson('/api/leaderboard/notifications?sejak='.urlencode('2026-12-17T19:00:00+07:00'))
            ->assertOk()
            ->assertJsonPath('poin_baru', []);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/leaderboard/notifications?sejak='.urlencode('2026-12-17T10:00:00+07:00'))
            ->assertOk()
            ->assertJsonPath('poin_baru', []);
    }

    public function test_employee_only_sees_own_point_history(): void
    {
        $this->attendance($this->budi, '2026-12-01');

        Sanctum::actingAs($this->andi);
        $this->getJson('/api/leaderboard/points?user_id=usr_budi')
            ->assertOk()
            ->assertJsonPath('user_id', 'usr_andi')
            ->assertJsonPath('total_poin', 0);

        Sanctum::actingAs($this->admin);
        $this->getJson('/api/leaderboard/points?user_id=usr_budi')
            ->assertOk()
            ->assertJsonPath('total_poin', 5);
    }

    public function test_only_admin_can_adjust_points_with_a_reason(): void
    {
        Sanctum::actingAs($this->andi);
        $this->postJson('/api/leaderboard/adjustments', [
            'user_id' => 'usr_andi', 'poin' => 50, 'keterangan' => 'Tambah sendiri',
        ])->assertForbidden();

        Sanctum::actingAs($this->admin);
        $this->postJson('/api/leaderboard/adjustments', ['user_id' => 'usr_budi', 'poin' => 20])
            ->assertUnprocessable();
        $this->postJson('/api/leaderboard/adjustments', [
            'user_id' => 'usr_admin', 'poin' => 20, 'keterangan' => 'Bukan karyawan',
        ])->assertUnprocessable();
        $this->postJson('/api/leaderboard/adjustments', [
            'user_id' => 'usr_budi', 'poin' => 20, 'keterangan' => 'Membantu event kantor',
        ])->assertCreated();

        $ranking = collect($this->getJson('/api/leaderboard')->json('peringkat'))->keyBy('user_id');
        $this->assertSame(20, $ranking['usr_budi']['rincian']['KOREKSI']);
        $this->assertSame(1, $ranking['usr_budi']['rank']);
    }

    public function test_finalize_command_locks_top_three_of_previous_month(): void
    {
        $this->attendance($this->andi, '2026-11-02');
        $this->attendance($this->andi, '2026-11-03');
        $this->attendance($this->budi, '2026-11-02');

        $this->artisan('leaderboard:finalize')->assertSuccessful();
        $this->artisan('leaderboard:finalize')->assertSuccessful();
        $this->artisan('leaderboard:finalize', ['--month' => '2026-12'])->assertFailed();

        $this->assertSame(
            [1 => 'usr_andi', 2 => 'usr_budi'],
            MonthlyWinner::where('periode', '2026-11')->orderBy('peringkat')->pluck('pengguna_id', 'peringkat')->all()
        );

        Sanctum::actingAs($this->citra);
        $this->getJson('/api/leaderboard/winners')
            ->assertOk()
            ->assertJsonPath('0.periode', '2026-11')
            ->assertJsonPath('0.pemenang.0.nama_karyawan', 'Andi');
    }

    private function makeUser(string $id, string $name, string $role, string $status = 'ACTIVE'): User
    {
        return User::create([
            'id' => $id,
            'nama' => $name,
            'email' => $id.'@indiekraf.test',
            'password' => Hash::make('Secret123!'),
            'peran' => $role,
            'status' => $status,
            'divisi' => 'Engineering',
            'profil_lengkap' => true,
        ]);
    }

    private function attendance(User $user, string $date, string $status = 'ON_TIME', int $lateMinutes = 0, string $location = 'IN_OFFICE'): void
    {
        AttendanceRecord::create([
            'id' => 'att_'.$user->id.'_'.$date,
            'pengguna_id' => $user->id,
            'nama_karyawan' => $user->nama,
            'tanggal' => $date,
            'jam_masuk' => '08:00:00',
            'status_lokasi' => $location,
            'status_kehadiran' => $status,
            'menit_keterlambatan' => $lateMinutes,
        ]);
    }

    private function dailyLog(User $user, string $date, string $notes): void
    {
        DailyTaskLog::create([
            'pengguna_id' => $user->id,
            'nama_karyawan' => $user->nama,
            'tanggal' => $date,
            'daftar_tugas' => [],
            'catatan' => $notes,
        ]);
    }

    private function adjustment(User $user, string $source, int $points): void
    {
        PointEntry::create([
            'pengguna_id' => $user->id,
            'sumber' => $source === 'TUGAS' ? PointEntry::SOURCE_TASK : PointEntry::SOURCE_ADJUSTMENT,
            'referensi' => $source === 'TUGAS' ? 'tsk_'.$user->id : null,
            'poin' => $points,
            'keterangan' => 'Poin uji',
            'tanggal' => '2026-12-02',
        ]);
    }

    private function setTaskStatus(User $actor, string $status): void
    {
        Sanctum::actingAs($actor);
        $this->putJson('/api/kanban-tasks/tsk_landing', ['status_tugas' => $status])->assertOk();
    }

    /**
     * @return list<string>
     */
    private function workdaysOfNovember(): array
    {
        $workdays = [];
        for ($day = CarbonImmutable::create(2026, 11, 1); $day->month === 11; $day = $day->addDay()) {
            if (! $day->isWeekend()) {
                $workdays[] = $day->toDateString();
            }
        }

        return $workdays;
    }
}
