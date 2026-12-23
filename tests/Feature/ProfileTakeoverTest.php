<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    private User $admin;

    private User $otherAdmin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->superAdmin = $this->makeUser('usr_super_admin', 'SUPER_ADMIN');
        $this->admin = $this->makeUser('usr_admin_a', 'ADMIN');
        $this->otherAdmin = $this->makeUser('usr_admin_b', 'ADMIN');
        $this->employee = $this->makeUser('usr_emp', 'EMPLOYEE');
    }

    public function test_admin_cannot_edit_another_admin_account(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/profile', [
            'id' => $this->otherAdmin->id,
            'email' => 'attacker@absenku.test',
        ])->assertForbidden();

        $this->assertSame('usr_admin_b@absenku.test', $this->otherAdmin->fresh()->email);
    }

    public function test_super_admin_can_edit_admin_but_not_set_their_password_via_profile(): void
    {
        Sanctum::actingAs($this->superAdmin);

        $this->putJson('/api/profile', ['id' => $this->otherAdmin->id, 'jabatan' => 'Lead HR'])->assertOk();
        $this->assertSame('Lead HR', $this->otherAdmin->fresh()->jabatan);

        $this->putJson('/api/profile', ['id' => $this->otherAdmin->id, 'password' => 'Takeover123!'])
            ->assertUnprocessable();
        $this->assertTrue(Hash::check('Secret123!', $this->otherAdmin->fresh()->password));
    }

    public function test_admin_can_still_edit_employee_profile(): void
    {
        Sanctum::actingAs($this->admin);

        $this->putJson('/api/profile', ['id' => $this->employee->id, 'divisi' => 'Finance'])->assertOk();

        $this->assertSame('Finance', $this->employee->fresh()->divisi);
    }

    public function test_changing_own_email_or_password_requires_current_password(): void
    {
        Sanctum::actingAs($this->employee);

        $this->putJson('/api/profile', ['password' => 'NewPassword123!'])->assertUnprocessable();
        $this->putJson('/api/profile', ['password' => 'NewPassword123!', 'current_password' => 'wrong'])->assertUnprocessable();
        $this->putJson('/api/profile', ['email' => 'new@absenku.test'])->assertUnprocessable();
        $this->assertSame('usr_emp@absenku.test', $this->employee->fresh()->email);

        $this->putJson('/api/profile', ['alamat' => 'Jl. Baru 1'])->assertOk();

        $this->putJson('/api/profile', [
            'email' => 'new@absenku.test',
            'password' => 'NewPassword123!',
            'current_password' => 'Secret123!',
        ])->assertOk();

        $fresh = $this->employee->fresh();
        $this->assertSame('new@absenku.test', $fresh->email);
        $this->assertTrue(Hash::check('NewPassword123!', $fresh->password));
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
