<?php

namespace Tests\Feature;

use App\Http\Controllers\EmailController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PasswordResetSecurityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<array{to: string, subject: string, html: string, text: string}>
     */
    private array $sentEmails = [];

    protected function setUp(): void
    {
        parent::setUp();

        $sentEmails = &$this->sentEmails;
        $this->app->instance(EmailController::class, new class($sentEmails) extends EmailController
        {
            public function __construct(private array &$outbox) {}

            public function dispatchEmail(array $payload): array
            {
                $this->outbox[] = $payload;

                return ['status' => 200, 'body' => ['success' => true]];
            }
        });
    }

    private function createUser(string $id, string $nama, string $email, string $peran, string $status = 'ACTIVE'): User
    {
        return User::create([
            'id' => $id,
            'nama' => $nama,
            'email' => $email,
            'password' => Hash::make('PasswordLama123'),
            'peran' => $peran,
            'status' => $status,
            'tipe_kepegawaian' => 'CONTRACT',
            'divisi' => 'Operasional',
            'jabatan' => 'Staff',
            'profil_lengkap' => true,
        ]);
    }

    private function extractCodeFromLastEmail(): string
    {
        $lastEmail = end($this->sentEmails);
        $this->assertNotFalse($lastEmail, 'Email kode verifikasi tidak terkirim.');
        preg_match('/\b(\d{6})\b/', $lastEmail['text'], $matches);

        return $matches[1];
    }

    public function test_password_can_be_reset_with_code_sent_to_registered_email(): void
    {
        $this->createUser('usr_emp_01', 'Karyawan Satu', 'emp1@indiekraf.test', 'EMPLOYEE');

        $this->postJson('/api/forgot-password/request-code', ['email' => 'EMP1@indiekraf.test'])->assertOk();

        $this->assertCount(1, $this->sentEmails);
        $this->assertSame('emp1@indiekraf.test', $this->sentEmails[0]['to']);
        $code = $this->extractCodeFromLastEmail();
        $this->assertNotSame($code, DB::table('reset_kata_sandi')->value('kode_hash'));

        $this->postJson('/api/forgot-password', [
            'email' => 'emp1@indiekraf.test',
            'code' => $code,
            'password' => 'PasswordBaru123',
        ])->assertOk();

        $this->postJson('/api/login', ['email' => 'emp1@indiekraf.test', 'password' => 'PasswordBaru123'])->assertOk();
        $this->assertSame(0, DB::table('reset_kata_sandi')->count());
    }

    public function test_password_cannot_be_reset_without_valid_code(): void
    {
        $this->createUser('usr_super_admin', 'Budi Santoso', 'boss@indiekraf.test', 'SUPER_ADMIN');

        // Pola serangan lama: email + potongan nama tanpa kode verifikasi
        $this->postJson('/api/forgot-password', [
            'email' => 'boss@indiekraf.test',
            'nama' => 'a',
            'password' => 'Dibajak12345',
        ])->assertStatus(422);

        $this->postJson('/api/forgot-password', [
            'email' => 'boss@indiekraf.test',
            'code' => '000000',
            'password' => 'Dibajak12345',
        ])->assertStatus(422);

        $this->postJson('/api/login', ['email' => 'boss@indiekraf.test', 'password' => 'Dibajak12345'])->assertStatus(401);
    }

    public function test_reset_code_is_invalidated_after_too_many_wrong_attempts(): void
    {
        $this->createUser('usr_emp_01', 'Karyawan Satu', 'emp1@indiekraf.test', 'EMPLOYEE');
        $this->postJson('/api/forgot-password/request-code', ['email' => 'emp1@indiekraf.test'])->assertOk();
        $code = $this->extractCodeFromLastEmail();
        $wrongCode = $code === '111111' ? '222222' : '111111';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/forgot-password', [
                'email' => 'emp1@indiekraf.test',
                'code' => $wrongCode,
                'password' => 'PasswordBaru123',
            ])->assertStatus(422);
        }

        $this->postJson('/api/forgot-password', [
            'email' => 'emp1@indiekraf.test',
            'code' => $code,
            'password' => 'PasswordBaru123',
        ])->assertStatus(422);
    }

    public function test_expired_reset_code_is_rejected(): void
    {
        $this->createUser('usr_emp_01', 'Karyawan Satu', 'emp1@indiekraf.test', 'EMPLOYEE');
        $this->postJson('/api/forgot-password/request-code', ['email' => 'emp1@indiekraf.test'])->assertOk();
        $code = $this->extractCodeFromLastEmail();

        $this->travel(16)->minutes();

        $this->postJson('/api/forgot-password', [
            'email' => 'emp1@indiekraf.test',
            'code' => $code,
            'password' => 'PasswordBaru123',
        ])->assertStatus(422);
    }

    public function test_request_code_response_does_not_reveal_unregistered_email(): void
    {
        $this->createUser('usr_emp_01', 'Karyawan Satu', 'emp1@indiekraf.test', 'EMPLOYEE');

        $registered = $this->postJson('/api/forgot-password/request-code', ['email' => 'emp1@indiekraf.test']);
        $unregistered = $this->postJson('/api/forgot-password/request-code', ['email' => 'nobody@indiekraf.test']);

        $registered->assertOk();
        $unregistered->assertOk();
        $this->assertSame($registered->json('message'), $unregistered->json('message'));
        $this->assertCount(1, $this->sentEmails);
    }

    public function test_non_admin_cannot_reset_other_users_password(): void
    {
        $victim = $this->createUser('usr_emp_01', 'Karyawan Satu', 'emp1@indiekraf.test', 'EMPLOYEE');
        $employee = $this->createUser('usr_emp_02', 'Karyawan Dua', 'emp2@indiekraf.test', 'EMPLOYEE');
        $pendingUser = $this->createUser('usr_pending_01', 'Pendaftar Baru', 'pending@indiekraf.test', 'EMPLOYEE', 'PENDING_APPROVAL');

        foreach ([$employee, $pendingUser] as $actor) {
            Sanctum::actingAs($actor);
            foreach (["/api/users/{$victim->id}/reset-password", "/users/{$victim->id}/reset-password"] as $url) {
                $this->assertContains(
                    $this->postJson($url, ['password' => 'Dibajak12345'])->status(),
                    [403, 404, 405],
                    "{$actor->id} tidak boleh mereset kata sandi lewat {$url}"
                );
            }
        }

        $this->assertTrue(Hash::check('PasswordLama123', $victim->fresh()->password));
    }

    public function test_password_reset_api_endpoints_are_not_shadowed_by_web_routes(): void
    {
        foreach (['/api/forgot-password', '/api/forgot-password/request-code', '/api/users/usr_emp_01/reset-password'] as $uri) {
            $middleware = Route::getRoutes()->match(Request::create($uri, 'POST'))->gatherMiddleware();

            $this->assertContains('api', $middleware, "{$uri} harus ditangani rute API");
            $this->assertNotContains('web', $middleware, "{$uri} tidak boleh tertimpa rute web (sesi + CSRF)");
        }
    }
}
