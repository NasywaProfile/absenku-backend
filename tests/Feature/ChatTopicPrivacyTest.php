<?php

namespace Tests\Feature;

use App\Models\ChatMessage;
use App\Models\ChatTopic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTopicPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private User $tagged;

    private User $outsider;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->creator = $this->makeUser('usr_creator', 'Rina', 'EMPLOYEE');
        $this->tagged = $this->makeUser('usr_tagged', 'Doni', 'EMPLOYEE');
        $this->outsider = $this->makeUser('usr_outsider', 'Eko', 'EMPLOYEE');
        $this->admin = $this->makeUser('usr_admin', 'Admin', 'ADMIN');

        ChatTopic::create([
            'id' => 'tpc_private',
            'judul_topik' => 'Evaluasi kinerja',
            'dibuat_oleh_id' => $this->creator->id,
            'dibuat_oleh_nama' => $this->creator->nama,
            'status_topik' => 'NEED_COMMENTS',
            'id_anggota_ditandai' => [$this->tagged->id, $this->tagged->email, $this->tagged->nama],
        ]);

        ChatMessage::create([
            'id' => 'msg_private',
            'topik_id' => 'tpc_private',
            'pengguna_id' => $this->creator->id,
            'nama_pengirim' => $this->creator->nama,
            'isi_pesan' => 'Rahasia',
            'waktu_kirim' => '09:00',
            'kanal' => 'general',
        ]);
    }

    public function test_only_participants_and_admins_receive_topic_and_its_messages(): void
    {
        foreach ([$this->creator, $this->tagged, $this->admin] as $viewer) {
            Sanctum::actingAs($viewer);
            $this->assertSame(['tpc_private'], collect($this->getJson('/api/chat/topics')->assertOk()->json())->pluck('id')->all());
            $this->assertSame(['msg_private'], collect($this->getJson('/api/chat/messages')->assertOk()->json())->pluck('id')->all());
        }

        Sanctum::actingAs($this->outsider);
        $this->assertSame([], $this->getJson('/api/chat/topics')->assertOk()->json());
        $this->assertSame([], $this->getJson('/api/chat/messages?topic_id=tpc_private')->assertOk()->json());
        $this->postJson('/api/chat/messages', ['topic_id' => 'tpc_private', 'isi_pesan' => 'Ikut nimbrung'])->assertForbidden();
    }

    public function test_renaming_yourself_to_a_tagged_name_does_not_grant_access(): void
    {
        Sanctum::actingAs($this->outsider);

        $this->putJson('/api/profile', ['nama' => 'Doni'])->assertOk();

        $this->assertSame([], $this->getJson('/api/chat/topics')->assertOk()->json());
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
