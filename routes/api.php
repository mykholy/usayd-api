<?php

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\Admin\AdminManagementController;
use App\Http\Controllers\Api\V1\Admin\AdminOperationsController;
use App\Http\Controllers\Api\V1\Admin\FeatureFlagController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\QueueMetricsController;
use App\Http\Controllers\Api\V1\StorageController;
use App\Models\AuditEvent;
use App\Modules\Booking\Http\Controllers\V1\BookingController;
use App\Modules\Booking\Http\Controllers\V1\TeacherAvailabilityController;
use App\Modules\Chat\Http\Controllers\V1\ChatController;
use App\Modules\Classroom\Http\Controllers\V1\LessonController;
use App\Modules\Identity\Http\Controllers\V1\RegionalPreferencesController;
use App\Modules\Identity\Http\Controllers\V1\TimezoneController;
use App\Modules\Payments\Http\Controllers\V1\CheckoutWebhookController;
use App\Modules\Payments\Http\Controllers\V1\PaymentReadController;
use App\Modules\Payments\Http\Controllers\V1\SubscriptionQuoteController;
use App\Modules\Teachers\Http\Controllers\V1\TeacherDirectoryController;
use App\Platform\Observability\Http\Middleware\AuthorizeQueueMetrics;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| API Routes — Usayd Academy
|--------------------------------------------------------------------------
| Authoritative API routes prefix: /api/v1
*/

Route::prefix('v1')->group(function () {
    Route::get('/health', [HealthController::class, 'check'])->name('api.v1.health');
    Route::get('/queue/metrics', [QueueMetricsController::class, 'metrics'])
        ->middleware(AuthorizeQueueMetrics::class)->name('api.v1.queue.metrics');

    // Public cryptographically verified signed download
    Route::get('/storage/download', [StorageController::class, 'download'])->name('api.v1.storage.download');

    Route::get('/public/timezones', TimezoneController::class)->name('api.v1.public.timezones');
    Route::get('/teachers', [TeacherDirectoryController::class, 'index'])->name('api.v1.teachers.index');
    Route::post('/webhooks/payments/{provider}', [CheckoutWebhookController::class, 'webhook'])->name('api.v1.webhooks.payments');

    // Authentication and Token Lifecycle
    Route::prefix('auth')->group(function () {
        Route::post('/register', [AuthController::class, 'register'])
            ->middleware('throttle:auth-register')
            ->name('api.v1.auth.register');
        Route::post('/login', [AuthController::class, 'login'])->name('api.v1.auth.login');
        Route::post('/refresh', [AuthController::class, 'refresh'])
            ->middleware('throttle:auth-refresh')
            ->name('api.v1.auth.refresh');
        Route::post('/password/forgot', [AuthController::class, 'forgotPassword'])
            ->middleware('throttle:auth-password-forgot')
            ->name('api.v1.auth.password.forgot');
        Route::post('/password/reset', [AuthController::class, 'resetPassword'])
            ->middleware('throttle:auth-password-reset')
            ->name('api.v1.auth.password.reset');

        Route::middleware(['auth:sanctum', 'ability:access-api', 'account.active'])->group(function () {
            Route::get('/me', [AuthController::class, 'me'])->name('api.v1.auth.me');
            Route::post('/logout', [AuthController::class, 'logout'])->name('api.v1.auth.logout');
        });
    });

    // Profile contract compliant with OpenAPI /api/v1/me
    Route::middleware(['auth:sanctum', 'ability:access-api', 'account.active'])->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('api.v1.me');
        Route::get('/me/preferences', RegionalPreferencesController::class)->name('api.v1.me.preferences');
        Route::get('/me/notifications', [NotificationController::class, 'index'])->name('api.v1.me.notifications.index');
        Route::post('/me/notifications/read', [NotificationController::class, 'markBulkRead'])->name('api.v1.me.notifications.read-bulk');
        Route::post('/me/notifications/{notificationId}/read', [NotificationController::class, 'markRead'])->name('api.v1.me.notifications.read');
        Route::patch('/me/preferences', [RegionalPreferencesController::class, 'update'])
            ->middleware('idempotent')->name('api.v1.me.preferences.update');

        Route::get('/booking/available-slots', [BookingController::class, 'availableSlots'])->name('api.v1.booking.available-slots');
        Route::get('/bookings', [BookingController::class, 'index'])->name('api.v1.bookings.index');
        Route::post('/bookings', [BookingController::class, 'store'])->middleware('idempotent')->name('api.v1.bookings.store');
        Route::post('/bookings/{bookingId}/cancel', [BookingController::class, 'cancel'])->middleware('idempotent')->name('api.v1.bookings.cancel');
        Route::post('/bookings/{bookingId}/reschedule', [BookingController::class, 'reschedule'])->middleware('idempotent')->name('api.v1.bookings.reschedule');
        Route::get('/teacher/availability', [TeacherAvailabilityController::class, 'index'])->name('api.v1.teacher.availability.index');
        Route::post('/teacher/availability', [TeacherAvailabilityController::class, 'store'])->middleware('idempotent')->name('api.v1.teacher.availability.store');
        Route::get('/teachers/{teacherId}/availability', [TeacherAvailabilityController::class, 'publicSlots'])->name('api.v1.teachers.availability');
        Route::put('/teachers/me/availability', [TeacherAvailabilityController::class, 'replaceOrAdd'])->middleware('idempotent')->name('api.v1.teachers.me.availability');
        Route::delete('/teacher/availability/{slotId}', [TeacherAvailabilityController::class, 'destroy'])->name('api.v1.teacher.availability.destroy');
        Route::get('/lessons/{lessonId}', [LessonController::class, 'show'])->name('api.v1.lessons.show');
        Route::post('/lessons/{lessonId}/join', [LessonController::class, 'join'])->name('api.v1.lessons.join');
        Route::post('/lessons/{lessonId}/leave', [LessonController::class, 'leave'])->name('api.v1.lessons.leave');
        Route::get('/lessons/{lessonId}/participants', [LessonController::class, 'participants'])->name('api.v1.lessons.participants');
        Route::get('/lessons/{lessonId}/attendance', [LessonController::class, 'showAttendance'])->name('api.v1.lessons.attendance.show');
        Route::post('/lessons/{lessonId}/attendance', [LessonController::class, 'recordAttendance'])->middleware('idempotent')->name('api.v1.lessons.attendance.record');
        Route::get('/lessons/{lessonId}/report', [LessonController::class, 'showReport'])->name('api.v1.lessons.report.show');
        Route::post('/lessons/{lessonId}/report', [LessonController::class, 'saveReport'])->middleware('idempotent')->name('api.v1.lessons.report.save');
        Route::put('/lessons/{lessonId}/report-draft', [LessonController::class, 'saveReportDraft'])->middleware('idempotent')->name('api.v1.lessons.report-draft');
        Route::get('/me/progress', [LessonController::class, 'myProgress'])->name('api.v1.me.progress');
        Route::get('/learners/{learnerId}/progress', [LessonController::class, 'learnerProgress'])->name('api.v1.learners.progress');
        Route::get('/subscriptions', [SubscriptionQuoteController::class, 'index'])->name('api.v1.subscriptions.index');
        Route::post('/me/checkout-quotes', [SubscriptionQuoteController::class, 'quote'])->middleware('idempotent')->name('api.v1.me.checkout-quotes');
        Route::post('/me/checkout', [CheckoutWebhookController::class, 'checkout'])->middleware('idempotent')->name('api.v1.me.checkout');
        Route::post('/payments/checkout', [CheckoutWebhookController::class, 'checkout'])->middleware('idempotent')->name('api.v1.payments.checkout');
        Route::get('/payments/{paymentId}', [CheckoutWebhookController::class, 'showPayment'])->name('api.v1.payments.show');
        Route::get('/me/payments', [PaymentReadController::class, 'index'])->name('api.v1.me.payments.index');
        Route::get('/payments/{paymentId}/receipt', [PaymentReadController::class, 'receipt'])->name('api.v1.payments.receipt');
        Route::get('/subscriptions/{subscriptionId}/credit-history', [PaymentReadController::class, 'creditHistory'])->name('api.v1.subscriptions.credit-history');
        Route::post('/subscriptions/{subscriptionId}/renew', [CheckoutWebhookController::class, 'renew'])->middleware('idempotent')->name('api.v1.subscriptions.renew');
        Route::post('/subscriptions/{subscriptionId}/cancel', [CheckoutWebhookController::class, 'cancel'])->middleware('idempotent')->name('api.v1.subscriptions.cancel');
        Route::post('/subscriptions/{subscriptionId}/refund-request', [CheckoutWebhookController::class, 'refundRequest'])->middleware('idempotent')->name('api.v1.subscriptions.refund-request');

        // Educational Chat REST MVP (fail-closed via config('chat.enabled') = false)
        Route::get('/conversations', [ChatController::class, 'index'])->name('api.v1.conversations.index');
        Route::post('/conversations', [ChatController::class, 'store'])->middleware('idempotent')->name('api.v1.conversations.store');
        Route::get('/conversations/{conversationId}/messages', [ChatController::class, 'messages'])->name('api.v1.conversations.messages.index');
        Route::post('/conversations/{conversationId}/messages', [ChatController::class, 'sendMessage'])->middleware('idempotent')->name('api.v1.conversations.messages.store');
        Route::patch('/conversations/{conversationId}/preferences', [ChatController::class, 'updatePreferences'])->name('api.v1.conversations.preferences.update');
        Route::post('/messages/{messageId}/report', [ChatController::class, 'reportMessage'])->name('api.v1.messages.report');

        // Storage Privacy & Signed Links
        Route::post('/storage/signed-url', [StorageController::class, 'generateSignedUrl'])
            ->name('api.v1.storage.signed-url');
    });

    require app_path('Modules/Catalog/Http/Routes/api.php');
    require app_path('Modules/Learning/Http/Routes/api.php');

    // Administration: Feature Flags & Kill Switches
    Route::middleware(['auth:sanctum', 'ability:access-api', 'account.active', 'role:admin'])->prefix('admin/feature-flags')->group(function () {
        Route::get('/', [FeatureFlagController::class, 'index'])->name('api.v1.admin.feature-flags.index');
        Route::put('/{key}', [FeatureFlagController::class, 'update'])
            ->middleware('require.reason')
            ->name('api.v1.admin.feature-flags.update');
    });

    // Administration: Operations Console CRUD
    Route::middleware(['auth:sanctum', 'ability:access-api', 'account.active', 'role:admin'])->prefix('admin')->group(function () {
        Route::get('/summary', [AdminManagementController::class, 'summary'])->name('api.v1.admin.summary');
        Route::get('/kpis', [AdminManagementController::class, 'kpis'])->name('api.v1.admin.kpis');
        Route::get('/roles', [AdminManagementController::class, 'roles'])->name('api.v1.admin.roles.index');
        Route::get('/users', [AdminOperationsController::class, 'users'])->name('api.v1.admin.users.index');
        Route::patch('/users/{userId}', [AdminManagementController::class, 'updateUser'])->middleware('require.reason')->name('api.v1.admin.users.update');
        Route::get('/programs', [AdminOperationsController::class, 'programs'])->name('api.v1.admin.programs.index');
        Route::post('/programs', [AdminOperationsController::class, 'storeProgram'])->middleware('require.reason')->name('api.v1.admin.programs.store');
        Route::put('/programs/{programId}', [AdminOperationsController::class, 'updateProgram'])->middleware('require.reason')->name('api.v1.admin.programs.update');
        Route::get('/pricing-plans', [AdminOperationsController::class, 'pricingPlans'])->name('api.v1.admin.pricing-plans.index');
        Route::post('/pricing-plans', [AdminOperationsController::class, 'storePricingPlan'])->middleware('require.reason')->name('api.v1.admin.pricing-plans.store');
        Route::put('/pricing-plans/{planId}', [AdminOperationsController::class, 'updatePricingPlan'])->middleware('require.reason')->name('api.v1.admin.pricing-plans.update');
        Route::get('/teachers', [AdminOperationsController::class, 'teachers'])->name('api.v1.admin.teachers.index');
        Route::post('/teachers', [AdminOperationsController::class, 'storeTeacher'])->middleware('require.reason')->name('api.v1.admin.teachers.store');
        Route::put('/teachers/{teacherId}', [AdminOperationsController::class, 'updateTeacher'])->middleware('require.reason')->name('api.v1.admin.teachers.update');
        Route::post('/teachers/{teacherId}/verify', [AdminManagementController::class, 'verifyTeacher'])->middleware('require.reason')->name('api.v1.admin.teachers.verify');
        Route::post('/teachers/{teacherId}/revoke-verification', [AdminManagementController::class, 'revokeTeacherVerification'])->middleware('require.reason')->name('api.v1.admin.teachers.revoke-verification');
        Route::get('/bookings', [AdminOperationsController::class, 'bookings'])->name('api.v1.admin.bookings.index');
        Route::get('/subscriptions', [AdminOperationsController::class, 'subscriptions'])->name('api.v1.admin.subscriptions.index');
        Route::patch('/subscriptions/{subscriptionId}', [AdminManagementController::class, 'updateSubscription'])->middleware('require.reason')->name('api.v1.admin.subscriptions.update');
        Route::get('/payments', [AdminOperationsController::class, 'payments'])->name('api.v1.admin.payments.index');
        Route::post('/payments/{paymentId}/refund-decision', [AdminManagementController::class, 'decideRefund'])->middleware('require.reason')->name('api.v1.admin.payments.refund-decision');
        Route::get('/reports', [AdminOperationsController::class, 'reports'])->name('api.v1.admin.reports.index');
        Route::get('/audit-events', [AdminOperationsController::class, 'auditEvents'])->name('api.v1.admin.audit-events.index');
    });

    // Test harness endpoints restricted strictly to local and testing environments
    if (app()->environment('local', 'testing')) {
        Route::post('/test/idempotent-mutation', function (Request $request) {
            $validated = $request->validate([
                'action' => 'required|string',
                'amount' => 'required|integer|min:1',
            ]);

            $event = AuditEvent::create([
                'subject_type' => 'test_mutation',
                'subject_id' => (string) Str::uuid(),
                'action' => $validated['action'],
                'purpose' => 'Idempotency test execution',
                'metadata' => [
                    'amount' => $validated['amount'],
                    'client_ip' => $request->ip(),
                ],
            ]);

            return response()->json([
                'status' => 'success',
                'mutation_id' => $event->id,
                'action' => $validated['action'],
                'amount' => $validated['amount'],
            ], 201);
        })->middleware('idempotent')->name('api.v1.test.idempotent');

        // Test harness endpoints for RFC 7807 error taxonomy and feature flag testing
        Route::prefix('test/errors')->group(function () {
            Route::get('/unauthorized', function () {
                throw ApiException::unauthorized();
            });
            Route::get('/forbidden', function () {
                throw ApiException::forbidden();
            });
            Route::get('/not-found', function () {
                throw ApiException::notFound();
            });
            Route::get('/conflict', function () {
                throw ApiException::conflict();
            });
            Route::get('/rate-limited', function () {
                throw ApiException::rateLimited(retryAfter: 120);
            });
            Route::post('/validation', function (Request $request) {
                $request->validate([
                    'email' => 'required|email',
                    'name' => 'required|string|min:3',
                ]);

                return response()->json(['status' => 'ok']);
            });
            Route::get('/server-error', function () {
                throw new RuntimeException('Database query timeout error with sensitive sql info: SELECT * FROM users WHERE pass=123');
            });
            Route::get('/custom-api-exception', function () {
                throw new ApiException(
                    status: 400,
                    errorCode: 'INVALID_RESERVATION_STATE',
                    detail: 'The slot is no longer available.',
                    title: 'Invalid Slot State',
                    errors: ['slot_id' => ['Slot #42 has already expired']],
                    extensions: ['availableUntil' => '2026-11-24T12:00:00Z']
                );
            });

            Route::middleware(['feature:feature_in_app_video'])->get('/feature-protected', function () {
                return response()->json(['status' => 'success', 'feature' => 'feature_in_app_video']);
            });

            Route::middleware(['feature:feature_in_app_video,404'])->get('/feature-hidden', function () {
                return response()->json(['status' => 'success', 'feature' => 'feature_in_app_video']);
            });
        });
    }
});

// Root /api/health convenience alias
Route::get('/health', [HealthController::class, 'check'])->name('api.health');
