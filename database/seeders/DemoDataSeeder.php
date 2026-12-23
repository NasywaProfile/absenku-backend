<?php

namespace Database\Seeders;

use App\Models\KanbanTask;
use App\Models\PointEntry;
use App\Support\LeaderboardService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Data contoh: 5 karyawan dengan seluruh fitur sudah terpakai
 * (presensi, logbook, tugas, izin, diskusi, leaderboard, pemenang bulanan).
 *
 * Jalankan: php artisan db:seed --class=DemoDataSeeder
 * Aman dijalankan berulang (data demo lama dihapus lalu dibuat ulang) dan ditolak di produksi.
 */
class DemoDataSeeder extends Seeder
{
    private const TIMEZONE = 'Asia/Jakarta';

    private const ADMIN_ID = 'usr_super_admin';

    /**
     * Profil karyawan. `punctual` = peluang hadir tepat waktu, `logbook` = peluang mengisi logbook di hari yang sama.
     *
     * @var list<array{id: string, nama: string, email: string, divisi: string, jabatan: string, tipe: string, punctual: int, logbook: int}>
     */
    private const EMPLOYEES = [
        ['id' => 'usr_demo_1', 'nama' => 'Raka Pratama', 'email' => 'raka@demo.absenku.test', 'divisi' => 'Teknologi & IT', 'jabatan' => 'Fullstack Developer', 'tipe' => 'PERMANENT', 'punctual' => 95, 'logbook' => 95],
        ['id' => 'usr_demo_2', 'nama' => 'Salsa Amelia', 'email' => 'salsa@demo.absenku.test', 'divisi' => 'Desain & Produk', 'jabatan' => 'UI/UX Designer', 'tipe' => 'PERMANENT', 'punctual' => 85, 'logbook' => 85],
        ['id' => 'usr_demo_3', 'nama' => 'Dimas Wahyu', 'email' => 'dimas@demo.absenku.test', 'divisi' => 'Teknologi & IT', 'jabatan' => 'Backend Developer', 'tipe' => 'CONTRACT', 'punctual' => 70, 'logbook' => 70],
        ['id' => 'usr_demo_4', 'nama' => 'Putri Anindya', 'email' => 'putri@demo.absenku.test', 'divisi' => 'Pemasaran', 'jabatan' => 'Content Strategist', 'tipe' => 'PERMANENT', 'punctual' => 80, 'logbook' => 55],
        ['id' => 'usr_demo_5', 'nama' => 'Bagas Saputra', 'email' => 'bagas@demo.absenku.test', 'divisi' => 'Desain & Produk', 'jabatan' => 'Magang Desain', 'tipe' => 'INTERN', 'punctual' => 60, 'logbook' => 40],
    ];

    public function run(LeaderboardService $leaderboard): void
    {
        if (app()->isProduction()) {
            $this->command?->error('DemoDataSeeder tidak boleh dijalankan di produksi.');

            return;
        }

        $this->call(DatabaseSeeder::class);

        if (! DB::table('pengguna')->where('id', self::ADMIN_ID)->exists()) {
            $this->command?->error('Akun admin (usr_super_admin) tidak ditemukan.');

            return;
        }

        $today = CarbonImmutable::now(self::TIMEZONE)->startOfDay();
        $start = $today->subMonths(2)->startOfMonth();

        $this->cleanUp();
        $this->seedUsers($start);

        $leaves = $this->seedLeaves($today);
        $this->seedAttendanceAndLogbook($start, $today, $leaves);
        $this->seedTasks($today, $leaderboard);
        $this->seedAdjustments($today);
        $this->seedDiscussions($today);

        foreach ([$today->subMonths(2)->format('Y-m'), $today->subMonth()->format('Y-m')] as $period) {
            $leaderboard->finalizeWinners($period);
        }

        $password = (string) (config('absenku.seed_dummy_password') ?: 'Demo12345');
        $this->command?->info('Data demo selesai. Login karyawan: '.implode(', ', array_column(self::EMPLOYEES, 'email')));
        $this->command?->info("Password semua akun demo: {$password}");
    }

    private function cleanUp(): void
    {
        $userIds = array_column(self::EMPLOYEES, 'id');

        foreach (['presensi', 'logbook_harian', 'pengajuan_izin', 'riwayat_poin'] as $table) {
            DB::table($table)->whereIn('pengguna_id', $userIds)->delete();
        }

        DB::table('pesan_diskusi')->where('id', 'like', 'demo_%')->delete();
        DB::table('topik_diskusi')->where('id', 'like', 'demo_%')->delete();
        DB::table('tugas_proyek')->where('id', 'like', 'demo_%')->delete();
        DB::table('pemenang_bulanan')->whereIn('pengguna_id', $userIds)->delete();
        DB::table('pengguna')->whereIn('id', $userIds)->delete();
    }

    private function seedUsers(CarbonImmutable $start): void
    {
        $hash = Hash::make((string) (config('absenku.seed_dummy_password') ?: 'Demo12345'));

        foreach (self::EMPLOYEES as $index => $employee) {
            DB::table('pengguna')->insert([
                'id' => $employee['id'],
                'nama' => $employee['nama'],
                'email' => $employee['email'],
                'password' => $hash,
                'peran' => 'EMPLOYEE',
                'status' => 'ACTIVE',
                'tipe_kepegawaian' => $employee['tipe'],
                'divisi' => $employee['divisi'],
                'jabatan' => $employee['jabatan'],
                'foto_profil' => '',
                'nomor_telepon' => '08123450'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                'tanggal_bergabung' => $start->subMonths(6 + $index)->toDateString(),
                'sisa_cuti' => 12,
                'nama_bank' => 'Bank Mandiri',
                'nomor_rekening' => '14400192837'.str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT),
                'nama_pemilik_rekening' => $employee['nama'],
                'nama_kontak_darurat' => 'Keluarga '.$employee['nama'],
                'nomor_kontak_darurat' => '08129990000',
                'alamat' => 'Kota Malang, Jawa Timur',
                'waktu_daftar' => $start->format('Y-m-d').' 08:00',
                'profil_lengkap' => true,
                'created_at' => $start,
                'updated_at' => $start,
            ]);
        }
    }

    /**
     * Pengajuan izin dari semua kategori dan status.
     *
     * @return array<string, array<string, string>> peta [pengguna_id][tanggal] => kategori untuk izin yang disetujui
     */
    private function seedLeaves(CarbonImmutable $today): array
    {
        $weekday = fn (CarbonImmutable $date): CarbonImmutable => $date->isWeekend() ? $date->next('Monday') : $date;
        $lastMonth = $today->subMonth()->startOfMonth();
        $thisMonth = $today->startOfMonth();

        // [indeks karyawan, kategori, mulai, selesai, status, alasan, alasan penolakan]
        $plans = [
            [0, 'LEAVE', $weekday($lastMonth->addDays(11)), $weekday($lastMonth->addDays(12)), 'APPROVED', 'Cuti tahunan menghadiri acara keluarga di luar kota.', null],
            [1, 'SICK', $weekday($lastMonth->addDays(17)), $weekday($lastMonth->addDays(17)), 'APPROVED', 'Demam dan flu, dianjurkan dokter untuk beristirahat.', null],
            [2, 'WFH', $weekday($lastMonth->addDays(7)), $weekday($lastMonth->addDays(8)), 'APPROVED', 'Menyelesaikan modul API dari rumah agar lebih fokus.', null],
            [3, 'BUSINESS_TRIP', $weekday($lastMonth->addDays(20)), $weekday($lastMonth->addDays(21)), 'APPROVED', 'Dinas ke kantor klien di Surabaya untuk kick-off kampanye.', null],
            [4, 'LEAVE', $weekday($lastMonth->addDays(24)), $weekday($lastMonth->addDays(24)), 'REJECTED', 'Keperluan pribadi.', 'Bertabrakan dengan deadline desain, mohon ajukan di tanggal lain.'],
            [0, 'WFH', $weekday($thisMonth->addDays(3)), $weekday($thisMonth->addDays(3)), 'APPROVED', 'Perbaikan bug produksi dari rumah.', null],
            [1, 'LEAVE', $weekday($thisMonth->addDays(2)), $weekday($thisMonth->addDays(2)), 'APPROVED', 'Izin menghadiri acara keluarga di luar kota.', null],
            [1, 'BUSINESS_TRIP', $weekday($thisMonth->addDays(8)), $weekday($thisMonth->addDays(9)), 'APPROVED', 'Dinas workshop desain produk di Jakarta.', null],
            [1, 'WFH', $weekday($thisMonth->addDays(14)), $weekday($thisMonth->addDays(15)), 'APPROVED', 'Mengerjakan eksplorasi desain sistem dari rumah.', null],
            [2, 'SICK', $weekday($thisMonth->addDays(10)), $weekday($thisMonth->addDays(10)), 'APPROVED', 'Sakit gigi, perlu tindakan dokter.', null],
            [3, 'LEAVE', $today->addDays(8), $today->addDays(9), 'PENDING', 'Cuti akhir tahun bersama keluarga.', null],
            [4, 'WFH', $today->addDays(3), $today->addDays(3), 'PENDING', 'Mengerjakan revisi desain dari rumah.', null],
            [2, 'LEAVE', $today->addDays(15), $today->addDays(17), 'PENDING', 'Cuti libur tahun baru.', null],
        ];

        $approved = [];

        foreach ($plans as $number => [$employeeIndex, $category, $from, $to, $status, $reason, $rejection]) {
            $employee = self::EMPLOYEES[$employeeIndex];
            $days = (int) $from->diffInDays($to) + 1;
            $submittedAt = $from->subDays(5)->setTime(9, 15);

            DB::table('pengajuan_izin')->insert([
                'id' => 'demo_leave_'.($number + 1),
                'pengguna_id' => $employee['id'],
                'nama_karyawan' => $employee['nama'],
                'foto_karyawan' => '',
                'divisi' => $employee['divisi'],
                'kategori_izin' => $category,
                'tanggal_mulai' => $from->toDateString(),
                'tanggal_selesai' => $to->toDateString(),
                'jumlah_hari' => $days,
                'alasan' => $reason,
                'status_pengajuan' => $status,
                'waktu_pengajuan' => $submittedAt->format('Y-m-d H:i'),
                'disetujui_oleh' => $status === 'PENDING' ? null : 'Super Admin',
                'waktu_persetujuan' => $status === 'PENDING' ? null : $submittedAt->addHours(2)->format('Y-m-d H:i'),
                'alasan_penolakan' => $rejection,
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);

            if ($status === 'APPROVED') {
                for ($date = $from; $date <= $to; $date = $date->addDay()) {
                    $approved[$employee['id']][$date->toDateString()] = $category;
                }
            }
        }

        DB::table('pengguna')->where('id', 'usr_demo_1')->decrement('sisa_cuti', 2);

        return $approved;
    }

    /**
     * @param  array<string, array<string, string>>  $leaves
     */
    private function seedAttendanceAndLogbook(CarbonImmutable $start, CarbonImmutable $today, array $leaves): void
    {
        $logTasks = [
            ['Review pull request tim', 'Memperbaiki bug tampilan dashboard', 'Rapat sinkronisasi mingguan'],
            ['Menyusun wireframe halaman baru', 'Revisi komponen sesuai masukan', 'Dokumentasi design system'],
            ['Optimasi query laporan presensi', 'Menulis unit test endpoint tugas', 'Deploy ke server staging'],
            ['Riset konten kampanye bulanan', 'Menyusun jadwal publikasi', 'Meeting dengan tim desain'],
            ['Belajar prototyping di Figma', 'Membantu menyiapkan aset desain', 'Konsultasi dengan mentor'],
        ];

        $attendance = [];
        $logs = [];

        for ($date = $start; $date <= $today; $date = $date->addDay()) {
            if ($date->isWeekend()) {
                continue;
            }

            foreach (self::EMPLOYEES as $index => $employee) {
                $category = $leaves[$employee['id']][$date->toDateString()] ?? null;

                if (in_array($category, ['LEAVE', 'SICK'], true)) {
                    continue;
                }

                $seed = crc32($employee['id'].$date->toDateString());
                $isToday = $date->equalTo($today);

                if ($isToday && $index === 4) {
                    continue;
                }

                $isOnTime = ($seed % 100) < $employee['punctual'];
                $isOutOfRange = ! $isOnTime && $category === null && $seed % 7 === 0;
                $lateMinutes = $isOnTime ? 0 : 7 + ($seed % 38);
                $arrival = $isOnTime
                    ? $date->setTime(7, 40 + ($seed % 19), $seed % 60)
                    : $date->setTime(8, 0)->addMinutes($lateMinutes)->addSeconds($seed % 60);

                $mode = $category === 'WFH' ? 'WFH' : ($category === 'BUSINESS_TRIP' ? 'DINAS' : 'WFO');
                $location = match (true) {
                    $category === 'WFH' => 'WFH_APPROVED',
                    $category === 'BUSINESS_TRIP' => 'DINAS_APPROVED',
                    $isOutOfRange => 'OUT_OF_RANGE',
                    default => 'IN_OFFICE',
                };

                $attendance[] = [
                    'id' => 'demo_att_'.$employee['id'].'_'.$date->format('Ymd'),
                    'pengguna_id' => $employee['id'],
                    'nama_karyawan' => $employee['nama'],
                    'foto_karyawan' => '',
                    'divisi' => $employee['divisi'],
                    'tipe_kepegawaian' => $employee['tipe'],
                    'tanggal' => $date->toDateString(),
                    'jam_masuk' => $arrival->format('H:i:s'),
                    'latitude' => -7.94389 + (($seed % 20) / 1000000),
                    'longitude' => 112.63221 + (($seed % 17) / 1000000),
                    'jarak_meter' => $location === 'OUT_OF_RANGE' ? 180 + ($seed % 300) : ($mode === 'WFO' ? 5 + ($seed % 60) : 0),
                    'status_lokasi' => $location,
                    'status_kehadiran' => $isOnTime ? 'ON_TIME' : 'LATE',
                    'menit_keterlambatan' => $lateMinutes,
                    'mode_kerja' => $mode,
                    'catatan' => $isOnTime ? 'Presensi masuk tepat waktu' : 'Terlambat karena kendala perjalanan',
                    'status_sinkronisasi' => 'SYNCED',
                    'created_at' => $arrival,
                    'updated_at' => $arrival,
                ];

                if ($isToday) {
                    continue;
                }

                $filledSameDay = (($seed >> 3) % 100) < $employee['logbook'];
                $hasLog = $filledSameDay || ($seed % 5 === 0);

                if (! $hasLog) {
                    continue;
                }

                $createdAt = $filledSameDay ? $date->setTime(17, 5 + ($seed % 50)) : $date->addDay()->setTime(9, 30);
                $logs[] = [
                    'pengguna_id' => $employee['id'],
                    'nama_karyawan' => $employee['nama'],
                    'tanggal' => $date->toDateString(),
                    'daftar_tugas' => json_encode($logTasks[$index]),
                    'catatan' => $filledSameDay ? 'Semua target hari ini tercapai.' : 'Diisi terlambat keesokan harinya.',
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ];
            }
        }

        foreach (array_chunk($attendance, 100) as $chunk) {
            DB::table('presensi')->insert($chunk);
        }

        foreach (array_chunk($logs, 100) as $chunk) {
            DB::table('logbook_harian')->insert($chunk);
        }
    }

    private function seedTasks(CarbonImmutable $today, LeaderboardService $leaderboard): void
    {
        $lastMonth = $today->subMonth()->startOfMonth();
        $thisMonth = $today->startOfMonth();
        $workday = fn (CarbonImmutable $date): CarbonImmutable => $date->isWeekend() ? $date->next('Monday') : $date;

        // [judul, prioritas, status, indeks petugas, tenggat, diserahkan, jumlah revisi]
        // Tepat 5 tugas di tiap proses untuk Super Admin & Karyawan (Salsa index 1 ikut di semua tahap bersama rekan tim)
        $plans = [
            // === 5 PENUGASAN (TODO) ===
            ['Desain halaman onboarding aplikasi', 'HIGH', 'TODO', [1], $today->addDays(5), null, 0],
            ['Audit aksesibilitas warna tombol', 'URGENT', 'TODO', [1], $today->subDays(4), null, 0],
            ['Migrasi database ke server baru', 'URGENT', 'TODO', [0, 1, 2], $today->addDays(10), null, 0],
            ['Riset kompetitor aplikasi presensi', 'LOW', 'TODO', [1, 3], $today->addDays(12), null, 0],
            ['Penyusunan SOP cuti & dinas luar', 'MEDIUM', 'TODO', [1, 4], $today->addDays(8), null, 0],

            // === 5 DALAM PROSES (IN_PROGRESS — 2 sedang revisi belum kirim ulang, 1 terlambat, 2 normal) ===
            ['Revisi banner promo akhir tahun', 'HIGH', 'IN_PROGRESS', [1], $today->addDays(2), null, 1],
            ['Revisi tampilan kartu leaderboard mobile', 'MEDIUM', 'IN_PROGRESS', [1, 4], $today->addDays(3), null, 1],
            ['Pembaruan panduan merek', 'MEDIUM', 'IN_PROGRESS', [1, 4], $today->subDays(5), null, 0],
            ['Strategi konten media sosial Januari', 'MEDIUM', 'IN_PROGRESS', [1, 3], $today->addDays(6), null, 0],
            ['Integrasi notifikasi email izin', 'HIGH', 'IN_PROGRESS', [1, 2], $today->addDays(5), null, 0],

            // === 5 TINJAUAN TUGAS (DONE — 2 hasil kirim ulang revisi v2 + 3 pengumpulan pertama) ===
            ['Perbaikan alur onboarding karyawan baru', 'MEDIUM', 'DONE', [1], $today->addDays(3), $today, 1],
            ['Finalisasi aset ikon sidebar v2', 'MEDIUM', 'DONE', [1], $today->addDays(1), $today, 1],
            ['Ekspor rekap presensi ke Excel', 'HIGH', 'DONE', [0, 1], $today->addDays(2), $today->subDay(), 0],
            ['Prototipe interaktif menu pengajuan izin', 'MEDIUM', 'DONE', [1], $today->addDays(4), $today, 0],
            ['Optimasi performa tabel riwayat presensi', 'URGENT', 'DONE', [1, 2], $today->addDays(1), $today, 0],

            // === 5 SELESAI (REVIEWED — sudah di-ACC) ===
            ['Audit keamanan endpoint API', 'URGENT', 'REVIEWED', [0, 1, 2], $workday($lastMonth->addDays(9)), $workday($lastMonth->addDays(8)), 0],
            ['Redesain halaman profil karyawan', 'HIGH', 'REVIEWED', [1], $workday($lastMonth->addDays(14)), $workday($lastMonth->addDays(15)), 1],
            ['Penyusunan kalender konten November', 'MEDIUM', 'REVIEWED', [1, 3], $workday($lastMonth->addDays(18)), $workday($lastMonth->addDays(16)), 0],
            ['Komponen leaderboard responsif', 'URGENT', 'REVIEWED', [0, 1], $workday($thisMonth->addDays(9)), $workday($thisMonth->addDays(9)), 1],
            ['Pembaruan tipografi kartu presensi', 'LOW', 'REVIEWED', [1], $today->subDays(3), $today->subDays(4), 0],
        ];

        foreach ($plans as $number => [$title, $priority, $status, $assigneeIndexes, $deadline, $submitted, $revisions]) {
            $assignees = array_map(fn (int $i): array => self::EMPLOYEES[$i], $assigneeIndexes);
            $first = $assignees[0];
            $createdAt = ($submitted ?? $today)->subDays(10)->setTime(9, 0);
            $submittedAt = $submitted?->setTime(15, 30);

            $slug = preg_replace('/[^a-z0-9]+/i', '_', mb_strtolower($title));
            $slug = trim((string) $slug, '_');
            $shortSlug = substr($slug, 0, 28);

            // 1. Lampiran Pemberi Tugas (selalu ada di tahap Penugasan / TODO)
            $attachments = [[
                'id' => 'att_giver_'.($number + 1),
                'name' => 'Brief_'.$shortSlug.'.pdf',
                'type' => 'FILE',
                'url' => 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf',
                'fileType' => 'application/pdf',
                'fileSize' => '1.1 MB',
                'uploadedBy' => self::ADMIN_ID,
                'uploadedByName' => 'Super Admin',
                'uploadedAt' => $createdAt->format('Y-m-d H:i'),
                'stage' => 'TODO',
            ]];

            $activities = [[
                'id' => 'demo_act_'.($number + 1).'_1',
                'type' => 'CREATED',
                'userId' => self::ADMIN_ID,
                'userName' => 'Super Admin',
                'userRole' => 'SUPER_ADMIN',
                'timestamp' => $createdAt->toIso8601String(),
                'notes' => 'Tugas dibuat dan ditugaskan.',
            ]];

            if ($status !== 'TODO') {
                $activities[] = [
                    'id' => 'demo_act_'.($number + 1).'_2',
                    'type' => 'STARTED',
                    'userId' => $first['id'],
                    'userName' => $first['nama'],
                    'userRole' => 'EMPLOYEE',
                    'timestamp' => $createdAt->addDay()->toIso8601String(),
                    'notes' => 'Mulai dikerjakan.',
                ];
            }

            // 2. Lampiran progres / pengumpulan karyawan & lampiran revisi PIC sesuai logika proses
            if ($status === 'IN_PROGRESS' && $revisions === 0 && ($number % 2 === 0)) {
                $attachments[] = [
                    'id' => 'att_wip_'.($number + 1),
                    'name' => 'Draft_'.$shortSlug,
                    'type' => 'LINK',
                    'url' => 'https://www.figma.com/design/intime-draft-'.($number + 1),
                    'uploadedBy' => $first['id'],
                    'uploadedByName' => $first['nama'],
                    'uploadedAt' => $createdAt->addDays(2)->format('Y-m-d H:i'),
                    'stage' => 'DONE',
                ];
            }

            if ($revisions > 0) {
                // Pengumpulan versi awal sebelum revisi (otomatis bertag "Sebelumnya")
                $attachments[] = [
                    'id' => 'att_prev_'.($number + 1),
                    'name' => 'Hasil_v1_'.$shortSlug.'.pdf',
                    'type' => 'FILE',
                    'url' => 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf',
                    'fileType' => 'application/pdf',
                    'fileSize' => '1.8 MB',
                    'uploadedBy' => $first['id'],
                    'uploadedByName' => $first['nama'],
                    'uploadedAt' => $createdAt->addDays(3)->format('Y-m-d H:i'),
                    'stage' => 'DONE',
                ];
            }

            for ($revision = 1; $revision <= $revisions; $revision++) {
                $revTime = $createdAt->addDays(4 + $revision);
                $activities[] = [
                    'id' => 'demo_act_'.($number + 1).'_r'.$revision,
                    'type' => 'REVISION_REQUESTED',
                    'userId' => self::ADMIN_ID,
                    'userName' => 'Super Admin',
                    'userRole' => 'SUPER_ADMIN',
                    'timestamp' => $revTime->format('Y-m-d H:i'),
                    'notes' => 'Mohon sesuaikan beberapa bagian sesuai catatan dan referensi terlampir.',
                    'attachments' => [[
                        'id' => 'att_rev_ref_'.($number + 1).'_'.$revision,
                        'name' => 'Catatan_Revisi_v'.$revision.'.pdf',
                        'type' => 'FILE',
                        'url' => 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf',
                        'fileType' => 'application/pdf',
                        'fileSize' => '640 KB',
                        'uploadedBy' => self::ADMIN_ID,
                        'uploadedByName' => 'Super Admin',
                        'uploadedAt' => $revTime->format('Y-m-d H:i'),
                        'stage' => 'REVIEWED',
                    ]],
                ];
            }

            if ($revisions > 0 && in_array($status, ['DONE', 'REVIEWED'], true)) {
                // Unggahan perbaikan terbaru setelah revisi (sudah dikirim ulang ke Tinjauan Tugas / Selesai)
                $attachments[] = [
                    'id' => 'att_rev_new_'.($number + 1),
                    'name' => 'Hasil_Revisi_v2_'.$shortSlug.'.pdf',
                    'type' => 'FILE',
                    'url' => 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf',
                    'fileType' => 'application/pdf',
                    'fileSize' => '2.1 MB',
                    'uploadedBy' => $first['id'],
                    'uploadedByName' => $first['nama'],
                    'uploadedAt' => $createdAt->addDays(6 + $revisions)->format('Y-m-d H:i'),
                    'stage' => 'DONE',
                ];
            } elseif (in_array($status, ['DONE', 'REVIEWED'], true)) {
                // Pengumpulan final karyawan untuk status Tinjauan Tugas (DONE) & Selesai (REVIEWED)
                $submitTimeStr = ($submittedAt ?? $today)->format('Y-m-d H:i');
                $attachments[] = [
                    'id' => 'att_final_file_'.($number + 1),
                    'name' => 'Hasil_Final_'.$shortSlug.'.pdf',
                    'type' => 'FILE',
                    'url' => 'https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf',
                    'fileType' => 'application/pdf',
                    'fileSize' => '2.4 MB',
                    'uploadedBy' => $first['id'],
                    'uploadedByName' => $first['nama'],
                    'uploadedAt' => $submitTimeStr,
                    'stage' => 'DONE',
                ];
                $attachments[] = [
                    'id' => 'att_final_link_'.($number + 1),
                    'name' => 'Tautan_Hasil_'.$shortSlug,
                    'type' => 'LINK',
                    'url' => 'https://www.figma.com/design/intime-final-'.($number + 1),
                    'uploadedBy' => $first['id'],
                    'uploadedByName' => $first['nama'],
                    'uploadedAt' => $submitTimeStr,
                    'stage' => 'DONE',
                ];
            }

            if ($submittedAt !== null) {
                $activities[] = [
                    'id' => 'demo_act_'.($number + 1).'_s',
                    'type' => 'SUBMITTED',
                    'userId' => $first['id'],
                    'userName' => $first['nama'],
                    'userRole' => 'EMPLOYEE',
                    'timestamp' => $submittedAt->toIso8601String(),
                    'notes' => 'Tugas diserahkan untuk ditinjau.',
                ];
            }

            if ($status === 'REVIEWED') {
                $activities[] = [
                    'id' => 'demo_act_'.($number + 1).'_a',
                    'type' => 'APPROVED',
                    'userId' => self::ADMIN_ID,
                    'userName' => 'Super Admin',
                    'userRole' => 'SUPER_ADMIN',
                    'timestamp' => $submittedAt->addHours(3)->toIso8601String(),
                    'notes' => 'Disetujui.',
                ];
            }

            $task = KanbanTask::query()->create([
                'id' => 'demo_task_'.($number + 1),
                'judul_tugas' => $title,
                'deskripsi' => 'Tugas contoh untuk menampilkan alur kerja Kanban: '.mb_strtolower($title).'.',
                'status_tugas' => $status,
                'prioritas' => $priority,
                'ditugaskan_ke' => $first['id'],
                'nama_petugas' => $first['nama'],
                'foto_petugas' => '',
                'daftar_anggota' => array_map(fn (array $e): array => ['id' => $e['id'], 'name' => $e['nama'], 'avatar' => ''], $assignees),
                'dibuat_oleh' => self::ADMIN_ID,
                'tenggat_waktu' => $deadline->toDateString(),
                'lampiran' => $attachments,
                'catatan_revisi' => ($status === 'REVISION' || ($status === 'IN_PROGRESS' && $revisions > 0))
                    ? 'Mohon sesuaikan beberapa bagian sesuai catatan dan referensi terlampir.'
                    : null,
                'catatan_penyerahan' => $submittedAt !== null ? 'Sudah selesai sesuai brief, mohon dicek.' : null,
                'aktivitas' => $activities,
                'jumlah_revisi' => $revisions,
                'waktu_diserahkan' => $submittedAt,
            ]);

            DB::table('tugas_proyek')->where('id', $task->id)->update(['created_at' => $createdAt, 'updated_at' => $submittedAt ?? $createdAt]);

            if ($status === 'REVIEWED') {
                $leaderboard->syncTaskPoints($task->fresh());
                PointEntry::query()
                    ->where('sumber', PointEntry::SOURCE_TASK)
                    ->where('referensi', $task->id)
                    ->update(['tanggal' => $submittedAt->toDateString(), 'created_at' => $submittedAt->addHours(3), 'updated_at' => $submittedAt->addHours(3)]);
            }
        }
    }

    private function seedAdjustments(CarbonImmutable $today): void
    {
        $lastMonth = $today->subMonth()->startOfMonth();
        $thisMonth = $today->startOfMonth();

        $adjustments = [
            ['usr_demo_4', 'demo_adj_1', 10, 'Bonus inisiatif: memimpin sesi berbagi pengetahuan', $lastMonth->addDays(19)],
            ['usr_demo_5', 'demo_adj_2', -5, 'Koreksi: laporan terlambat dikumpulkan', $lastMonth->addDays(22)],
            ['usr_demo_2', 'demo_adj_3', 15, 'Bonus kualitas desain terbaik bulan ini', $thisMonth->addDays(8)],
            ['usr_demo_3', 'demo_adj_4', 5, 'Bonus membantu rekan menyelesaikan tugas', $thisMonth->addDays(12)],
        ];

        foreach ($adjustments as [$userId, $reference, $points, $note, $date]) {
            $date = $date->isWeekend() ? $date->next('Monday') : $date;
            $at = $date->setTime(16, 0);

            PointEntry::query()->create([
                'pengguna_id' => $userId,
                'sumber' => PointEntry::SOURCE_ADJUSTMENT,
                'referensi' => $reference,
                'poin' => $points,
                'keterangan' => $note,
                'tanggal' => $date->toDateString(),
                'dibuat_oleh' => self::ADMIN_ID,
            ]);

            PointEntry::query()->where('referensi', $reference)->update(['created_at' => $at, 'updated_at' => $at]);
        }
    }

    private function seedDiscussions(CarbonImmutable $today): void
    {
        $everyone = array_column(self::EMPLOYEES, 'id');
        $topics = [
            ['demo_topic_1', 'Evaluasi fitur leaderboard & sistem poin', 'OPEN', $everyone, self::ADMIN_ID, 'Super Admin', 'Mari kumpulkan masukan tentang sistem poin bulanan.'],
            ['demo_topic_2', 'Jadwal WFH dan dinas akhir tahun', 'NEED_COMMENTS', [$everyone[0], $everyone[1], $everyone[3]], $everyone[3], 'Putri Anindya', 'Mohon konfirmasi rencana WFH dan dinas sebelum libur akhir tahun.'],
            ['demo_topic_3', 'Retrospektif sprint desain & pengembangan', 'CLOSED', [$everyone[1], $everyone[2], $everyone[4]], $everyone[0], 'Raka Pratama', 'Ringkasan hal yang berjalan baik dan perlu diperbaiki.'],
        ];

        foreach ($topics as [$id, $title, $status, $tagged, $creatorId, $creatorName, $brief]) {
            DB::table('topik_diskusi')->insert([
                'id' => $id,
                'judul_topik' => $title,
                'status_topik' => $status,
                'id_anggota_ditandai' => json_encode($tagged),
                'berkas' => json_encode([]),
                'tautan' => json_encode([]),
                'gambar' => json_encode([]),
                'catatan_singkat' => $brief,
                'catatan_lengkap' => $brief.' Silakan balas di kolom diskusi.',
                'dibuat_oleh_id' => $creatorId,
                'dibuat_oleh_nama' => $creatorName,
                'dibuat_oleh_foto' => '',
                'created_at' => $today->subDays(6),
                'updated_at' => $today->subDays(6),
            ]);
        }

        $conversations = [
            'demo_topic_1' => [
                [self::ADMIN_ID, 'Super Admin', 'SUPER_ADMIN', 'Poin sekarang dihitung dari presensi tepat waktu, logbook, dan tugas. Bagaimana menurut kalian?'],
                [$everyone[0], 'Raka Pratama', 'EMPLOYEE', 'Bagus, motivasi untuk hadir tepat waktu jadi naik. Notifikasi poinnya juga membantu.'],
                [$everyone[1], 'Salsa Amelia', 'EMPLOYEE', 'Tampilan leaderboard-nya sudah jelas, perubahan peringkat mudah dibaca.'],
                [$everyone[4], 'Bagas Saputra', 'EMPLOYEE', 'Semoga anak magang juga bisa bersaing, saya masih belajar mengejar poin logbook.'],
            ],
            'demo_topic_2' => [
                [$everyone[3], 'Putri Anindya', 'EMPLOYEE', 'Saya akan dinas ke Surabaya minggu depan, ada yang mau titip bahan presentasi?'],
                [$everyone[0], 'Raka Pratama', 'EMPLOYEE', 'Saya WFH hari Kamis untuk perbaikan bug, sudah diajukan.'],
            ],
            'demo_topic_3' => [
                [$everyone[0], 'Raka Pratama', 'EMPLOYEE', 'Retro sprint: deployment lebih lancar, tapi dokumentasi API masih tertinggal.'],
                [$everyone[2], 'Dimas Wahyu', 'EMPLOYEE', 'Setuju, minggu ini saya rapikan dokumentasinya.'],
            ],
        ];

        $counter = 0;

        foreach ($conversations as $topicId => $messages) {
            foreach ($messages as $position => [$userId, $name, $role, $text]) {
                $counter++;
                $employment = collect(self::EMPLOYEES)->firstWhere('id', $userId)['tipe'] ?? 'PERMANENT';
                $sentAt = $today->subDays(6)->setTime(9, 0)->addMinutes($position * 14 + $counter);

                DB::table('pesan_diskusi')->insert([
                    'id' => 'demo_msg_'.$counter,
                    'topik_id' => $topicId,
                    'pengguna_id' => $userId,
                    'nama_pengirim' => $name,
                    'foto_pengirim' => '',
                    'peran_pengirim' => $role,
                    'tipe_kepegawaian' => $employment,
                    'isi_pesan' => $text,
                    'waktu_kirim' => $sentAt->format('Y-m-d H:i:s'),
                    'kanal' => 'general',
                    'lampiran' => json_encode([]),
                    'created_at' => $sentAt,
                    'updated_at' => $sentAt,
                ]);
            }
        }
    }
}
