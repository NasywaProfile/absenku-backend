<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrustedProxyRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_spoofed_forwarded_for_header_cannot_bypass_rate_limit(): void
    {
        $statuses = [];
        foreach (range(1, 6) as $attempt) {
            $statuses[] = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
                ->withHeader('X-Forwarded-For', '198.51.100.'.$attempt)
                ->postJson('/api/forgot-password/request-code', ['email' => 'siapa@absenku.test'])
                ->status();
        }

        $this->assertSame(429, end($statuses));
    }

    public function test_local_reverse_proxy_still_forwards_the_real_client_ip(): void
    {
        foreach (range(1, 6) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
                ->withHeader('X-Forwarded-For', '198.51.100.'.$attempt)
                ->postJson('/api/forgot-password/request-code', ['email' => 'siapa@absenku.test'])
                ->assertOk();
        }
    }
}
