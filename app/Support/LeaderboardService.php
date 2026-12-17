<?php

namespace App\Support;

use App\Models\AttendanceRecord;
use App\Models\KanbanTask;
use App\Models\LeaveRequest;
use App\Models\MonthlyWinner;
use App\Models\PointEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Menghitung poin leaderboard karyawan per bulan kalender (WIB).
 *
 * Semua angka poin ada di konstanta berikut:
 * - Hadir tepat waktu +10 (hari kerja Senin-Jumat); terlambat atau di luar jangkauan 0.
 * - Sebulan penuh tepat waktu +30 (izin/cuti/sakit yang disetujui tidak memutus).
 * - Tugas di-ACC Admin sesuai prioritas (LOW 10, MEDIUM 15, HIGH 25, URGENT 35).
 * - Tugas diserahkan sebelum/pada tenggat +5, sesudah tenggat -5.
 * - Tugas di-ACC tanpa revisi +10.
 * - Koreksi manual Admin (dengan alasan).
 *
 * Poin presensi dihitung langsung dari tabel presensi; poin tugas dan koreksi dicatat di riwayat_poin.
 */
class LeaderboardService
{
    public const TIMEZONE = 'Asia/Jakarta';

    public const POINTS_ON_TIME = 10;

    public const POINTS_PERFECT_MONTH = 30;

    /** @var array<string, int> */
    public const TASK_PRIORITY_POINTS = [
        'LOW' => 10,
        'MEDIUM' => 15,
        'HIGH' => 25,
        'URGENT' => 35,
    ];

    public const POINTS_TASK_BEFORE_DEADLINE = 5;

    public const POINTS_TASK_AFTER_DEADLINE = -5;

    public const POINTS_TASK_WITHOUT_REVISION = 10;

    /** Kategori izin yang tidak memberi poin tetapi juga tidak memutus sebulan penuh. */
    private const NEUTRAL_LEAVE_CATEGORIES = ['LEAVE', 'CUTI', 'SICK'];

    public const CATEGORY_ATTENDANCE = 'PRESENSI';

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
            return [$right['total_poin'], $right['hari_tepat_waktu'], $left['terakhir_dapat_poin'] ?? '9999-99-99', $left['nama']]
                <=> [$left['total_poin'], $left['hari_tepat_waktu'], $right['terakhir_dapat_poin'] ?? '9999-99-99', $right['nama']];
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
            ->where('peran', 'EMPLOYEE')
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
        $parts = ['prioritas '.$priority.' +'.$points];

        if ($task->tenggat_waktu) {
            $submittedAt = $task->waktu_diserahkan
                ? CarbonImmutable::parse($task->waktu_diserahkan)->setTimezone(self::TIMEZONE)
                : $this->now();
            $isOnDeadline = $submittedAt->toDateString() <= substr((string) $task->tenggat_waktu, 0, 10);
            $deadlinePoints = $isOnDeadline ? self::POINTS_TASK_BEFORE_DEADLINE : self::POINTS_TASK_AFTER_DEADLINE;
            $points += $deadlinePoints;
            $parts[] = ($isOnDeadline ? 'sebelum tenggat +' : 'lewat tenggat ').$deadlinePoints;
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
            ['aktivitas' => 'Hadir tepat waktu (WFO, WFH/Dinas disetujui)', 'poin' => '+'.self::POINTS_ON_TIME],
            ['aktivitas' => 'Sebulan penuh tepat waktu (izin/cuti/sakit resmi tidak memutus)', 'poin' => '+'.self::POINTS_PERFECT_MONTH],
            ['aktivitas' => 'Tugas di-ACC Admin (Low / Medium / High / Urgent)', 'poin' => $priorityText],
            ['aktivitas' => 'Tugas diserahkan sebelum / sesudah tenggat', 'poin' => '+'.self::POINTS_TASK_BEFORE_DEADLINE.' / '.self::POINTS_TASK_AFTER_DEADLINE],
            ['aktivitas' => 'Tugas di-ACC tanpa revisi', 'poin' => '+'.self::POINTS_TASK_WITHOUT_REVISION],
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
            ->where('peran', 'EMPLOYEE')
            ->where('status', 'ACTIVE')
            ->orderBy('nama')
            ->get();
    }

    /**
     * @return list<string>
     */
    private function categories(): array
    {
        return [self::CATEGORY_ATTENDANCE, self::CATEGORY_TASK, self::CATEGORY_ADJUSTMENT];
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

        $isPeriodComplete = $cutoffDate === null && $this->today()->greaterThan($periodEnd);
        $workdays = $this->workdaysBetween($periodStart, $lastDate);
        $attendanceByUser = AttendanceRecord::query()
            ->whereIn('pengguna_id', $userIds)
            ->whereBetween('tanggal', $range)
            ->get()
            ->groupBy('pengguna_id')
            ->map(fn (Collection $records) => $records->keyBy(fn (AttendanceRecord $record): string => substr((string) $record->tanggal, 0, 10)));
        $leaveDays = $this->neutralLeaveDays($userIds, $range[0], $range[1]);

        foreach ($users as $user) {
            $userId = (string) $user->id;
            $eventsByUser[$userId] = $this->attendanceEvents(
                $user,
                $workdays,
                $attendanceByUser[$userId] ?? collect(),
                $leaveDays[$userId] ?? [],
                $isPeriodComplete ? $periodEnd : null,
            );
        }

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
     * Poin presensi harian dan bonus sebulan penuh.
     *
     * @param  list<string>  $workdays
     * @param  Collection<string, AttendanceRecord>  $attendanceByDate
     * @param  array<string, true>  $leaveDays
     * @return list<array{tanggal: string, kategori: string, poin: int, keterangan: string, tepat_waktu: bool}>
     */
    private function attendanceEvents(User $user, array $workdays, Collection $attendanceByDate, array $leaveDays, ?CarbonImmutable $completedPeriodEnd): array
    {
        $events = [];
        $joinDate = $user->tanggal_bergabung ? substr((string) $user->tanggal_bergabung, 0, 10) : null;
        $isPerfectMonth = true;
        $todayString = $this->today()->toDateString();

        foreach ($workdays as $workday) {
            $record = $attendanceByDate[$workday] ?? null;

            if ($record === null || strtoupper((string) $record->status_lokasi) === 'OUT_OF_RANGE') {
                $isSkipped = isset($leaveDays[$workday]) || ($record === null && $workday === $todayString);
                if (! $isSkipped && ($joinDate === null || $workday >= $joinDate)) {
                    $isPerfectMonth = false;
                }

                continue;
            }

            if (strtoupper((string) $record->status_kehadiran) === 'LATE') {
                $isPerfectMonth = false;

                continue;
            }

            $events[] = $this->event($workday, self::CATEGORY_ATTENDANCE, self::POINTS_ON_TIME, 'Hadir tepat waktu', true);
        }

        $joinedBeforePeriodEnd = $completedPeriodEnd !== null
            && ($joinDate === null || $joinDate <= $completedPeriodEnd->toDateString());

        if ($joinedBeforePeriodEnd && $isPerfectMonth && $events !== []) {
            $events[] = $this->event($completedPeriodEnd->toDateString(), self::CATEGORY_ATTENDANCE, self::POINTS_PERFECT_MONTH, 'Bonus sebulan penuh tepat waktu');
        }

        return $events;
    }

    /**
     * Tanggal izin/cuti/sakit yang disetujui per karyawan.
     *
     * @param  list<string>  $userIds
     * @return array<string, array<string, true>>
     */
    private function neutralLeaveDays(array $userIds, string $startString, string $endString): array
    {
        $days = [];
        $leaves = LeaveRequest::query()
            ->whereIn('pengguna_id', $userIds)
            ->where('status_pengajuan', 'APPROVED')
            ->whereIn('kategori_izin', self::NEUTRAL_LEAVE_CATEGORIES)
            ->where('tanggal_mulai', '<=', $endString)
            ->where('tanggal_selesai', '>=', $startString)
            ->get();

        foreach ($leaves as $leave) {
            $cursor = CarbonImmutable::parse(substr((string) $leave->tanggal_mulai, 0, 10), self::TIMEZONE);
            $leaveEnd = CarbonImmutable::parse(substr((string) $leave->tanggal_selesai, 0, 10), self::TIMEZONE);
            while ($cursor->lessThanOrEqualTo($leaveEnd)) {
                $days[(string) $leave->pengguna_id][$cursor->toDateString()] = true;
                $cursor = $cursor->addDay();
            }
        }

        return $days;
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
