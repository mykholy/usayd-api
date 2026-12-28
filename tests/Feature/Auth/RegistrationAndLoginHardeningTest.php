<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Modules\Identity\Application\DTOs\RegisterData;
use App\Modules\Identity\Application\Ports\AccountStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class RegistrationAndLoginHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_phone_is_normalized_validated_as_e164_and_enforced_unique(): void
    {
        $ip = '192.0.2.10';
        $first = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Phone User One',
                'email' => 'phone1@example.test',
                'password' => 'StrongPass123!',
                'phone' => ' +20 101-234 (5678) ',
            ], ['Accept-Language' => 'en']);

        $first->assertCreated();
        $this->assertDatabaseHas('users', [
            'email' => 'phone1@example.test',
            'phone' => '+201012345678',
        ]);

        // Duplicate phone returns localized 422 instead of MySQL 1062 HTTP 500.
        $dupAr = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Phone User Two',
                'email' => 'phone2@example.test',
                'password' => 'StrongPass123!',
                'phone' => '+201012345678',
            ], ['Accept-Language' => 'ar']);

        $dupAr->assertUnprocessable()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.phone.0', 'قيمة حقل رقم الهاتف مستخدمة بالفعل.');

        // Invalid phone format returns localized 422.
        $badFormat = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Bad Phone User',
                'email' => 'badphone@example.test',
                'password' => 'StrongPass123!',
                'phone' => '01012345678',
            ], ['Accept-Language' => 'en']);

        $badFormat->assertUnprocessable()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.phone.0', 'The phone field format is invalid.');
    }

    public function test_blank_phone_normalizes_to_null_so_multiple_users_do_not_collide(): void
    {
        $ip = '192.0.2.11';
        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'No Phone One',
                'email' => 'nophone1@example.test',
                'password' => 'StrongPass123!',
                'phone' => '   ',
            ])->assertCreated();

        $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'No Phone Two',
                'email' => 'nophone2@example.test',
                'password' => 'StrongPass123!',
                'phone' => '',
            ])->assertCreated();

        $this->assertDatabaseHas('users', ['email' => 'nophone1@example.test', 'phone' => null]);
        $this->assertDatabaseHas('users', ['email' => 'nophone2@example.test', 'phone' => null]);
    }

    public function test_duplicate_account_race_maps_mysql_1062_to_localized_409_conflict(): void
    {
        User::factory()->create([
            'email' => 'race@example.test',
            'phone' => '+201099998888',
        ]);

        app()->setLocale('ar');
        try {
            app(AccountStore::class)->register(new RegisterData(
                name: 'Race Duplicate',
                email: 'race@example.test',
                password: 'StrongPass123!',
                phone: null,
                locale: 'ar',
                deviceName: 'test',
                ip: '127.0.0.1',
                stateful: false,
            ));
            $this->fail('Expected ApiException conflict for duplicate email');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
            $this->assertSame('CONFLICT', $e->getErrorCode());
            $this->assertSame('تعذر إنشاء الحساب لأن بيانات التواصل مستخدمة بالفعل.', $e->getDetail());
        } finally {
            app()->setLocale('en');
        }

        try {
            app(AccountStore::class)->register(new RegisterData(
                name: 'Race Phone Duplicate',
                email: 'race-other@example.test',
                password: 'StrongPass123!',
                phone: '+201099998888',
                locale: 'en',
                deviceName: 'test',
                ip: '127.0.0.1',
                stateful: false,
            ));
            $this->fail('Expected ApiException conflict for duplicate phone');
        } catch (ApiException $e) {
            $this->assertSame(409, $e->getStatus());
            $this->assertSame('CONFLICT', $e->getErrorCode());
            $this->assertSame('Unable to create the account because the contact identifier is already in use.', $e->getDetail());
        }
    }

    public function test_login_returns_identical_error_for_missing_email_and_wrong_password(): void
    {
        $user = User::factory()->create([
            'email' => 'existing-enum@example.test',
            'password' => Hash::make('CorrectPass123!'),
            'status' => 'active',
        ]);

        $missing = $this->postJson('/api/v1/auth/login', [
            'email' => 'missing-enum@example.test',
            'password' => 'WrongPass123!',
        ], ['Accept-Language' => 'en'])->assertUnauthorized();

        $wrong = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPass123!',
        ], ['Accept-Language' => 'en'])->assertUnauthorized();

        $this->assertSame($missing->json('code'), $wrong->json('code'));
        $this->assertSame($missing->json('title'), $wrong->json('title'));
        $this->assertSame($missing->json('detail'), $wrong->json('detail'));

        // Arabic locale matches identically as well.
        $missingAr = $this->postJson('/api/v1/auth/login', [
            'email' => 'missing-enum@example.test',
            'password' => 'WrongPass123!',
        ], ['Accept-Language' => 'ar'])->assertUnauthorized();

        $wrongAr = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'WrongPass123!',
        ], ['Accept-Language' => 'ar'])->assertUnauthorized();

        $this->assertSame($missingAr->json('detail'), $wrongAr->json('detail'));
    }
}
