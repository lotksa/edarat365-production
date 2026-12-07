<?php

use App\Http\Controllers\Api\AssociationController;
use App\Http\Controllers\Api\AssociationBrandingController;
use App\Http\Controllers\Api\RecordDocumentController;
use App\Http\Controllers\Api\AssociationManagerController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\OwnerController;
use App\Http\Controllers\Api\PropertyController;
use App\Http\Controllers\Api\PropertyManagerController;
use App\Http\Controllers\Api\ResourceController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\AiController;
use App\Http\Controllers\Api\UnitController;
use App\Http\Controllers\Api\TenantController;
use App\Http\Controllers\Api\ContractController;
use App\Http\Controllers\Api\MeetingController;
use App\Http\Controllers\Api\LegalCaseController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\InvoicePdfController;
use App\Http\Controllers\Api\GlobalSearchController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\FacilityController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\VoteController;
use App\Http\Controllers\Api\ParkingSpotController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\VoucherController;
use App\Http\Controllers\Api\ActivityLogController;
use App\Http\Controllers\Api\ExportImportController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\PersonSearchController;
use App\Http\Controllers\Api\CityController;
use App\Http\Controllers\Api\LegalRepresentativeController;
use App\Http\Controllers\Api\CasePermissionController;
use App\Http\Controllers\Api\CaseMessageController;
use App\Http\Controllers\Api\CaseReminderController;
use App\Http\Controllers\Api\MaintenanceController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\ProviderAdminWorkController;
use App\Http\Controllers\Api\ProviderPortalController;
use App\Http\Controllers\Api\ProviderSettingsController;
use App\Http\Controllers\Api\ProviderWorkController;
use App\Http\Controllers\Api\ServiceProviderAdminController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // ── Public endpoints (no auth required) ───────────────────────────────────
    Route::get('/health', fn () => response()->json([
        'status' => 'ok',
        'service' => 'edarat365-api',
    ]));
    Route::get('/public/invoices/{token}', [\App\Http\Controllers\Api\PublicInvoiceSummaryController::class, 'show'])
        ->where('token', '[A-Za-z0-9_-]{45,120}')->middleware('throttle:60,1');

    // Public Turnstile bootstrap — returns site_key + per-page flags only.
    Route::get('/auth/turnstile-config', [AuthController::class, 'turnstileConfig']);
    // Public session bootstrap — exposes the idle timeout window (seconds).
    Route::get('/auth/session-config', [AuthController::class, 'sessionConfig']);
    // Public login-method bootstrap — returns which channels (email / phone)
    // are enabled so the SPA can hide the disabled tabs.
    Route::get('/auth/login-config', [AuthController::class, 'loginConfig']);

    // Strict per-IP + per-identifier throttles to defeat brute-force / credential stuffing.
    Route::post('/auth/login', [AuthController::class, 'login'])
        ->middleware('auth.throttle:5,1,login');
    Route::post('/auth/request-otp', [AuthController::class, 'requestOtp'])
        ->middleware('auth.throttle:3,1,otp_request');
    Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp'])
        ->middleware('auth.throttle:5,1,otp_verify');
    // Pre-flight "is this account registered?" check the SPA runs before
    // calling /auth/request-otp. Same Turnstile + IP throttle apply.
    Route::post('/auth/check-identity', [AuthController::class, 'checkIdentity'])
        ->middleware('auth.throttle:5,1,identity_check');

    foreach (['owner', 'endowment', 'provider'] as $portal) {
        foreach (['login' => ['login', 5, 'login'],
            'request-otp' => ['requestOtp', 3, 'otp_request'],
            'verify-otp' => ['verifyOtp', 5, 'otp_verify'],
            'check-identity' => ['checkIdentity', 5, 'identity_check']] as $path => [$action, $limit, $bucket]) {
            if ($portal === 'provider' && $path === 'login') {
                continue;
            }
            Route::post("/{$portal}/auth/{$path}", [AuthController::class, $action])
                ->defaults('auth_portal', $portal)->middleware("auth.throttle:{$limit},1,{$portal}_{$bucket}");
        }

        if ($portal === 'provider') {
            continue;
        }

        // Use the account's linked record for the portal scope on every request.
        Route::prefix($portal)->middleware(['auth:sanctum', 'idle.timeout', 'owner.boundary'])->group(function () use ($portal) {
            $controller = \App\Http\Controllers\Api\OwnerPortalController::class;
            Route::get('/overview', [$controller, 'overview'])->defaults('customer_portal', $portal);
            $resources = ['units' => 'unit', 'invoices' => 'invoice', 'contracts' => 'contract'];
            if ($portal === 'endowment') {
                $resources['properties'] = 'property';
            }
            foreach ($resources as $resource => $detail) {
                Route::get('/'.$resource, [$controller, $resource])->defaults('customer_portal', $portal);
                Route::get('/'.$resource.'/{id}', [$controller, $detail])->whereNumber('id')->defaults('customer_portal', $portal);
            }
            Route::get('/notifications', [$controller, 'notifications'])->defaults('customer_portal', $portal);
            Route::post('/notifications/read-all', [$controller, 'readAll'])->defaults('customer_portal', $portal);
            Route::post('/notifications/{id}/read', [$controller, 'read'])->whereNumber('id')->defaults('customer_portal', $portal);
            if ($portal === 'owner') {
                Route::get('/service-requests/options', [$controller, 'serviceOptions'])->defaults('customer_portal', $portal);
                Route::get('/service-requests', [$controller, 'serviceRequests'])->defaults('customer_portal', $portal);
                Route::get('/service-requests/{id}', [$controller, 'serviceRequestDetail'])->whereNumber('id')->defaults('customer_portal', $portal);
                Route::post('/service-requests', [$controller, 'storeServiceRequest'])->defaults('customer_portal', $portal);
            }
        });
    }

    Route::get('/provider/branding/{key}/{variant}', [ProviderSettingsController::class, 'publicLogo'])
        ->where('key', '[A-Za-z0-9]{40}')->middleware('throttle:60,1');

    Route::prefix('provider')->middleware(['auth:sanctum', 'idle.timeout', 'owner.boundary'])->group(function () {
        foreach (['context', 'requests', 'visits', 'associations', 'contracts', 'services', 'notifications'] as $resource) {
            Route::get('/'.$resource, [ProviderPortalController::class, $resource])->defaults('customer_portal', 'provider');
        }
        Route::get('/requests/{id}', [ProviderPortalController::class, 'requestDetail'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::post('/notifications/read', [ProviderPortalController::class, 'markRead'])->defaults('customer_portal', 'provider');
        Route::get('/intake-options', [ProviderWorkController::class, 'options'])->defaults('customer_portal', 'provider');
        Route::post('/requests', [ProviderWorkController::class, 'register'])->defaults('customer_portal', 'provider');
        Route::patch('/requests/{id}/transition', [ProviderWorkController::class, 'transition'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::post('/requests/{id}/visits', [ProviderWorkController::class, 'schedule'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::put('/requests/{id}/visits/{visit}', [ProviderWorkController::class, 'schedule'])->whereNumber(['id', 'visit'])->defaults('customer_portal', 'provider');
        Route::patch('/requests/{id}/visits/{visit}/status', [ProviderWorkController::class, 'finishVisit'])->whereNumber(['id', 'visit'])->defaults('customer_portal', 'provider');
        Route::post('/requests/{id}/quote', [ProviderWorkController::class, 'submitQuote'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::post('/requests/{id}/attachments', [ProviderWorkController::class, 'attach'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::get('/requests/{id}/attachments/{file}', [ProviderWorkController::class, 'attachment'])->whereNumber(['id', 'file'])->defaults('customer_portal', 'provider');
        Route::post('/services', [ProviderWorkController::class, 'saveService'])->defaults('customer_portal', 'provider');
        Route::put('/services/{id}', [ProviderWorkController::class, 'saveService'])->whereNumber('id')->defaults('customer_portal', 'provider');
        Route::put('/settings', [ProviderSettingsController::class, 'save'])->defaults('customer_portal', 'provider');
        Route::get('/settings/logo/{variant}', [ProviderSettingsController::class, 'logo'])->defaults('customer_portal', 'provider');
        Route::match(['post', 'delete'], '/settings/logo/{variant}', [ProviderSettingsController::class, 'saveLogo'])->defaults('customer_portal', 'provider');
    });

    Route::middleware(['auth:sanctum', 'idle.timeout', 'owner.boundary', 'association.workspace'])->group(function () {

        // Account / session (any authenticated user)
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::post('/auth/activity', [AuthController::class, 'activity'])->name('auth.activity');
        Route::get('/auth/me', [AccountController::class, 'me']);
        Route::put('/account/profile', [AccountController::class, 'updateProfile']);
        // Self-service avatar upload/remove — no users.update permission
        // required because the caller can only target their OWN account
        // (the controller reads $request->user(), never an arbitrary id).
        Route::post('/account/avatar', [AccountController::class, 'uploadAvatar']);
        Route::delete('/account/avatar', [AccountController::class, 'removeAvatar']);

        Route::prefix('service-providers')->middleware('permission:service_providers.view')->group(function () {
            Route::get('/', [ServiceProviderAdminController::class, 'index']);
            Route::get('/assignments', [ServiceProviderAdminController::class, 'assignments'])->middleware('permission:associations.view');
            Route::get('/contracts', [ServiceProviderAdminController::class, 'contracts'])->middleware(['permission:associations.view', 'permission:contracts.view']);
            Route::get('/{id}', [ServiceProviderAdminController::class, 'show'])->whereNumber('id');
            Route::get('/{id}/assignments/{assignment}/services', [ServiceProviderAdminController::class, 'services'])->whereNumber(['id', 'assignment']);
            Route::middleware('permission:maintenance.view')->group(function () {
                Route::get('/requests', [ProviderAdminWorkController::class, 'index']);
                Route::get('/{id}/requests', [ProviderAdminWorkController::class, 'index'])->whereNumber('id');
                Route::get('/{id}/requests/{orderId}', [ProviderAdminWorkController::class, 'show'])->whereNumber(['id', 'orderId']);
            });

            Route::middleware('permission:service_providers.manage')->group(function () {
                Route::get('/options', [ServiceProviderAdminController::class, 'options']);
                Route::post('/', [ServiceProviderAdminController::class, 'store']);
                Route::put('/{id}', [ServiceProviderAdminController::class, 'update'])->whereNumber('id');
                Route::post('/{id}/assignments/{assignment}/services', [ServiceProviderAdminController::class, 'saveService'])->whereNumber(['id', 'assignment']);
                Route::put('/{id}/assignments/{assignment}/services/{service}', [ServiceProviderAdminController::class, 'saveService'])->whereNumber(['id', 'assignment', 'service']);
                Route::middleware(['permission:maintenance.view', 'permission:maintenance.update'])->group(function () {
                    Route::get('/{id}/intake-options', [ProviderAdminWorkController::class, 'options'])->whereNumber('id');
                    Route::post('/{id}/requests', [ProviderAdminWorkController::class, 'assign'])->whereNumber('id');
                    Route::patch('/{id}/requests/{orderId}/quote', [ProviderAdminWorkController::class, 'review'])->whereNumber(['id', 'orderId']);
                });
            });
        });

        // Dashboard
        Route::middleware('permission:associations.view')->prefix('workspace')->group(function () {
            Route::get('/records/{module}', [\App\Http\Controllers\Api\ExecutiveRecordsController::class, 'index']);
            Route::post('/records/{module}/review', [\App\Http\Controllers\Api\ExecutiveRecordsController::class, 'review']);
            Route::get('/followup', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'index'])->middleware('permission:meetings.view');
            Route::get('/followup/settings', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'settings'])->middleware('permission:settings.view');
            Route::put('/followup/settings', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'updateSettings'])->middleware('permission:settings.update');
            Route::get('/followup/meetings/{id}', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'show'])->whereNumber('id')->middleware('permission:meetings.view');
            Route::post('/followup/meetings', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'store'])->middleware('permission:meetings.create');
            Route::post('/followup/meetings/{id}/document', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'document'])->whereNumber('id')->middleware('permission:meetings.update');
            Route::post('/followup/reminders', [\App\Http\Controllers\Api\MeetingFollowupController::class, 'reminder'])->middleware('permission:meetings.update');
        });
        Route::get('/workspace/overview', [\App\Http\Controllers\Api\WorkspaceController::class, 'overview'])
            ->middleware('permission:associations.view');
        Route::get('/workspace/unassigned', [\App\Http\Controllers\Api\WorkspaceController::class, 'unassigned'])
            ->middleware('permission:settings.view');
        Route::post('/workspace/unassigned/{module}/{id}/assign', [\App\Http\Controllers\Api\WorkspaceController::class, 'assign'])
            ->middleware('permission:settings.update');
        Route::get('/dashboard', [DashboardController::class, 'index'])
            ->middleware('permission:dashboard.view');

        // Global Search (gated; throttled per user/IP to prevent abusive scraping)
        Route::middleware(['permission:search.use', 'throttle:120,1'])->group(function () {
            Route::get('/search', [GlobalSearchController::class, 'search']);
            Route::get('/search/ai', [GlobalSearchController::class, 'aiSearch']);
        });

        // ── Notifications (in-app, real-time via polling) ────────────────
        // No permission gate beyond auth — every user can see their own
        // notifications; the rows are scoped to user_id / owner_id server-side.
        Route::get('/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::get('/notifications/catalog', [NotificationController::class, 'catalog'])
            ->middleware('permission:settings.view');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::delete('/notifications/clear', [NotificationController::class, 'clearAll']);
        Route::post('/notifications/test', [NotificationController::class, 'sendTest'])
            ->middleware('permission:settings.update');
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markRead'])->whereNumber('id');
        Route::delete('/notifications/{id}', [NotificationController::class, 'destroy'])->whereNumber('id');

        // AI (gated to ai.use; aggressively throttled to bound LLM cost & abuse)
        Route::middleware(['permission:ai.use', 'throttle:30,1'])->group(function () {
            Route::post('/ai/chat', [AiController::class, 'chat']);
            Route::get('/ai/insights', [AiController::class, 'insights']);
            Route::post('/ai/suggest', [AiController::class, 'suggest']);
        });
        // Test connection: only privileged users (settings managers) may probe.
        Route::post('/ai/test', [AiController::class, 'test'])
            ->middleware(['permission:ai.test,settings.update', 'throttle:10,1']);

        // Settings (read = settings.view, write = settings.update)
        Route::get('/settings/{key}', [SettingsController::class, 'show'])
            ->middleware('permission:settings.view');
        Route::put('/settings/{key}', [SettingsController::class, 'update'])
            ->middleware('permission:settings.update');

        // ── Users management (strict) ─────────────────────────────────────────
        Route::middleware('permission:users.view')->group(function () {
            Route::get('/users/stats', [UserController::class, 'stats']);
            Route::get('/users', [UserController::class, 'index']);
            Route::get('/users/{id}', [UserController::class, 'show']);
            Route::get('/users/{id}/activity-log', [UserController::class, 'activityLog']);
        });
        Route::post('/users', [UserController::class, 'store'])
            ->middleware('permission:users.create');
        Route::put('/users/{id}', [UserController::class, 'update'])
            ->middleware('permission:users.update');
        Route::delete('/users/{id}', [UserController::class, 'destroy'])
            ->middleware('permission:users.delete');
        Route::post('/users/bulk-delete', [UserController::class, 'bulkDelete'])
            ->middleware('permission:users.delete');
        Route::post('/users/bulk-status', [UserController::class, 'bulkUpdateStatus'])
            ->middleware('permission:users.toggle_status');
        Route::patch('/users/{id}/toggle-status', [UserController::class, 'toggleStatus'])
            ->middleware('permission:users.toggle_status');

        // ── User Detail modal — avatar management ────────────────────────────
        // NOTE: admin password reset is intentionally NOT exposed — the
        // platform is OTP-only and never relies on knowing a user's password.
        Route::post('/users/{id}/avatar', [UserController::class, 'uploadAvatar'])
            ->middleware('permission:users.update');
        Route::delete('/users/{id}/avatar', [UserController::class, 'removeAvatar'])
            ->middleware('permission:users.update');

        // ── Roles & Permissions management (strict) ──────────────────────────
        Route::middleware('permission:roles.view')->group(function () {
            Route::get('/roles/stats', [RoleController::class, 'stats']);
            Route::get('/roles', [RoleController::class, 'index']);
            Route::get('/roles/{id}', [RoleController::class, 'show']);
            Route::get('/permissions', [PermissionController::class, 'index']);
        });
        Route::post('/roles', [RoleController::class, 'store'])
            ->middleware('permission:roles.create');
        Route::put('/roles/{id}', [RoleController::class, 'update'])
            ->middleware('permission:roles.update');
        Route::delete('/roles/{id}', [RoleController::class, 'destroy'])
            ->middleware('permission:roles.delete');
        Route::put('/roles/{id}/permissions', [RoleController::class, 'syncPermissions'])
            ->middleware('permission:roles.assign_permissions');

        // ── Owners ────────────────────────────────────────────────────────────
        Route::get('/owners/import/template', [\App\Http\Controllers\Api\OwnerSpreadsheetController::class, 'template'])->middleware('permission:owners.create');
        Route::post('/owners/import/preview', [\App\Http\Controllers\Api\OwnerSpreadsheetController::class, 'preview'])->middleware(['permission:owners.create', 'throttle:20,1']);
        Route::post('/owners/import/commit', [\App\Http\Controllers\Api\OwnerSpreadsheetController::class, 'commit'])->middleware('permission:owners.create');
        Route::middleware('permission:owners.view')->group(function () {
            Route::get('/owners/stats', [OwnerController::class, 'stats']);
            Route::get('/owners/export', [OwnerController::class, 'export']);
            Route::get('/owners/import-template', [OwnerController::class, 'importTemplate']);
            Route::get('/owners', [OwnerController::class, 'index']);
            Route::get('/owners/{id}', [OwnerController::class, 'show']);
        });
        Route::post('/owners', [OwnerController::class, 'store'])->middleware('permission:owners.create');
        Route::get('/owners/{id}/portal-access', [\App\Http\Controllers\Api\OwnerPortalAccessController::class, 'show'])
            ->whereNumber('id')->middleware(['permission:owners.update', 'permission:users.view']);
        Route::post('/owners/{id}/portal-access', [\App\Http\Controllers\Api\OwnerPortalAccessController::class, 'store'])
            ->whereNumber('id')->middleware('permission:owners.update');
        Route::post('/owners/link-existing', [OwnerController::class, 'linkExisting'])->middleware('permission:owners.create');
        Route::post('/owners/import', [OwnerController::class, 'import'])->middleware('permission:owners.create');
        Route::post('/owners/bulk-delete', [OwnerController::class, 'bulkDelete'])->middleware('permission:owners.delete');
        Route::post('/owners/bulk-status', [OwnerController::class, 'bulkUpdateStatus'])->middleware('permission:owners.update');
        Route::patch('/owners/{id}/toggle-status', [OwnerController::class, 'toggleStatus'])->middleware('permission:owners.update');
        Route::put('/owners/{id}', [OwnerController::class, 'update'])->middleware('permission:owners.update');
        Route::delete('/owners/{id}', [OwnerController::class, 'destroy'])->middleware('permission:owners.delete');

        // ── Association Managers (under associations.* perms) ────────────────
        Route::middleware('permission:associations.view')->group(function () {
            Route::get('/association-managers/stats', [AssociationManagerController::class, 'stats']);
            Route::get('/association-managers', [AssociationManagerController::class, 'index']);
            Route::get('/association-managers/{id}', [AssociationManagerController::class, 'show']);
        });
        Route::post('/association-managers', [AssociationManagerController::class, 'store'])->middleware('permission:associations.create');
        Route::post('/association-managers/bulk-delete', [AssociationManagerController::class, 'bulkDelete'])->middleware('permission:associations.delete');
        Route::patch('/association-managers/{id}/toggle-status', [AssociationManagerController::class, 'toggleStatus'])->middleware('permission:associations.update');
        Route::put('/association-managers/{id}', [AssociationManagerController::class, 'update'])->middleware('permission:associations.update');
        Route::delete('/association-managers/{id}', [AssociationManagerController::class, 'destroy'])->middleware('permission:associations.delete');

        // ── Associations ─────────────────────────────────────────────────────
        Route::get('/documents/{module}/{id}', [RecordDocumentController::class, 'show'])->whereNumber('id');
        Route::get('/associations/{id}/branding', [AssociationBrandingController::class, 'show'])->middleware('permission:associations.view');
        Route::post('/associations/{id}/branding', [AssociationBrandingController::class, 'update'])->middleware('permission:associations.update');
        Route::get('/associations/{id}/invoice-settings', [\App\Http\Controllers\Api\AssociationInvoiceSettingsController::class, 'show'])->middleware('permission:associations.view,invoices.view');
        Route::put('/associations/{id}/invoice-settings', [\App\Http\Controllers\Api\AssociationInvoiceSettingsController::class, 'update'])->middleware('permission:associations.update');
        Route::middleware('permission:associations.view')->group(function () {
            Route::get('/associations/stats', [AssociationController::class, 'stats']);
            Route::get('/associations', [AssociationController::class, 'index']);
            Route::get('/associations/{id}', [AssociationController::class, 'show']);
            Route::get('/associations/{id}/bookings', [FacilityController::class, 'associationBookings']);
        });
        Route::post('/associations', [AssociationController::class, 'store'])->middleware('permission:associations.create');
        Route::post('/associations/bulk-delete', [AssociationController::class, 'bulkDelete'])->middleware('permission:associations.delete');
        Route::post('/associations/bulk-status', [AssociationController::class, 'bulkUpdateStatus'])->middleware('permission:associations.update');
        Route::patch('/associations/{id}/toggle-status', [AssociationController::class, 'toggleStatus'])->middleware('permission:associations.update');
        Route::put('/associations/{id}', [AssociationController::class, 'update'])->middleware('permission:associations.update');
        Route::delete('/associations/{id}', [AssociationController::class, 'destroy'])->middleware('permission:associations.delete');

        // ── Property Managers ────────────────────────────────────────────────
        Route::middleware('permission:properties.view')->group(function () {
            Route::get('/property-managers/stats', [PropertyManagerController::class, 'stats']);
            Route::get('/property-managers', [PropertyManagerController::class, 'index']);
            Route::get('/property-managers/{id}', [PropertyManagerController::class, 'show']);
        });
        Route::post('/property-managers', [PropertyManagerController::class, 'store'])->middleware('permission:properties.create');
        Route::post('/property-managers/bulk-delete', [PropertyManagerController::class, 'bulkDelete'])->middleware('permission:properties.delete');
        Route::patch('/property-managers/{id}/toggle-status', [PropertyManagerController::class, 'toggleStatus'])->middleware('permission:properties.update');
        Route::put('/property-managers/{id}', [PropertyManagerController::class, 'update'])->middleware('permission:properties.update');
        Route::delete('/property-managers/{id}', [PropertyManagerController::class, 'destroy'])->middleware('permission:properties.delete');

        // ── Properties ───────────────────────────────────────────────────────
        Route::middleware('permission:properties.view')->group(function () {
            Route::get('/properties/stats', [PropertyController::class, 'stats']);
            Route::get('/properties', [PropertyController::class, 'index']);
            Route::get('/properties/{id}', [PropertyController::class, 'show']);
            Route::get('/properties/{id}/related/association', [PropertyController::class, 'relatedAssociation']);
            Route::get('/properties/{id}/related/units', [PropertyController::class, 'relatedUnits']);
            Route::get('/properties/{id}/related/owners', [PropertyController::class, 'relatedOwners']);
            Route::get('/properties/{id}/related/facilities', [PropertyController::class, 'relatedFacilities']);
            Route::get('/properties/{id}/related/maintenance', [PropertyController::class, 'relatedMaintenance']);
            Route::get('/properties/{id}/related/contracts', [PropertyController::class, 'relatedContracts']);
            Route::get('/properties/{id}/related/invoices', [PropertyController::class, 'relatedInvoices']);
            Route::get('/properties/{id}/related/meetings', [PropertyController::class, 'relatedMeetings']);
            Route::get('/properties/{id}/related/legal-cases', [PropertyController::class, 'relatedLegalCases']);
            Route::get('/properties/{id}/related/approvals', [PropertyController::class, 'relatedApprovals']);
            Route::get('/properties/{propertyId}/meters', [PropertyController::class, 'listUtilityMeters']);
        });
        Route::post('/properties', [PropertyController::class, 'store'])->middleware('permission:properties.create');
        Route::post('/properties/bulk-delete', [PropertyController::class, 'bulkDelete'])->middleware('permission:properties.delete');
        Route::post('/properties/bulk-status', [PropertyController::class, 'bulkUpdateStatus'])->middleware('permission:properties.update');
        Route::put('/properties/{id}', [PropertyController::class, 'update'])->middleware('permission:properties.update');
        Route::delete('/properties/{id}', [PropertyController::class, 'destroy'])->middleware('permission:properties.delete');
        Route::post('/properties/{propertyId}/meters', [PropertyController::class, 'storeUtilityMeter'])->middleware('permission:properties.update');
        Route::put('/properties/{propertyId}/meters/{meterId}', [PropertyController::class, 'updateUtilityMeter'])->middleware('permission:properties.update');
        Route::delete('/properties/{propertyId}/meters/{meterId}', [PropertyController::class, 'destroyUtilityMeter'])->middleware('permission:properties.update');
        Route::post('/properties/{propertyId}/owners', [PropertyController::class, 'attachOwner'])->middleware('permission:properties.update');
        Route::post('/properties/{propertyId}/documents', [PropertyController::class, 'storeDocument'])->middleware('permission:properties.update');
        Route::delete('/properties/{propertyId}/documents/{docId}', [PropertyController::class, 'destroyDocument'])->middleware('permission:properties.update');
        Route::post('/properties/{propertyId}/documents/bulk-delete', [PropertyController::class, 'bulkDeleteDocuments'])->middleware('permission:properties.update');
        Route::post('/properties/{propertyId}/components', [PropertyController::class, 'storeComponents'])->middleware('permission:properties.update');

        // ── Units ────────────────────────────────────────────────────────────
        Route::middleware('permission:units.view')->group(function () {
            Route::get('/units/stats', [UnitController::class, 'stats']);
            Route::get('/units', [UnitController::class, 'index']);
            Route::get('/units/{id}', [UnitController::class, 'show']);
        });
        Route::post('/units', [UnitController::class, 'store'])->middleware('permission:units.create');
        Route::post('/units/bulk-delete', [UnitController::class, 'bulkDelete'])->middleware('permission:units.delete');
        Route::post('/units/bulk-status', [UnitController::class, 'bulkUpdateStatus'])->middleware('permission:units.update');
        Route::put('/units/{id}', [UnitController::class, 'update'])->middleware('permission:units.update');
        Route::delete('/units/{id}', [UnitController::class, 'destroy'])->middleware('permission:units.delete');
        Route::patch('/units/{id}/toggle-status', [UnitController::class, 'toggleStatus'])->middleware('permission:units.update');
        Route::post('/units/{unitId}/components', [UnitController::class, 'storeComponents'])->middleware('permission:units.update');
        Route::post('/units/{unitId}/private-parts', [UnitController::class, 'storePrivateParts'])->middleware('permission:units.update');
        Route::post('/units/{unitId}/owners', [UnitController::class, 'syncOwners'])->middleware('permission:units.update');
        // Generic attachments API – accepts both images and documents
        // (PDF, Word, Excel, …). The `images` routes below are kept as
        // backward-compat aliases so older frontend builds keep working.
        Route::post('/units/{unitId}/attachments', [UnitController::class, 'uploadAttachments'])->middleware('permission:units.update');
        Route::put('/units/{unitId}/attachments/{attachmentId}', [UnitController::class, 'updateAttachment'])->middleware('permission:units.update');
        Route::delete('/units/{unitId}/attachments/{attachmentId}', [UnitController::class, 'deleteAttachment'])->middleware('permission:units.update');

        Route::post('/units/{unitId}/images', [UnitController::class, 'uploadImages'])->middleware('permission:units.update');
        Route::put('/units/{unitId}/images/{imageId}', [UnitController::class, 'updateImage'])->middleware('permission:units.update');
        Route::delete('/units/{unitId}/images/{imageId}', [UnitController::class, 'deleteImage'])->middleware('permission:units.update');

        // ── Unified Person Search (gated: requires at least one PII view permission) ──
        Route::get('/people/search', [PersonSearchController::class, 'search'])
            ->middleware('permission:owners.view,contracts.view,properties.view,associations.view,legal_cases.view');

        // ── Activity Logs ────────────────────────────────────────────────────
        Route::get('/activity-logs', [ActivityLogController::class, 'index'])
            ->middleware('permission:activity_log.view');

        // ── Tenants (under contracts.*) ──────────────────────────────────────
        Route::middleware('permission:contracts.view')->group(function () {
            Route::get('/tenants', [TenantController::class, 'index']);
            Route::get('/tenants/{id}', [TenantController::class, 'show']);
        });
        Route::post('/tenants', [TenantController::class, 'store'])->middleware('permission:contracts.create');
        Route::put('/tenants/{id}', [TenantController::class, 'update'])->middleware('permission:contracts.update');
        Route::delete('/tenants/{id}', [TenantController::class, 'destroy'])->middleware('permission:contracts.delete');

        // ── Contracts ────────────────────────────────────────────────────────
        Route::middleware('permission:contracts.view')->group(function () {
            Route::get('/contracts/stats', [ContractController::class, 'stats']);
            Route::get('/contracts/clauses', [ContractController::class, 'clauses']);
            Route::get('/contracts', [ContractController::class, 'index']);
            Route::get('/contracts/{id}', [ContractController::class, 'show']);
        });
        Route::post('/contracts', [ContractController::class, 'store'])->middleware('permission:contracts.create');
        Route::put('/contracts/{id}', [ContractController::class, 'update'])->middleware('permission:contracts.update');
        Route::delete('/contracts/{id}', [ContractController::class, 'destroy'])->middleware('permission:contracts.delete');
        Route::patch('/contracts/{id}/terminate', [ContractController::class, 'terminate'])->middleware('permission:contracts.update');

        // ── Cities & Districts (read = any authenticated user; write = settings.update) ───
        // These are reference data (used by dropdowns) so reads are allowed for any
        // authenticated user. Bulk export/import templates require reports.export.
        Route::middleware('permission:reports.export')->group(function () {
            Route::get('/cities/export', [CityController::class, 'export']);
            Route::get('/cities/import-template', [CityController::class, 'importTemplate']);
            Route::get('/cities/{cityId}/districts/export', [CityController::class, 'exportDistricts']);
            Route::get('/cities/{cityId}/districts/import-template', [CityController::class, 'districtsImportTemplate']);
        });
        Route::get('/cities', [CityController::class, 'index']);
        Route::get('/cities/{id}', [CityController::class, 'show']);
        Route::get('/cities/{cityId}/districts', [CityController::class, 'districts']);
        Route::middleware('permission:settings.update')->group(function () {
            Route::post('/cities/import', [CityController::class, 'import']);
            Route::post('/cities', [CityController::class, 'store']);
            Route::put('/cities/{id}', [CityController::class, 'update']);
            Route::delete('/cities/{id}', [CityController::class, 'destroy']);
            Route::post('/cities/{cityId}/districts/import', [CityController::class, 'importDistricts']);
            Route::post('/cities/{cityId}/districts', [CityController::class, 'storeDistrict']);
            Route::put('/cities/{cityId}/districts/{districtId}', [CityController::class, 'updateDistrict']);
            Route::delete('/cities/{cityId}/districts/{districtId}', [CityController::class, 'destroyDistrict']);
        });

        // ── Meetings ─────────────────────────────────────────────────────────
        Route::middleware('permission:meetings.view')->group(function () {
            Route::get('/meetings/stats', [MeetingController::class, 'stats']);
            Route::get('/meetings', [MeetingController::class, 'index']);
            Route::get('/meetings/{id}', [MeetingController::class, 'show']);
            Route::get('/meetings/{meetingId}/resolutions', [MeetingController::class, 'resolutions']);
        });
        Route::post('/meetings', [MeetingController::class, 'store'])->middleware('permission:meetings.create');
        Route::put('/meetings/{id}', [MeetingController::class, 'update'])->middleware('permission:meetings.update');
        Route::delete('/meetings/{id}', [MeetingController::class, 'destroy'])->middleware('permission:meetings.delete');
        Route::post('/meetings/{id}/invite', [MeetingController::class, 'invite'])->middleware('permission:meetings.update');
        Route::put('/meetings/{id}/attendance', [MeetingController::class, 'updateAttendance'])->middleware('permission:meetings.attendance');
        Route::post('/meetings/{meetingId}/resolutions', [MeetingController::class, 'storeResolution'])->middleware('permission:meetings.update');
        Route::put('/meetings/{meetingId}/resolutions/{resolutionId}', [MeetingController::class, 'updateResolution'])->middleware('permission:meetings.update');
        Route::delete('/meetings/{meetingId}/resolutions/{resolutionId}', [MeetingController::class, 'destroyResolution'])->middleware('permission:meetings.update');

        // ── Legal Cases ──────────────────────────────────────────────────────
        Route::middleware('permission:legal_cases.view')->group(function () {
            Route::get('/legal-cases/stats', [LegalCaseController::class, 'stats']);
            Route::get('/legal-cases', [LegalCaseController::class, 'index']);
            Route::get('/legal-cases/{caseId}/updates', [LegalCaseController::class, 'updates']);
            Route::get('/legal-cases/{id}', [LegalCaseController::class, 'show']);
            Route::get('/legal-cases/{caseId}/permissions', [CasePermissionController::class, 'index']);
            Route::get('/legal-cases/{caseId}/messages', [CaseMessageController::class, 'index']);
            Route::get('/legal-cases/{caseId}/reminders', [CaseReminderController::class, 'index']);
        });
        Route::post('/legal-cases', [LegalCaseController::class, 'store'])->middleware('permission:legal_cases.create');
        Route::post('/legal-cases/upload-document', [LegalCaseController::class, 'uploadDocument'])->middleware('permission:legal_cases.update');
        Route::post('/legal-cases/{caseId}/updates', [LegalCaseController::class, 'storeUpdate'])->middleware('permission:legal_cases.update');
        Route::put('/legal-cases/{caseId}/updates/{updateId}', [LegalCaseController::class, 'updateUpdate'])->middleware('permission:legal_cases.update');
        Route::delete('/legal-cases/{caseId}/updates/{updateId}', [LegalCaseController::class, 'destroyUpdate'])->middleware('permission:legal_cases.update');
        Route::put('/legal-cases/{id}', [LegalCaseController::class, 'update'])->middleware('permission:legal_cases.update');
        Route::delete('/legal-cases/{id}', [LegalCaseController::class, 'destroy'])->middleware('permission:legal_cases.delete');
        Route::post('/legal-cases/{caseId}/permissions', [CasePermissionController::class, 'store'])->middleware('permission:legal_cases.update');
        Route::put('/legal-cases/{caseId}/permissions/{permId}', [CasePermissionController::class, 'update'])->middleware('permission:legal_cases.update');
        Route::delete('/legal-cases/{caseId}/permissions/{permId}', [CasePermissionController::class, 'destroy'])->middleware('permission:legal_cases.update');
        Route::post('/legal-cases/{caseId}/messages', [CaseMessageController::class, 'store'])->middleware('permission:legal_cases.update');
        Route::post('/legal-cases/{caseId}/messages/upload', [CaseMessageController::class, 'uploadAttachment'])->middleware('permission:legal_cases.update');
        Route::patch('/legal-cases/{caseId}/messages/{msgId}/pin', [CaseMessageController::class, 'pin'])->middleware('permission:legal_cases.update');
        Route::post('/legal-cases/{caseId}/messages/mark-read', [CaseMessageController::class, 'markRead'])->middleware('permission:legal_cases.view');
        Route::post('/legal-cases/{caseId}/reminders', [CaseReminderController::class, 'store'])->middleware('permission:legal_cases.update');
        Route::put('/legal-cases/{caseId}/reminders/{remId}', [CaseReminderController::class, 'update'])->middleware('permission:legal_cases.update');
        Route::patch('/legal-cases/{caseId}/reminders/{remId}/dismiss', [CaseReminderController::class, 'dismiss'])->middleware('permission:legal_cases.update');
        Route::delete('/legal-cases/{caseId}/reminders/{remId}', [CaseReminderController::class, 'destroy'])->middleware('permission:legal_cases.update');

        // ── Legal Representatives ────────────────────────────────────────────
        Route::middleware('permission:legal_cases.view')->group(function () {
            Route::get('/legal-representatives/stats', [LegalRepresentativeController::class, 'stats']);
            Route::get('/legal-representatives', [LegalRepresentativeController::class, 'index']);
            Route::get('/legal-representatives/{id}', [LegalRepresentativeController::class, 'show']);
        });
        Route::post('/legal-representatives', [LegalRepresentativeController::class, 'store'])->middleware('permission:legal_cases.create');
        Route::put('/legal-representatives/{id}', [LegalRepresentativeController::class, 'update'])->middleware('permission:legal_cases.update');
        Route::delete('/legal-representatives/{id}', [LegalRepresentativeController::class, 'destroy'])->middleware('permission:legal_cases.delete');

        // ── Invoices ─────────────────────────────────────────────────────────
        // {id} is constrained to digits so a stray request to e.g.
        // /invoices/create never lands on show() and 500s the way it did
        // pre-fix; instead the router cleanly returns 404.
        Route::middleware('permission:invoices.view')->group(function () {
            Route::get('/invoices/stats', [InvoiceController::class, 'stats']);
            Route::get('/invoices', [InvoiceController::class, 'index']);
            Route::get('/invoices/{id}', [InvoiceController::class, 'show'])->whereNumber('id');
            Route::get('/invoices/{id}/pdf-data', [InvoicePdfController::class, 'show'])->whereNumber('id');
        });
        Route::post('/invoices', [InvoiceController::class, 'store'])->middleware('permission:invoices.create');
        Route::put('/invoices/{id}', [InvoiceController::class, 'update'])->whereNumber('id')->middleware('permission:invoices.update');
        Route::delete('/invoices/{id}', [InvoiceController::class, 'destroy'])->whereNumber('id')->middleware('permission:invoices.delete');
        // ZATCA-compliant lifecycle: edit-after-issue is forbidden, so we
        // expose cancel + reissue instead. Both require invoices.update so
        // the same admins who could edit drafts can cancel/replace issued
        // invoices, but neither bypasses the legal audit trail.
        Route::post('/invoices/{id}/cancel', [InvoiceController::class, 'cancel'])->whereNumber('id')->middleware('permission:invoices.update');
        Route::post('/invoices/{id}/reissue', [InvoiceController::class, 'reissue'])->whereNumber('id')->middleware('permission:invoices.update');

        // ── Vouchers ─────────────────────────────────────────────────────────
        // Same digit-only constraint to stop /vouchers/create from being
        // resolved to show("create") when the SPA accidentally pushes that
        // path.
        Route::middleware('permission:vouchers.view')->group(function () {
            Route::get('/vouchers/stats', [VoucherController::class, 'stats']);
            Route::get('/vouchers', [VoucherController::class, 'index']);
            Route::get('/vouchers/{id}', [VoucherController::class, 'show'])->whereNumber('id');
        });
        Route::post('/vouchers', [VoucherController::class, 'store'])->middleware('permission:vouchers.create');
        Route::put('/vouchers/{id}', [VoucherController::class, 'update'])->whereNumber('id')->middleware('permission:vouchers.update');
        Route::delete('/vouchers/{id}', [VoucherController::class, 'destroy'])->whereNumber('id')->middleware('permission:vouchers.delete');

        // ── Parking Spots ───────────────────────────────────────────────────
        Route::middleware('permission:vehicles.view')->group(function () {
            Route::get('/parking-spots/stats', [ParkingSpotController::class, 'stats']);
            Route::get('/parking-spots', [ParkingSpotController::class, 'index']);
            Route::get('/parking-spots/{id}', [ParkingSpotController::class, 'show']);
        });
        Route::post('/parking-spots', [ParkingSpotController::class, 'store'])->middleware('permission:vehicles.create');
        Route::put('/parking-spots/{id}', [ParkingSpotController::class, 'update'])->middleware('permission:vehicles.update');
        Route::delete('/parking-spots/{id}', [ParkingSpotController::class, 'destroy'])->middleware('permission:vehicles.delete');

        // ── Vehicles ─────────────────────────────────────────────────────────
        Route::middleware('permission:vehicles.view')->group(function () {
            Route::get('/vehicles/stats', [VehicleController::class, 'stats']);
            Route::get('/vehicles', [VehicleController::class, 'index']);
            Route::get('/vehicles/{id}', [VehicleController::class, 'show']);
        });
        Route::post('/vehicles', [VehicleController::class, 'store'])->middleware('permission:vehicles.create');
        Route::put('/vehicles/{id}', [VehicleController::class, 'update'])->middleware('permission:vehicles.update');
        Route::delete('/vehicles/{id}', [VehicleController::class, 'destroy'])->middleware('permission:vehicles.delete');

        // ── Transactions (under vehicles.* perms) ────────────────────────────
        Route::middleware('permission:vehicles.view')->group(function () {
            Route::get('/transactions/stats', [TransactionController::class, 'stats']);
            Route::get('/transactions', [TransactionController::class, 'index']);
            Route::get('/transactions/{id}', [TransactionController::class, 'show']);
        });
        Route::post('/transactions', [TransactionController::class, 'store'])->middleware('permission:vehicles.create');
        Route::put('/transactions/{id}', [TransactionController::class, 'update'])->middleware('permission:vehicles.update');
        Route::delete('/transactions/{id}', [TransactionController::class, 'destroy'])->middleware('permission:vehicles.delete');

        // ── Votes ────────────────────────────────────────────────────────────
        Route::middleware('permission:votes.view')->group(function () {
            Route::get('/votes/stats', [VoteController::class, 'stats']);
            Route::get('/votes/association-owners-count/{associationId}', [VoteController::class, 'associationOwnersCount']);
            Route::get('/votes', [VoteController::class, 'index']);
            Route::get('/votes/{id}', [VoteController::class, 'show']);
        });
        Route::post('/votes', [VoteController::class, 'store'])->middleware('permission:votes.create');
        Route::put('/votes/{id}', [VoteController::class, 'update'])->middleware('permission:votes.update');
        Route::delete('/votes/{id}', [VoteController::class, 'destroy'])->middleware('permission:votes.delete');
        Route::post('/votes/{id}/cast', [VoteController::class, 'castVote'])->middleware('permission:votes.view');
        Route::post('/votes/{id}/advance-phase', [VoteController::class, 'advancePhase'])->middleware('permission:votes.update');

        // ── Facilities ──────────────────────────────────────────────────────
        Route::middleware('permission:facilities.view')->group(function () {
            Route::get('/facilities/stats', [FacilityController::class, 'stats']);
            Route::get('/facilities', [FacilityController::class, 'index']);
            Route::get('/facilities/{id}', [FacilityController::class, 'show']);
            Route::get('/facilities/{id}/availability', [FacilityController::class, 'availability']);
            Route::get('/facilities/{id}/bookings', [FacilityController::class, 'bookings']);
            Route::get('/bookings/stats', [FacilityController::class, 'bookingStats']);
            Route::get('/bookings', [FacilityController::class, 'allBookings']);
        });
        Route::post('/facilities', [FacilityController::class, 'store'])->middleware('permission:facilities.create');
        Route::put('/facilities/{id}', [FacilityController::class, 'update'])->middleware('permission:facilities.update');
        Route::delete('/facilities/{id}', [FacilityController::class, 'destroy'])->middleware('permission:facilities.delete');
        Route::post('/facilities/{id}/book', [FacilityController::class, 'book'])->middleware('permission:facilities.book');
        Route::post('/bookings/{id}/cancel', [FacilityController::class, 'cancelBooking'])->middleware('permission:facilities.cancel_booking');

        // ── Maintenance ─────────────────────────────────────────────────────
        Route::middleware('permission:maintenance.view')->group(function () {
            Route::get('/maintenance/stats', [MaintenanceController::class, 'stats']);
            Route::get('/maintenance', [MaintenanceController::class, 'index']);
            Route::get('/maintenance/{id}', [MaintenanceController::class, 'show']);
        });
        Route::post('/maintenance', [MaintenanceController::class, 'store'])->middleware('permission:maintenance.create');
        Route::put('/maintenance/{id}', [MaintenanceController::class, 'update'])->middleware('permission:maintenance.update');
        Route::patch('/maintenance/{id}/status', [MaintenanceController::class, 'updateStatus'])->middleware('permission:maintenance.update_status');
        Route::delete('/maintenance/{id}', [MaintenanceController::class, 'destroy'])->middleware('permission:maintenance.delete');

        // ── Reports ─────────────────────────────────────────────────────────
        Route::middleware('permission:reports.view')->group(function () {
            Route::get('/reports/financial', [ReportController::class, 'financial']);
            Route::get('/reports/owners', [ReportController::class, 'owners']);
            Route::get('/reports/properties', [ReportController::class, 'properties']);
            Route::get('/reports/contracts', [ReportController::class, 'contracts']);
            Route::get('/reports/maintenance', [ReportController::class, 'maintenance']);
            Route::get('/reports/legal', [ReportController::class, 'legal']);
            Route::get('/reports/meetings', [ReportController::class, 'meetings']);
            Route::get('/reports/parking', [ReportController::class, 'parking']);
            Route::get('/reports/users', [ReportController::class, 'users']);
        });

        // ── Export / Import ─────────────────────────────────────────────────
        Route::get('/export/{module}', [ExportImportController::class, 'export'])->middleware('permission:reports.export');
        Route::get('/export/{module}/template', [ExportImportController::class, 'template'])->middleware('permission:reports.export');
        Route::post('/import/{module}', [ExportImportController::class, 'import'])->middleware('permission:settings.update');

        // ── Generic resources fallback ───────────────────────────────────────
        // Each resource is mapped to a permission family. The permissive
        // ungated fallback was a major RBAC bypass vector and is removed.
        $resourceMap = [
            'maintenance-requests' => 'maintenance',
            'approval-requests'    => 'approvals',
        ];
        foreach ($resourceMap as $resource => $permPrefix) {
            $viewPerm   = $permPrefix . '.view';
            $createPerm = $permPrefix === 'approvals' ? 'approvals.approve' : ($permPrefix . '.create');
            $updatePerm = $permPrefix === 'approvals' ? 'approvals.approve' : ($permPrefix . '.update');
            $deletePerm = $permPrefix === 'approvals' ? 'approvals.reject'  : ($permPrefix . '.delete');

            Route::get("/{$resource}", [ResourceController::class, 'index'])
                ->defaults('resource', $resource)->middleware("permission:{$viewPerm}");
            Route::get("/{$resource}/{id}", [ResourceController::class, 'show'])
                ->defaults('resource', $resource)->middleware("permission:{$viewPerm}");
            Route::post("/{$resource}", [ResourceController::class, 'store'])
                ->defaults('resource', $resource)->middleware("permission:{$createPerm}");
            Route::put("/{$resource}/{id}", [ResourceController::class, 'update'])
                ->defaults('resource', $resource)->middleware("permission:{$updatePerm}");
            Route::delete("/{$resource}/{id}", [ResourceController::class, 'destroy'])
                ->defaults('resource', $resource)->middleware("permission:{$deletePerm}");
        }
    });
});
