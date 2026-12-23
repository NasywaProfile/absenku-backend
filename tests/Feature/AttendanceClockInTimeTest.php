<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\OfficeConfig;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AttendanceClockInTimeTest extends TestCase
{
    use RefreshDatabase;

    private const OFFICE_LAT = -7.9439;

    private const OFFICE_LNG = 112.6322;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        OfficeConfig::create([
            'nama_kantor' => 'IndigoSpace Malang',
            'alamat_kantor' => 'Jl. Simpang Borobudur No. 1',
            'latitude' => self::OFFICE_LAT,
            'longitude' => self::OFFICE_LNG,
            'radius_geofence_meter' => 100,
            'jam_masuk' => '08:00',
            'jam_pulang' => '17:00',
            'toleransi_keterlambatan_menit' => 0,
            'status_geofence_aktif' => true,
        ]);

        $this->employee = User::create([
            'id' => 'usr_emp_01',
            'nama' => 'Karyawan Satu',
            'email' => 'emp1@indiekraf.test',
            'password' => Hash::make('SecretEmp123!'),
            'peran' => 'EMPLOYEE',
            'status' => 'ACTIVE',
            'tipe_kepegawaian' => 'CONTRACT',
            'divisi' => 'Engineering',
            'jabatan' => 'Developer',
            'profil_lengkap' => true,
        ]);

        Carbon::setTestNow(Carbon::create(2026, 11, 11, 9, 15, 0, 'Asia/Jakarta'));
        Sanctum::actingAs($this->employee);
    }

    /**
     * @return array<string, mixed>
     */
    private function clockInPayload(string $date, string $time): array
    {
        return ['date' => $date, 'clock_in_time' => $time, 'latitude' => self::OFFICE_LAT, 'longitude' => self::OFFICE_LNG];
    }

    public function test_clock_in_for_a_past_date_is_rejected(): void
    {
        $this->postJson('/api/attendance', $this->clockInPayload('2026-11-05', '07:30'))->assertStatus(422);

        $this->assertSame(0, AttendanceRecord::count());
    }

    public function test_device_time_far_earlier_than_server_time_is_ignored(): void
    {
        $record = $this->postJson('/api/attendance', $this->clockInPayload('2026-11-11', '07:30'))
            ->assertOk()
            ->json('record');

        $this->assertSame('09:15:00', $record['jam_masuk']);
        $this->assertSame('LATE', $record['status_kehadiran']);
    }

    public function test_device_time_within_short_sync_window_is_kept(): void
    {
        $record = $this->postJson('/api/attendance', $this->clockInPayload('2026-11-11', '09:05'))
            ->assertOk()
            ->json('record');

        $this->assertSame('09:05:00', $record['jam_masuk']);
    }

    public function test_note_on_an_existing_past_record_can_still_be_updated(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 11, 10, 8, 30, 0, 'Asia/Jakarta'));
        $this->postJson('/api/attendance', $this->clockInPayload('2026-11-10', '08:30'))->assertOk();

        Carbon::setTestNow(Carbon::create(2026, 11, 11, 9, 15, 0, 'Asia/Jakarta'));
        $this->postJson('/api/attendance', ['date' => '2026-11-10', 'catatan' => 'Macet di jalan'])->assertOk();

        $this->assertSame('Macet di jalan', AttendanceRecord::where('tanggal', '2026-11-10')->value('catatan'));
    }
}
