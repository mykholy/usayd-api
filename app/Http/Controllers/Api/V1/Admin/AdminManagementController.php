<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Admin\AdminKpisRequest;
use App\Http\Requests\Api\V1\Admin\DecideRefundRequest;
use App\Http\Requests\Api\V1\Admin\UpdateAdminSubscriptionRequest;
use App\Http\Requests\Api\V1\Admin\UpdateAdminUserRequest;
use App\Services\Admin\AdminOperationsService;
use App\Services\Admin\AdminTeacherVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AdminManagementController extends Controller
{
    public function summary(AdminOperationsService $service): JsonResponse
    {
        return response()->json(['data' => $service->summary()]);
    }

    public function kpis(AdminKpisRequest $request, AdminOperationsService $service): JsonResponse
    {
        $summary = $service->summary();
        $scope = (string) ($request->validated('scope') ?? 'all');
        $filters = [
            'scope' => $scope,
            'from' => $request->validated('from'),
            'to' => $request->validated('to'),
            'market_code' => $request->validated('market_code'),
        ];

        $data = $scope === 'all'
            ? array_merge($summary, ['filters' => $filters])
            : [
                'generated_at' => $summary['generated_at'],
                $scope => $summary[$scope] ?? [],
                'filters' => $filters,
            ];

        return response()->json(['data' => $data]);
    }

    public function roles(AdminOperationsService $service): JsonResponse
    {
        return response()->json(['data' => $service->roles()]);
    }

    public function updateUser(UpdateAdminUserRequest $request, string $userId, AdminOperationsService $service): JsonResponse
    {
        $purpose = (string) $request->attributes->get('audit_purpose', 'Admin user update');

        return response()->json([
            'data' => $service->updateUser($request->user(), $userId, $request->validated(), $purpose),
            'message' => __('admin.user_updated'),
        ]);
    }

    public function updateSubscription(UpdateAdminSubscriptionRequest $request, string $subscriptionId, AdminOperationsService $service): JsonResponse
    {
        $purpose = (string) $request->attributes->get('audit_purpose', 'Admin subscription update');

        return response()->json([
            'data' => $service->updateSubscription($request->user(), $subscriptionId, $request->validated(), $purpose),
            'message' => __('admin.subscription_updated'),
        ]);
    }

    public function decideRefund(DecideRefundRequest $request, string $paymentId, AdminOperationsService $service): JsonResponse
    {
        $purpose = (string) $request->attributes->get('audit_purpose', 'Admin refund decision');
        $result = $service->decideRefund($request->user(), $paymentId, $request->validated(), $purpose);

        return response()->json([
            'data' => $result['payment'],
            'message' => $result['message'],
        ]);
    }

    public function verifyTeacher(Request $request, string $teacherId, AdminTeacherVerificationService $service): JsonResponse
    {
        $purpose = (string) $request->attributes->get('audit_purpose', 'Admin teacher verification');

        return response()->json([
            'data' => $service->verify($request->user(), $teacherId, $purpose),
            'message' => __('admin.teacher_verified'),
        ]);
    }

    public function revokeTeacherVerification(Request $request, string $teacherId, AdminTeacherVerificationService $service): JsonResponse
    {
        $purpose = (string) $request->attributes->get('audit_purpose', 'Admin teacher verification revocation');

        return response()->json([
            'data' => $service->revokeVerification($request->user(), $teacherId, $purpose),
            'message' => __('admin.teacher_verification_revoked'),
        ]);
    }
}
