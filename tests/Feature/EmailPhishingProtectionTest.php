<?php

namespace Tests\Feature;

use App\Http\Controllers\EmailController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class EmailPhishingProtectionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> */
    private array $sentEmails = [];

    private const PHISHING_HTML = '<p>Akun Anda diblokir.</p>'
        .'<a href="https://evil.example/login">Verifikasi</a>'
        .'<a href=\'http://localhost:3000/#profile\'>Buka in-Time</a>'
        .'<img src="https://evil.example/logo.png">';

    protected function setUp(): void
    {
        parent::setUp();

        config(['cors.allowed_origins' => ['http://localhost:3000'], 'app.url' => 'http://localhost:8000']);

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

        $this->makeUser('usr_target', 'Target', 'EMPLOYEE');
    }

    public function test_employee_email_cannot_link_outside_the_app(): void
    {
        Sanctum::actingAs($this->makeUser('usr_sender', 'Pengirim', 'EMPLOYEE'));

        $this->postJson('/api/send-email', [
            'to' => 'usr_target@absenku.test',
            'subject' => 'Keamanan akun',
            'html' => self::PHISHING_HTML,
            'text' => 'Verifikasi di https://evil.example/login',
        ])->assertOk();

        $email = $this->sentEmails[0];
        $this->assertStringNotContainsString('evil.example', $email['html']);
        $this->assertStringNotContainsString('<img', $email['html']);
        $this->assertStringContainsString('href="http://localhost:3000/#profile"', $email['html']);
        $this->assertStringNotContainsString('evil.example', $email['text']);
        $this->assertStringContainsString('Pengirim (usr_sender@absenku.test)', $email['text']);
    }

    public function test_admin_email_links_are_kept(): void
    {
        Sanctum::actingAs($this->makeUser('usr_admin', 'Admin', 'ADMIN'));

        $this->postJson('/api/send-email', [
            'to' => 'usr_target@absenku.test',
            'subject' => 'Info',
            'html' => '<a href="https://docs.example/panduan">Panduan</a>',
        ])->assertOk();

        $this->assertStringContainsString('https://docs.example/panduan', $this->sentEmails[0]['html']);
    }

    private function makeUser(string $id, string $name, string $role): User
    {
        return User::create([
            'id' => $id,
            'nama' => $name,
            'email' => $id.'@absenku.test',
            'password' => Hash::make('Secret123!'),
            'peran' => $role,
            'status' => 'ACTIVE',
            'profil_lengkap' => true,
        ]);
    }
}
