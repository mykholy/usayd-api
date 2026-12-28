<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Tests\TestCase;

final class UnauthenticatedApiReturns401Test extends TestCase
{
    public function test_unauthenticated_api_requests_without_json_accept_header_return_401_not_500(): void
    {
        foreach (['/api/v1/me', '/api/v1/admin/users', '/api/v1/admin/audit-events'] as $uri) {
            $response = $this->call('GET', $uri, [], [], [], ['HTTP_ACCEPT' => 'text/html,*/*']);
            $response->assertStatus(401);
            $this->assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        }
    }
}
