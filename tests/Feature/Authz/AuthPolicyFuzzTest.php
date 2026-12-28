<?php

declare(strict_types=1);

namespace Tests\Feature\Authz;

use App\Enums\UserRole;
use App\Models\User;
use App\Platform\Observability\Http\Middleware\AuthorizeQueueMetrics;
use App\Services\Auth\TokenService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

final class AuthPolicyFuzzTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Derives protected API routes from docs/api/implemented.openapi.json independently of
     * live route middleware so dropping auth:sanctum fails the suite instead of shrinking it.
     *
     * @return list<array{method: string, uri: string, sample_uri: string, middleware: list<string>}>
     */
    private function protectedApiRoutes(): array
    {
        $spec = json_decode((string) file_get_contents(base_path('docs/api/implemented.openapi.json')), true, 512, JSON_THROW_ON_ERROR);

        $registered = [];
        foreach (RouteFacade::getRoutes() as $route) {
            /** @var Route $route */
            $uri = '/'.ltrim($route->uri(), '/');
            if (! str_starts_with($uri, '/api/') || str_starts_with($uri, '/api/v1/test/')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if (! in_array($method, ['HEAD', 'OPTIONS'], true)) {
                    $registered[$method.' '.$uri] = $route;
                }
            }
        }

        $routes = [];
        foreach ($spec['paths'] as $path => $operations) {
            foreach ($operations as $method => $operation) {
                $upper = strtoupper($method);
                $security = $operation['security'] ?? [];
                if ($security === []) {
                    continue;
                }

                $key = $upper.' '.$path;
                $this->assertArrayHasKey($key, $registered, "OpenAPI protected route missing from router: {$key}");
                $middleware = $registered[$key]->gatherMiddleware();

                // Queue metrics enforces its own operational authorization middleware (AuthorizeQueueMetrics).
                if ($key === 'GET /api/v1/queue/metrics') {
                    $this->assertContains(AuthorizeQueueMetrics::class, $middleware);

                    continue;
                }

                $this->assertContains('auth:sanctum', $middleware, "Protected OpenAPI route dropped auth:sanctum: {$key}");

                $sampleUri = preg_replace('/\{[^}]+\}/', '1', $path) ?? $path;
                $routes[] = [
                    'method' => $upper,
                    'uri' => $path,
                    'sample_uri' => $sampleUri,
                    'middleware' => $middleware,
                ];
            }
        }

        return $routes;
    }

    public function test_every_protected_api_route_returns_401_without_auth_regardless_of_accept_header(): void
    {
        $routes = $this->protectedApiRoutes();
        $this->assertNotEmpty($routes);

        foreach ($routes as $r) {
            foreach (['application/json', 'text/html,*/*'] as $accept) {
                $this->app['auth']->forgetGuards();
                $response = $this->call($r['method'], $r['sample_uri'], [], [], [], ['HTTP_ACCEPT' => $accept]);
                $this->assertSame(
                    401,
                    $response->getStatusCode(),
                    "Expected 401 for unauthenticated {$r['method']} {$r['sample_uri']} (Accept: {$accept})",
                );
                $this->assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
            }
        }
    }

    public function test_every_protected_api_route_rejects_refresh_only_token_with_403(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $tokens = app(TokenService::class)->issueTokens($admin, 'fuzz-refresh');

        foreach ($this->protectedApiRoutes() as $r) {
            $this->app['auth']->forgetGuards();
            $response = $this->withToken($tokens['refresh_token'])
                ->json($r['method'], $r['sample_uri'], []);

            $this->assertSame(
                403,
                $response->getStatusCode(),
                "Expected 403 for refresh-only token on {$r['method']} {$r['sample_uri']}",
            );
        }
    }

    public function test_every_protected_api_route_rejects_suspended_account_with_401(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $tokens = app(TokenService::class)->issueTokens($user, 'fuzz-suspended');
        $user->update(['status' => 'suspended']);

        foreach ($this->protectedApiRoutes() as $r) {
            $this->app['auth']->forgetGuards();
            $response = $this->withToken($tokens['access_token'])
                ->json($r['method'], $r['sample_uri'], []);

            $this->assertSame(
                401,
                $response->getStatusCode(),
                "Expected 401 for suspended account on {$r['method']} {$r['sample_uri']}",
            );
        }
    }

    public function test_every_admin_route_rejects_all_non_admin_roles_and_requires_reason_on_mutations(): void
    {
        $adminRoutes = array_values(array_filter(
            $this->protectedApiRoutes(),
            static fn (array $r): bool => str_starts_with($r['uri'], '/api/v1/admin/'),
        ));
        $this->assertNotEmpty($adminRoutes);

        $nonAdminRoles = array_values(array_filter(
            UserRole::values(),
            static fn (string $role): bool => $role !== 'admin',
        ));

        foreach ($nonAdminRoles as $role) {
            $user = User::factory()->create(['role' => $role, 'status' => 'active']);
            $token = $user->createToken('fuzz-'.$role, ['access-api'])->plainTextToken;

            foreach ($adminRoutes as $r) {
                $this->app['auth']->forgetGuards();
                $response = $this->withToken($token)
                    ->json($r['method'], $r['sample_uri'], [], ['X-Audit-Reason' => 'RBAC negative policy fuzz verification']);
                $this->assertSame(
                    403,
                    $response->getStatusCode(),
                    "Expected 403 for role '{$role}' on {$r['method']} {$r['sample_uri']}",
                );
            }
        }

        // Mutating admin routes must reject admin without audit reason.
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $adminToken = $admin->createToken('fuzz-admin-reason', ['access-api'])->plainTextToken;

        foreach ($adminRoutes as $r) {
            if (! in_array($r['method'], ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                continue;
            }
            $this->app['auth']->forgetGuards();
            $response = $this->withToken($adminToken)->json($r['method'], $r['sample_uri'], []);
            $this->assertSame(
                403,
                $response->getStatusCode(),
                "Expected 403 without X-Audit-Reason for admin on {$r['method']} {$r['sample_uri']}",
            );
        }
    }

    public function test_teacher_routes_reject_learner_role_with_403(): void
    {
        $teacherRoutes = array_values(array_filter(
            $this->protectedApiRoutes(),
            static fn (array $r): bool => str_starts_with($r['uri'], '/api/v1/teacher/')
                || str_starts_with($r['uri'], '/api/v1/teachers/me/'),
        ));
        $this->assertNotEmpty($teacherRoutes);

        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $token = $learner->createToken('fuzz-learner-teacher', ['access-api'])->plainTextToken;

        foreach ($teacherRoutes as $r) {
            $this->app['auth']->forgetGuards();
            $response = $this->withToken($token)->json($r['method'], $r['sample_uri'], []);
            $this->assertSame(
                403,
                $response->getStatusCode(),
                "Expected 403 for learner on {$r['method']} {$r['sample_uri']}",
            );
        }
    }

    public function test_idor_and_malformed_id_fuzzing_never_returns_200_or_500(): void
    {
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $token = $learner->createToken('fuzz-idor', ['access-api'])->plainTextToken;

        $targets = [
            ['GET', '/api/v1/learning-plans/%s'],
            ['POST', '/api/v1/me/notifications/%s/read'],
            ['POST', '/api/v1/bookings/%s/cancel'],
            ['POST', '/api/v1/bookings/%s/reschedule'],
            ['GET', '/api/v1/payments/%s'],
            ['POST', '/api/v1/lessons/%s/join'],
            ['GET', '/api/v1/lessons/%s/attendance'],
            ['GET', '/api/v1/lessons/%s/report'],
            ['GET', '/api/v1/lessons/%s/participants'],
            ['GET', '/api/v1/learners/%s/progress'],
        ];

        $fuzzIds = ['0', '-1', '99999999', 'not-an-id', '1%27OR%271%27%3D%271'];

        foreach ($targets as [$method, $pattern]) {
            foreach ($fuzzIds as $fuzzId) {
                $this->app['auth']->forgetGuards();
                $uri = sprintf($pattern, $fuzzId);
                $response = $this->withToken($token)->json($method, $uri, []);
                $status = $response->getStatusCode();

                $this->assertNotSame(200, $status, "Unexpected 200 on IDOR fuzz {$method} {$uri}");
                $this->assertLessThan(500, $status, "Unexpected 5xx ({$status}) on IDOR fuzz {$method} {$uri}");
            }
        }
    }

    public function test_security_headers_and_no_store_policy_on_api_responses(): void
    {
        $health = $this->getJson('/api/v1/health');
        $health->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        $user = User::factory()->create(['status' => 'active']);
        $token = $user->createToken('headers-test', ['access-api'])->plainTextToken;

        $me = $this->withToken($token)->get('https://localhost/api/v1/me', ['Accept' => 'application/json']);
        $me->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', strtolower((string) $me->headers->get('Cache-Control')));

        $preflight = $this->call('OPTIONS', 'https://localhost/api/v1/me', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:3000',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $preflight->assertStatus(204)
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');

        $this->assertContains('Content-Language', config('cors.exposed_headers'));
        $this->assertContains('Retry-After', config('cors.exposed_headers'));
        $this->assertContains('X-Usayd-Revision', config('cors.exposed_headers'));
    }
}
