<?php

namespace App\Support;

use App\Models\AttendanceRecord;
use App\Models\DailyTaskLog;
use App\Models\KanbanTask;
use App\Models\MonthlyWinner;
use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Menghitung poin leaderboard karyawan per bulan kalender (WIB).
 *
 * Semua angka poin ada di konstanta berikut:
 * - Hadir tepat waktu +5 (hari kerja Senin-Jumat); terlambat atau di luar jangkauan 0.
 * - Mengisi logbook di hari kerja, pada hari itu juga, minimal 3 huruf: +2 (maks. 1x/hari).
 * - Tugas di-ACC Admin sesuai prioritas (LOW 10, MEDIUM 15, HIGH 25, URGENT 35).
 * - Tugas diserahkan sebelum/pada tenggat +5; terlambat 0.
 * - Tugas di-ACC tanpa revisi +10 (sekali per tugas).
 * - Koreksi manual Admin (dengan alasan).
 *
 * Poin presensi dan logbook dihitung langsung dari tabelnya; poin tugas dan koreksi dicatat di riwayat_poin.
 */
class LeaderboardService
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const POINTS_ON_TIME = 5;

    public const POINTS_DAILY_LOG = 2;

    public const MIN_LOG_LETTERS = 3;

    /** @var array<string, int> */
    public const TASK_PRIORITY_POINTS = [
        'LOW' => 10,
        'MEDIUM' => 15,
        'HIGH' => 25,
        'URGENT' => 35,
    ];

    public const POINTS_TASK_BEFORE_DEADLINE = 5;

    public const POINTS_TASK_WITHOUT_REVISION = 10;

    public const CATEGORY_ATTENDANCE = 'PRESENSI';

    public const CATEGORY_DAILY_LOG = 'LOGBOOK';

    public const CATEGORY_TASK = 'TUGAS';

    public const CATEGORY_ADJUSTMENT = 'KOREKSI';

    /**
     * Menyusun peringkat lengkap untuk satu periode.
     *
     * @return list<array{rank: int, user_id: string, nama: string, foto: ?string, divisi: ?string, jabatan: ?string, total_poin: int, hari_tepat_waktu: int, rincian: array<string, int>, terakhir_dapat_poin: ?string}>
     */
    public function ranking(string $period, ?CarbonImmutable $cutoffDate = null): array
    {
        $participants = $this->participants();
        $eventsByUser = $this->collectEvents($participants, $period, $cutoffDate);

        $rows = $participants->map(function (User $participant) use ($eventsByUser): array {
            $breakdown = array_fill_keys($this->categories(), 0);
            $onTimeDays = 0;
            $lastEarnedDate = null;

            foreach ($eventsByUser[$participant->id] ?? [] as $event) {
                $breakdown[$event['kategori']] += $event['poin'];
                $onTimeDays += $event['tepat_waktu'] ? 1 : 0;
                if ($event['poin'] > 0 && ($lastEarnedDate === null || $event['tanggal'] > $lastEarnedDate)) {
                    $lastEarnedDate = $event['tanggal'];
                }
            }

            return [
                'rank' => 0,
                'user_id' => (string) $participant->id,
                'nama' => (string) $participant->nama,
                'foto' => $participant->foto_profil,
                'divisi' => $participant->divisi,
                'jabatan' => $participant->jabatan,
                'total_poin' => max(0, array_sum($breakdown)),
                'hari_tepat_waktu' => $onTimeDays,
                'rincian' => $breakdown,
                'terakhir_dapat_poin' => $lastEarnedDate,
            ];
        })->sort(function (array $left, array $right): int {
            return [$right['total_poin'], $right['rincian'][self::CATEGORY_TASK], $right['hari_tepat_waktu'], $left['terakhir_dapat_poin'] ?? '9999-99-99', $left['nama']]
                <=> [$left['total_poin'], $left['rincian'][self::CATEGORY_TASK], $left['hari_tepat_waktu'], $right['terakhir_dapat_poin'] ?? '9999-99-99', $right['nama']];
        })->values()->all();

        foreach ($rows as $index => $row) {
            $rows[$index]['rank'] = $index + 1;
        }

        return $rows;
    }

    /**
     * Peringkat periode beserta perubahan posisi dibanding satu minggu sebelumnya.
     *
     * @return list<array<string, mixed>>
     */
    public function rankingWithMovement(string $period): array
    {
        $rows = $this->ranking($period);
        [$periodStart, $periodEnd] = $this->periodBounds($period);
        $previousCutoff = $this->today()->min($periodEnd)->subDays(7);

        $previousRanks = [];
        if ($previousCutoff->greaterThanOrEqualTo($periodStart)) {
            foreach ($this->ranking($period, $previousCutoff) as $previousRow) {
                if ($previousRow['total_poin'] > 0) {
                    $previousRanks[$previousRow['user_id']] = $previousRow['rank'];
                }
            }
        }

        return array_map(function (array $row) use ($previousRanks): array {
            $previousRank = $previousRanks[$row['user_id']] ?? null;
            $row['peringkat_sebelumnya'] = $previousRank;
            $row['perubahan'] = $previousRank === null ? null : $previousRank - $row['rank'];

            return $row;
        }, $rows);
    }

    /**
     * Rincian setiap kejadian poin milik satu karyawan, terbaru lebih dulu.
     *
     * @return list<array{tanggal: string, kategori: string, poin: int, keterangan: string}>
     */
    public function pointEventsFor(User $user, string $period): array
    {
        $events = $this->collectEvents(collect([$user]), $period)[$user->id] ?? [];

        usort($events, fn (array $left, array $right): int => [$right['tanggal'], $right['poin']] <=> [$left['tanggal'], $left['poin']]);

        return array_map(fn (array $event): array => [
            'tanggal' => $event['tanggal'],
            'kategori' => $event['kategori'],
            'poin' => $event['poin'],
            'keterangan' => $event['keterangan'],
        ], $events);
    }

    /**
     * Mengunci 3 besar periode yang sudah selesai ke tabel pemenang_bulanan.
     *
     * @return list<array<string, mixed>>
     */
    public function finalizeWinners(string $period): array
    {
        $winners = array_values(array_filter(
            array_slice($this->ranking($period), 0, 3),
            fn (array $row): bool => $row['total_poin'] > 0
        ));

        MonthlyWinner::query()->where('periode', $period)->delete();

        foreach ($winners as $winner) {
            MonthlyWinner::create([
                'periode' => $period,
                'peringkat' => $winner['rank'],
                'pengguna_id' => $winner['user_id'],
                'nama_karyawan' => $winner['nama'],
                'foto_karyawan' => $winner['foto'],
                'divisi' => $winner['divisi'],
                'total_poin' => $winner['total_poin'],
            ]);
        }

        return $winners;
    }

    /**
     * Poin yang baru masuk untuk satu karyawan sejak waktu tertentu, dipakai untuk notifikasi.
     *
     * @return list<array{id: string, poin: int, keterangan: string, waktu: string}>
     */
    public function recentPointsFor(User $user, CarbonImmutable $since): array
    {
        $sinceLocal = $since->setTimezone(config('app.timezone'));
        $userId = (string) $user->id;
        $recent = [];

        AttendanceRecord::query()
            ->where('pengguna_id', $userId)
            ->where('created_at', '>', $sinceLocal)
            ->get()
            ->each(function (AttendanceRecord $record) use (&$recent): void {
                $date = CarbonImmutable::parse(substr((string) $record->tanggal, 0, 10), self::TIMEZONE);
                if (! $date->isWeekend() && $this->isAttendancePointEligible($record)) {
                    $recent[] = $this->recentEntry('att_'.$record->id, self::POINTS_ON_TIME, 'Hadir tepat waktu', $record->created_at);
                }
            });

        DailyTaskLog::query()
            ->where('pengguna_id', $userId)
            ->where('updated_at', '>', $sinceLocal)
            ->get()
            ->each(function (DailyTaskLog $log) use (&$recent): void {
                $date = CarbonImmutable::parse(substr((string) $log->getRawOriginal('tanggal'), 0, 10), self::TIMEZONE);
                if (! $date->isWeekend() && $this->isLogPointEligible($log)) {
                    $recent[] = $this->recentEntry('log_'.$log->id, self::POINTS_DAILY_LOG, 'Mengisi logbook harian', $log->updated_at ?? $log->created_at);
                }
            });

        PointEntry::query()
            ->where('pengguna_id', $userId)
            ->where('created_at', '>', $sinceLocal)
            ->get()
            ->each(function (PointEntry $entry) use (&$recent): void {
                $recent[] = $this->recentEntry('pt_'.$entry->id, (int) $entry->poin, (string) $entry->keterangan, $entry->created_at);
            });

        usort($recent, fn (array $left, array $right): int => $left['waktu'] <=> $right['waktu']);

        return $recent;
    }

    /**
     * @return array{id: string, poin: int, keterangan: string, waktu: string}
     */
    private function recentEntry(string $id, int $points, string $description, mixed $createdAt): array
    {
        return [
            'id' => $id,
            'poin' => $points,
            'keterangan' => $description,
            'waktu' => CarbonImmutable::parse($createdAt)->toIso8601String(),
        ];
    }

    /**
     * Menyelaraskan poin tugas di riwayat_poin dengan status tugas terkini.
     */
    public function syncTaskPoints(KanbanTask $task): void
    {
        $taskReference = (string) $task->id;

        if (strtoupper((string) $task->status_tugas) !== 'REVIEWED') {
            $this->removeTaskPoints($taskReference);

            return;
        }

        $employeeIds = User::query()
            ->whereIn('id', $this->taskAssigneeIds($task))
            ->whereIn('peran', ['EMPLOYEE', 'ADMIN'])
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->all();

        PointEntry::query()
            ->where('sumber', PointEntry::SOURCE_TASK)
            ->where('referensi', $taskReference)
            ->whereNotIn('pengguna_id', $employeeIds)
            ->delete();

        [$points, $description] = $this->taskPoints($task);

        foreach ($employeeIds as $employeeId) {
            $entry = PointEntry::query()->firstOrNew([
                'pengguna_id' => $employeeId,
                'sumber' => PointEntry::SOURCE_TASK,
                'referensi' => $taskReference,
            ]);
            $entry->poin = $points;
            $entry->keterangan = $description;
            $entry->tanggal ??= $this->today()->toDateString();
            $entry->save();
        }
    }

    /**
     * Menghapus poin tugas, misalnya ketika tugas dihapus atau ACC dibatalkan.
     */
    public function removeTaskPoints(string $taskReference): void
    {
        PointEntry::query()
            ->where('sumber', PointEntry::SOURCE_TASK)
            ->where('referensi', $taskReference)
            ->delete();
    }

    /**
     * Poin satu tugas yang sudah di-ACC beserta penjelasannya.
     *
     * @return array{0: int, 1: string}
     */
    public function taskPoints(KanbanTask $task): array
    {
        $priority = strtoupper((string) $task->prioritas);
        if (! isset(self::TASK_PRIORITY_POINTS[$priority])) {
            $priority = 'MEDIUM';
        }

        $points = self::TASK_PRIORITY_POINTS[$priority];
        $title = InputSanitizer::truncateStr((string) $task->judul_tugas, 200) ?? '';
        $parts = [ucfirst(strtolower($priority)).' +'.$points];

        if ($task->tenggat_waktu) {
            $submittedAt = $task->waktu_diserahkan
                ? CarbonImmutable::parse($task->waktu_diserahkan)->setTimezone(self::TIMEZONE)
                : $this->now();
            if ($submittedAt->toDateString() <= substr((string) $task->tenggat_waktu, 0, 10)) {
                $points += self::POINTS_TASK_BEFORE_DEADLINE;
                $parts[] = 'tepat tenggat +'.self::POINTS_TASK_BEFORE_DEADLINE;
            }
        }

        if ((int) ($task->jumlah_revisi ?? 0) === 0) {
            $points += self::POINTS_TASK_WITHOUT_REVISION;
            $parts[] = 'tanpa revisi +'.self::POINTS_TASK_WITHOUT_REVISION;
        }

        return [$points, 'Tugas "'.$title.'" di-ACC ('.implode(', ', $parts).')'];
    }

    /**
     * Aturan poin dalam bentuk yang bisa ditampilkan ke pengguna.
     *
     * @return list<array{aktivitas: string, poin: string}>
     */
    public function pointRules(): array
    {
        $priorityText = collect(self::TASK_PRIORITY_POINTS)
            ->map(fn (int $points): string => '+'.$points)
            ->implode(' / ');

        return [
            ['aktivitas' => 'Hadir tepat waktu (WFO, WFH/Dinas yang disetujui)', 'poin' => '+'.self::POINTS_ON_TIME],
            ['aktivitas' => 'Mengisi logbook di hari kerja (maks. 1x/hari)', 'poin' => '+'.self::POINTS_DAILY_LOG],
            ['aktivitas' => 'Tugas selesai (Low / Medium / High / Urgent)', 'poin' => $priorityText],
            ['aktivitas' => 'Tugas diserahkan sebelum tenggat', 'poin' => '+'.self::POINTS_TASK_BEFORE_DEADLINE],
            ['aktivitas' => 'Tugas selesai tanpa revisi (maks. 1x per tugas)', 'poin' => '+'.self::POINTS_TASK_WITHOUT_REVISION],
        ];
    }

    /**
     * Rentang tanggal awal dan akhir sebuah periode YYYY-MM.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public function periodBounds(string $period): array
    {
        $start = CarbonImmutable::createFromFormat('!Y-m', $period, self::TIMEZONE);

        return [$start->startOfMonth(), $start->endOfMonth()->startOfDay()];
    }

    public function isValidPeriod(string $period): bool
    {
        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1;
    }

    public function currentPeriod(): string
    {
        return $this->today()->format('Y-m');
    }

    /**
     * Karyawan aktif yang ikut diperingkat.
     *
     * @return Collection<int, User>
     */
    public function participants(): Collection
    {
        return User::query()
            ->whereIn('peran', ['EMPLOYEE', 'ADMIN'])
            ->where('status', 'ACTIVE')
            ->orderBy('nama')
            ->get();
    }

    /**
     * @return list<string>
     */
    private function categories(): array
    {
        return [self::CATEGORY_ATTENDANCE, self::CATEGORY_DAILY_LOG, self::CATEGORY_TASK, self::CATEGORY_ADJUSTMENT];
    }

    /**
     * Mengumpulkan seluruh kejadian poin per karyawan dalam satu periode.
     *
     * @param  Collection<int, User>  $users
     * @return array<string, list<array{tanggal: string, kategori: string, poin: int, keterangan: string, tepat_waktu: bool}>>
     */
    private function collectEvents(Collection $users, string $period, ?CarbonImmutable $cutoffDate = null): array
    {
        [$periodStart, $periodEnd] = $this->periodBounds($period);
        $lastDate = $periodEnd->min($this->today());
        if ($cutoffDate !== null) {
            $lastDate = $lastDate->min($cutoffDate);
        }

        $userIds = $users->pluck('id')->map(fn ($id): string => (string) $id)->all();
        $eventsByUser = array_fill_keys($userIds, []);
        if ($userIds === [] || $lastDate->lessThan($periodStart)) {
            return $eventsByUser;
        }

        $range = [$periodStart->toDateString(), $lastDate->toDateString()];

        $workdays = array_flip($this->workdaysBetween($periodStart, $lastDate));

        AttendanceRecord::query()
            ->whereIn('pengguna_id', $userIds)
            ->whereBetween('tanggal', $range)
            ->get()
            ->each(function (AttendanceRecord $record) use (&$eventsByUser, $workdays): void {
                $date = substr((string) $record->tanggal, 0, 10);

                if (isset($workdays[$date]) && $this->isAttendancePointEligible($record)) {
                    $eventsByUser[(string) $record->pengguna_id][] = $this->event($date, self::CATEGORY_ATTENDANCE, self::POINTS_ON_TIME, 'Hadir tepat waktu', true);
                }
            });

        DailyTaskLog::query()
            ->whereIn('pengguna_id', $userIds)
            ->whereBetween('tanggal', $range)
            ->get()
            ->each(function (DailyTaskLog $log) use (&$eventsByUser, $workdays): void {
                $date = substr((string) $log->getRawOriginal('tanggal'), 0, 10);

                if (isset($workdays[$date]) && $this->isLogPointEligible($log)) {
                    $eventsByUser[(string) $log->pengguna_id][] = $this->event($date, self::CATEGORY_DAILY_LOG, self::POINTS_DAILY_LOG, 'Mengisi logbook');
                }
            });

        PointEntry::query()
            ->whereIn('pengguna_id', $userIds)
            ->whereBetween('tanggal', $range)
            ->get()
            ->each(function (PointEntry $entry) use (&$eventsByUser): void {
                $eventsByUser[(string) $entry->pengguna_id][] = $this->event(
                    substr((string) $entry->getRawOriginal('tanggal'), 0, 10),
                    $entry->sumber === PointEntry::SOURCE_TASK ? self::CATEGORY_TASK : self::CATEGORY_ADJUSTMENT,
                    (int) $entry->poin,
                    (string) $entry->keterangan,
                );
            });

        return $eventsByUser;
    }

    /**
     * Presensi hanya memberi poin bila tepat waktu dan berada di dalam jangkauan kantor.
     */
    private function isAttendancePointEligible(AttendanceRecord $record): bool
    {
        return strtoupper((string) $record->status_lokasi) !== 'OUT_OF_RANGE'
            && strtoupper((string) $record->status_kehadiran) !== 'LATE';
    }

    /**
     * Logbook hanya memberi poin bila diisi pada tanggal yang sama dan memuat minimal 3 huruf.
     */
    private function isLogPointEligible(DailyTaskLog $log): bool
    {
        $date = substr((string) $log->getRawOriginal('tanggal'), 0, 10);

        return $log->created_at?->setTimezone(self::TIMEZONE)->toDateString() === $date
            && $this->countLogLetters($log) >= self::MIN_LOG_LETTERS;
    }

    /**
     * Jumlah huruf isi logbook (catatan dan daftar tugas).
     */
    private function countLogLetters(DailyTaskLog $log): int
    {
        $texts = [(string) $log->catatan];
        $items = is_array($log->daftar_tugas) ? $log->daftar_tugas : [];
        array_walk_recursive($items, function (mixed $value) use (&$texts): void {
            if (is_string($value)) {
                $texts[] = $value;
            }
        });

        return (int) preg_match_all('/\p{L}/u', implode(' ', $texts));
    }

    /**
     * Hari kerja (Senin-Jumat) dalam rentang tanggal.
     *
     * @return list<string>
     */
    private function workdaysBetween(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $workdays = [];
        for ($cursor = $start; $cursor->lessThanOrEqualTo($end); $cursor = $cursor->addDay()) {
            if (! $cursor->isWeekend()) {
                $workdays[] = $cursor->toDateString();
            }
        }

        return $workdays;
    }

    /**
     * @return list<string>
     */
    private function taskAssigneeIds(KanbanTask $task): array
    {
        $ids = $task->ditugaskan_ke ? [(string) $task->ditugaskan_ke] : [];

        foreach (is_array($task->daftar_anggota) ? $task->daftar_anggota : [] as $member) {
            if (is_array($member) && isset($member['id'])) {
                $ids[] = (string) $member['id'];
            } elseif (is_string($member) || is_int($member)) {
                $ids[] = (string) $member;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array{tanggal: string, kategori: string, poin: int, keterangan: string, tepat_waktu: bool}
     */
    private function event(string $date, string $category, int $points, string $description, bool $isOnTimeDay = false): array
    {
        return [
            'tanggal' => $date,
            'kategori' => $category,
            'poin' => $points,
            'keterangan' => $description,
            'tepat_waktu' => $isOnTimeDay,
        ];
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::now(self::TIMEZONE);
    }

    private function today(): CarbonImmutable
    {
        return $this->now()->startOfDay();
    }
}
