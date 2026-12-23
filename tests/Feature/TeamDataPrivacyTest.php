<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeamDataPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $colleague;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = $this->makeUser('usr_owner', 'EMPLOYEE');
        $this->colleague = $this->makeUser('usr_colleague', 'EMPLOYEE');
        $this->admin = $this->makeUser('usr_admin', 'ADMIN');

        LeaveRequest::create([
            'id' => 'lv_sick',
            'pengguna_id' => $this->owner->id,
            'nama_karyawan' => $this->owner->nama,
            'kategori_izin' => 'SICK',
            'tanggal_mulai' => '2026-12-10',
            'tanggal_selesai' => '2026-12-11',
            'alasan' => 'Diagnosis tipes',
            'nama_lampiran' => 'surat-dokter.pdf',
            'data_lampiran' => 'https://files.test/surat-dokter.pdf',
            'tipe_lampiran' => 'application/pdf',
            'status_pengajuan' => 'APPROVED',
        ]);

        AttendanceRecord::create([
            'id' => 'att_owner',
            'pengguna_id' => $this->owner->id,
            'nama_karyawan' => $this->owner->nama,
            'tanggal' => '2026-12-09',
            'jam_masuk' => '07:55:00',
            'latitude' => -7.9439,
            'longitude' => 112.6322,
            'jarak_meter' => 12,
            'catatan' => 'Lewat rumah sakit dulu',
        ]);
    }

    public function test_colleague_sees_team_status_without_private_details(): void
    {
        Sanctum::actingAs($this->colleague);

        $leave = $this->getJson('/api/leaves')->assertOk()->json('0');
        $this->assertSame('SICK', $leave['kategori_izin']);
        foreach (LeaveRequest::PRIVATE_ATTRIBUTES as $attribute) {
            $this->assertArrayNotHasKey($attribute, $leave);
        }

        $attendance = $this->getJson('/api/attendance')->assertOk()->json('0');
        $this->assertSame('07:55:00', $attendance['jam_masuk']);
        foreach (AttendanceRecord::PRIVATE_ATTRIBUTES as $attribute) {
            $this->assertArrayNotHasKey($attribute, $attendance);
        }
    }

    public function test_owner_and_admin_still_see_full_details(): void
    {
        foreach ([$this->owner, $this->admin] as $viewer) {
            Sanctum::actingAs($viewer);

            $this->getJson('/api/leaves')->assertOk()
                ->assertJsonPath('0.attachment_data', 'https://files.test/surat-dokter.pdf')
                ->assertJsonPath('0.alasan', 'Diagnosis tipes');
            $this->getJson('/api/attendance')->assertOk()
                ->assertJsonPath('0.clock_in_lat', -7.9439)
                ->assertJsonPath('0.catatan', 'Lewat rumah sakit dulu');
        }
    }

    private function makeUser(string $id, string $role): User
    {
        return User::create([
            'id' => $id,
            'nama' => $id,
            'email' => $id.'@absenku.test',
            'password' => Hash::make('Secret123!'),
            'peran' => $role,
            'status' => 'ACTIVE',
            'profil_lengkap' => true,
        ]);
    }
}
