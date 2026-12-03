<?php

use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CompanyManagementController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DatasetController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OrganizationController;
use App\Http\Controllers\Api\OrganizationInvitationController;
use App\Http\Controllers\Api\PredictionController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use Illuminate\Auth\Middleware\EnsureEmailIsVerified;
use Illuminate\Support\Facades\Route;

Route::get('/health', [HealthController::class, 'index']);
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::get('/email/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

Route::middleware(['auth:sanctum', 'active', 'verified'])->group(function () {
    Route::get('/user', [AuthController::class, 'user'])->withoutMiddleware(EnsureEmailIsVerified::class);
    Route::post('/logout', [AuthController::class, 'logout'])->withoutMiddleware(EnsureEmailIsVerified::class);
    Route::post('/email/verification-notification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:6,1')
        ->withoutMiddleware(EnsureEmailIsVerified::class);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::get('/organizations/{organization}/dashboard', [DashboardController::class, 'analytics']);

    Route::get('/invitations', [OrganizationInvitationController::class, 'mine']);
    Route::post('/invitations/{invitation}/accept', [OrganizationInvitationController::class, 'accept'])->middleware('throttle:invitation-respond');
    Route::post('/invitations/{invitation}/reject', [OrganizationInvitationController::class, 'reject'])->middleware('throttle:invitation-respond');

    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::post('/organizations', [OrganizationController::class, 'store']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
    Route::patch('/organizations/{organization}', [CompanyManagementController::class, 'updateProfile']);
    Route::patch('/organizations/{organization}/settings', [CompanyManagementController::class, 'updateSettings']);
    Route::get('/organizations/{organization}/users', [CompanyManagementController::class, 'users']);
    Route::post('/organizations/{organization}/users', [CompanyManagementController::class, 'store'])->middleware('throttle:organization-user-create');
    Route::patch('/organizations/{organization}/users/{user}', [CompanyManagementController::class, 'updateUser']);
    Route::get('/organizations/{organization}/roles', [RoleController::class, 'index']);
    Route::post('/organizations/{organization}/roles', [RoleController::class, 'store']);
    Route::patch('/organizations/{organization}/roles/{roleId}', [RoleController::class, 'update']);
    Route::delete('/organizations/{organization}/roles/{roleId}', [RoleController::class, 'destroy']);
    Route::patch('/organizations/{organization}/memberships/{membership}', [CompanyManagementController::class, 'updateMembership'])->middleware('throttle:membership');
    Route::delete('/organizations/{organization}/memberships/{membership}', [CompanyManagementController::class, 'revokeMembership'])->middleware('throttle:membership');
    Route::get('/organizations/{organization}/permissions', [CompanyManagementController::class, 'permissions']);
    Route::get('/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'index']);
    Route::post('/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'store'])->middleware('throttle:invitation-create');

    Route::delete('/organizations/{organization}/invitations/{invitation}', [OrganizationInvitationController::class, 'revoke'])->middleware('throttle:invitation-revoke');
    // Unified notification centre (notifications + announcements; per-user read state)
    Route::get('/organizations/{organization}/notifications/centre', [NotificationController::class, 'centre']);
    Route::get('/organizations/{organization}/notifications/unread-count', [NotificationController::class, 'unreadCount']);
    Route::get('/organizations/{organization}/notifications', [NotificationController::class, 'index']);
    Route::post('/organizations/{organization}/notifications', [NotificationController::class, 'store']);
    Route::patch('/organizations/{organization}/notifications/{notificationId}', [NotificationController::class, 'update']);
    Route::post('/organizations/{organization}/notifications/read-all', [NotificationController::class, 'markAllRead']);
    Route::post('/organizations/{organization}/notifications/{notificationId}/read', [NotificationController::class, 'markRead']);

    // Announcements (separate concept; manage_announcements for admins)
    Route::get('/organizations/{organization}/announcements', [AnnouncementController::class, 'index']);
    Route::post('/organizations/{organization}/announcements', [AnnouncementController::class, 'store']);
    Route::patch('/organizations/{organization}/announcements/{announcementId}', [AnnouncementController::class, 'update']);
    Route::post('/organizations/{organization}/announcements/{announcementId}/publish', [AnnouncementController::class, 'publish']);
    Route::post('/organizations/{organization}/announcements/{announcementId}/deactivate', [AnnouncementController::class, 'deactivate']);
    Route::post('/organizations/{organization}/announcements/read-all', [AnnouncementController::class, 'markAllRead']);
    Route::post('/organizations/{organization}/announcements/{announcementId}/read', [AnnouncementController::class, 'markRead']);

    // Saved reports (org-scoped; view_reports / manage_reports)
    Route::get('/organizations/{organization}/dataset-activity', [DatasetController::class, 'activity']);
    Route::get('/organizations/{organization}/datasets/{datasetId}/report', [ReportController::class, 'datasetReport']);
    Route::get('/organizations/{organization}/reports', [ReportController::class, 'index']);
    Route::post('/organizations/{organization}/reports', [ReportController::class, 'store']);
    Route::get('/organizations/{organization}/reports/{reportId}', [ReportController::class, 'show']);
    Route::delete('/organizations/{organization}/reports/{reportId}', [ReportController::class, 'destroy']);

    Route::get('/organizations/{organization}/subscription', [OrganizationController::class, 'subscription']);
    Route::post('/organizations/{organization}/subscription', [OrganizationController::class, 'activateSubscription']);
    Route::get('/organizations/{organization}/entitlements', [OrganizationController::class, 'entitlements']);
    Route::post('/organizations/{organization}/usage', [OrganizationController::class, 'recordUsage']);
    Route::get('/organizations/{organization}/jobs', [ProjectController::class, 'organizationJobs']);
    Route::get('/organizations/{organization}/jobs/{job}', [ProjectController::class, 'organizationJob']);
    Route::get('/organizations/{organization}/models', [PredictionController::class, 'models']);
    Route::get('/organizations/{organization}/models/{modelId}', [PredictionController::class, 'model']);
    Route::get('/organizations/{organization}/predictions', [PredictionController::class, 'history']);
    Route::post('/organizations/{organization}/predictions', [PredictionController::class, 'store'])->middleware('throttle:prediction');
    Route::get('/organizations/{organization}/predictions/{predictionId}', [PredictionController::class, 'show']);
    Route::get('/organizations/{organization}/predictions/{predictionId}/export', [PredictionController::class, 'export']);

    Route::get('/projects', [ProjectController::class, 'index']);
    Route::post('/projects', [ProjectController::class, 'store']);
    Route::get('/projects/{project}', [ProjectController::class, 'show']);
    Route::get('/projects/{project}/jobs', [ProjectController::class, 'jobs']);
    Route::get('/projects/{project}/jobs/{job}', [ProjectController::class, 'projectJob']);
    Route::post('/projects/{project}/prepare', [ProjectController::class, 'prepare'])->middleware('throttle:dataset-prepare');
    Route::post('/projects/{project}/train', [ProjectController::class, 'train'])->middleware('throttle:training');

    Route::get('/datasets', [DatasetController::class, 'index']);
    Route::post('/datasets', [DatasetController::class, 'store'])->middleware('throttle:dataset-upload');
    Route::get('/datasets/{dataset}', [DatasetController::class, 'show']);
    Route::delete('/organizations/{organization}/datasets/{dataset}', [DatasetController::class, 'destroy']);

    Route::get('/plans', [OrganizationController::class, 'plans']);
    Route::get('/features', [OrganizationController::class, 'features']);
});
