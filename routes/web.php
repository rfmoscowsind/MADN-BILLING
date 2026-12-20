<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\BillingDiscountController;
use App\Http\Controllers\BillingPolicyController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CpeController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\IdentitySecurityController;
use App\Http\Controllers\InstallationOrderController;
use App\Http\Controllers\InvoiceAdjustmentController;
use App\Http\Controllers\LegacyImportController;
use App\Http\Controllers\NetworkPlanController;
use App\Http\Controllers\NocController;
use App\Http\Controllers\ObservedBindingController;
use App\Http\Controllers\OpticalController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\PaymentExceptionController;
use App\Http\Controllers\ProviderReversalController;
use App\Http\Controllers\ProvisioningController;
use App\Http\Controllers\ProvisioningPreviewController;
use App\Http\Controllers\ServiceHoldController;
use App\Http\Controllers\SubscriptionController;
use App\Http\Controllers\TopologyController;
use App\Http\Controllers\TopologyObservationController;
use App\Http\Controllers\TopologyTelemetryController;
use App\Http\Controllers\TriPayController;
use App\Http\Middleware\IdentitySessionValid;
use App\Http\Middleware\NoStore;
use Illuminate\Support\Facades\Route;

Route::view('/', 'app')->middleware(NoStore::class);

Route::prefix('api/v1')->middleware(NoStore::class)->group(function (): void {
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');

    Route::post('/auth/mfa/verify', [AuthController::class, 'challenge'])->middleware('throttle:auth-factor');
    Route::post('/auth/reset-password', [IdentitySecurityController::class, 'resetPassword'])->middleware('throttle:auth-factor');

    Route::middleware(['auth', IdentitySessionValid::class, 'throttle:120,1'])->group(function (): void {
        Route::get('/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/me/sessions', [AuthController::class, 'sessions']);
        Route::delete('/me/sessions/{session}', [AuthController::class, 'revokeSession']);

        Route::middleware('throttle:auth-factor')->group(function (): void {
            Route::post('/me/phone/verify', [IdentitySecurityController::class, 'verifyPhone']);
            Route::post('/me/mfa/enroll', [IdentitySecurityController::class, 'startMfa']);
            Route::post('/me/mfa/confirm', [IdentitySecurityController::class, 'confirmMfa']);
            Route::post('/me/mfa/recovery-codes', [IdentitySecurityController::class, 'replaceRecoveryCodes']);
            Route::post('/me/mfa/disable', [IdentitySecurityController::class, 'disableMfa']);
        });

        Route::prefix('organizations/{organization}')->whereNumber('organization')->group(function (): void {
            Route::get('/', [OrganizationController::class, 'show']);
            Route::get('/roles', [OrganizationController::class, 'roles']);
            Route::post('/roles', [OrganizationController::class, 'createRole']);
            Route::patch('/roles/{role}', [OrganizationController::class, 'updateRole'])->whereNumber('role');
            Route::delete('/roles/{role}', [OrganizationController::class, 'deleteRole'])->whereNumber('role');
            Route::get('/members', [OrganizationController::class, 'members']);
            Route::post('/members', [OrganizationController::class, 'addMember']);
            Route::put('/members/{membership}/roles', [OrganizationController::class, 'updateMember'])->whereNumber('membership');
            Route::delete('/members/{membership}', [OrganizationController::class, 'removeMember'])->whereNumber('membership');
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::post('/customers', [CustomerController::class, 'store']);
            Route::get('/customers/{customer}', [CustomerController::class, 'show'])->whereUuid('customer');
            Route::patch('/customers/{customer}', [CustomerController::class, 'update'])->whereUuid('customer');
            Route::get('/customers/{customer}/locations', [CustomerController::class, 'locations'])->whereUuid('customer');
            Route::post('/customers/{customer}/locations', [CustomerController::class, 'storeLocation'])->whereUuid('customer');
            Route::patch('/customers/{customer}/locations/{location}', [CustomerController::class, 'updateLocation'])
                ->whereUuid('customer')->whereUuid('location');
            Route::get('/products', [CatalogController::class, 'index']);
            Route::post('/products', [CatalogController::class, 'store']);
            Route::get('/products/{product}/revisions', [CatalogController::class, 'history'])->whereUuid('product');
            Route::post('/products/{product}/revisions', [CatalogController::class, 'publish'])->whereUuid('product');
            Route::get('/customers/{customer}/locations/{location}/subscriptions', [SubscriptionController::class, 'index'])
                ->whereUuid('customer')->whereUuid('location');
            Route::post('/customers/{customer}/locations/{location}/subscriptions', [SubscriptionController::class, 'store'])
                ->whereUuid('customer')->whereUuid('location');
            Route::get('/installation-orders', [InstallationOrderController::class, 'index']);
            Route::get('/subscriptions/{subscription}/installation-order', [InstallationOrderController::class, 'show'])->whereUuid('subscription');
            Route::post('/subscriptions/{subscription}/installation-order', [InstallationOrderController::class, 'store'])->whereUuid('subscription');
            Route::post('/installation-orders/{order}/approve', [InstallationOrderController::class, 'approve'])->whereUuid('order');
            Route::post('/installation-orders/{order}/cancel', [InstallationOrderController::class, 'cancel'])->whereUuid('order');
            Route::get('/settings/billing', [BillingPolicyController::class, 'show']);
            Route::put('/settings/billing', [BillingPolicyController::class, 'save']);
            Route::get('/customers/{customer}/billing-policy', [BillingPolicyController::class, 'customer'])->whereUuid('customer');
            Route::put('/customers/{customer}/billing-policy', [BillingPolicyController::class, 'saveCustomer'])->whereUuid('customer');
            Route::get('/subscriptions/{subscription}/isolation-exception', [BillingPolicyController::class, 'isolationException'])->whereUuid('subscription');
            Route::put('/subscriptions/{subscription}/isolation-exception', [BillingPolicyController::class, 'saveIsolationException'])->whereUuid('subscription');
            Route::get('/payments/exceptions', [PaymentExceptionController::class, 'index']);
            Route::post('/payments/exceptions', [PaymentExceptionController::class, 'record']);
            Route::post('/payments/{payment}/refund', [PaymentExceptionController::class, 'refund'])->whereUuid('payment');
            Route::get('/payments/{payment}/refunds', [PaymentExceptionController::class, 'refunds'])->whereUuid('payment');
            Route::get('/subscriptions/{subscription}/discounts', [BillingDiscountController::class, 'index'])->whereUuid('subscription');
            Route::post('/subscriptions/{subscription}/discounts', [BillingDiscountController::class, 'store'])->whereUuid('subscription');
            Route::post('/subscriptions/{subscription}/discounts/{discount}/close', [BillingDiscountController::class, 'close'])->whereUuid('subscription')->whereUuid('discount');
            Route::get('/billing/reviews', [ServiceHoldController::class, 'reviews']);
            Route::get('/billing/reviews/{review}', [InvoiceAdjustmentController::class, 'preview'])->whereUuid('review');
            Route::post('/billing/reviews/{review}/resolve', [InvoiceAdjustmentController::class, 'resolve'])->whereUuid('review');
            Route::get('/subscriptions/{subscription}/holds', [ServiceHoldController::class, 'index'])->whereUuid('subscription');
            Route::post('/subscriptions/{subscription}/holds', [ServiceHoldController::class, 'store'])->whereUuid('subscription');
            Route::post('/subscriptions/{subscription}/holds/{hold}/release', [ServiceHoldController::class, 'release'])->whereUuid('subscription')->whereUuid('hold');
            Route::post('/billing/preview', [BillingController::class, 'preview']);
            Route::post('/subscriptions/{subscription}/billing-preview', [BillingController::class, 'previewSubscription'])->whereUuid('subscription');
            Route::get('/subscriptions/{subscription}/postpaid-forecast', [BillingController::class, 'postpaidForecast'])->whereUuid('subscription');
            Route::get('/invoices', [BillingController::class, 'invoices']);
            Route::get('/invoices/export', [BillingController::class, 'exportInvoices']);
            Route::post('/installation-orders/{order}/invoice', [BillingController::class, 'issueInstallation'])->whereUuid('order');
            Route::get('/payments/tripay', [TriPayController::class, 'index']);
            Route::post('/payments/tripay', [TriPayController::class, 'store']);
            Route::post('/payments/tripay/{checkout}/refresh', [TriPayController::class, 'refresh'])->whereUuid('checkout');
            Route::get('/payments/tripay/{checkout}/reversal', [ProviderReversalController::class, 'show'])->whereUuid('checkout');
            Route::post('/payments/tripay/{checkout}/reversal', [ProviderReversalController::class, 'resolve'])->whereUuid('checkout');
            Route::get('/payments', [BillingController::class, 'payments']);
            Route::get('/payments/export', [BillingController::class, 'exportPayments']);
            Route::post('/payments/verify', [BillingController::class, 'verify']);
            Route::get('/finance/summary', [BillingController::class, 'summary']);
            Route::prefix('noc')->middleware('throttle:60,1,noc-')->group(function (): void {
                Route::get('/nas', [NocController::class, 'nas']);
                Route::get('/nas/{nas}/health', [NocController::class, 'health'])->whereUuid('nas');
                Route::get('/nas/{nas}/bindings', [NocController::class, 'bindings'])->whereUuid('nas');
                Route::get('/nas/{nas}/bindings/{binding}/traffic', [NocController::class, 'traffic'])->whereUuid('nas')->whereUuid('binding');
                Route::get('/nas/{nas}/bindings/{binding}/history', [NocController::class, 'history'])->whereUuid('nas')->whereUuid('binding');
                Route::get('/nas/{nas}/bindings/{binding}/topology', [NocController::class, 'topology'])->whereUuid('nas')->whereUuid('binding');
                Route::get('/nas/{nas}/bindings/{binding}/cpe', [CpeController::class, 'show'])->whereUuid('nas')->whereUuid('binding');
            });
            Route::post('/network/optical/calculate', [OpticalController::class, 'calculate'])->middleware('throttle:30,1,optical-');
            Route::prefix('network/topologies')->middleware('throttle:30,1,topology-')->group(function (): void {
                Route::get('/', [TopologyController::class, 'index']);
                Route::post('/', [TopologyController::class, 'store']);
                Route::get('/service-candidates', [TopologyController::class, 'serviceCandidates']);
                Route::get('/{topology}', [TopologyController::class, 'show'])->whereUuid('topology');
                Route::put('/{topology}', [TopologyController::class, 'update'])->whereUuid('topology');
                Route::post('/{topology}/archive', [TopologyController::class, 'archive'])->whereUuid('topology');
                Route::get('/{topology}/revisions', [TopologyController::class, 'revisions'])->whereUuid('topology');
                Route::get('/{topology}/observations', [TopologyObservationController::class, 'index'])->whereUuid('topology');
                Route::post('/{topology}/observations', [TopologyObservationController::class, 'store'])->whereUuid('topology');
                Route::get('/{topology}/correlation', [TopologyObservationController::class, 'correlation'])->whereUuid('topology');
                Route::get('/{topology}/telemetry-correlation', [TopologyTelemetryController::class, 'show'])->whereUuid('topology');
            });
            Route::get('/network/pools/{pool}/availability', [NetworkPlanController::class, 'availability'])->whereUuid('pool');
            Route::get('/network/{resource}', [NetworkPlanController::class, 'index'])->whereIn('resource', ['domains', 'nas', 'pools', 'mappings', 'intents', 'outbox', 'exclusions', 'ipv6-pools', 'ipv6-reservations']);
            Route::post('/network/{resource}', [NetworkPlanController::class, 'create'])->whereIn('resource', ['domains', 'nas', 'pools', 'mappings', 'exclusions', 'ipv6-pools', 'ipv6-reservations']);
            Route::post('/subscriptions/{subscription}/network-intent', [NetworkPlanController::class, 'prepare'])->whereUuid('subscription');
            Route::post('/network/intents/{intent}/queue', [ProvisioningController::class, 'queue'])->whereUuid('intent');
            Route::post('/network/intents/{intent}/credentials', [ProvisioningController::class, 'credentials'])->whereUuid('intent')->middleware('throttle:network-credential');
            Route::post('/network/intents/{intent}/confirm-installation', [ProvisioningController::class, 'confirm'])->whereUuid('intent');
            Route::get('/network/intents/{intent}/manifest', [ProvisioningPreviewController::class, 'show'])->whereUuid('intent');
            Route::post('/network/intents/{intent}/reconcile-preview', [ProvisioningPreviewController::class, 'compare'])->whereUuid('intent');
            Route::get('/network/bindings', [ObservedBindingController::class, 'index']);
            Route::post('/network/bindings/discover', [ObservedBindingController::class, 'discover']);
            Route::post('/network/bindings', [ObservedBindingController::class, 'bind']);
            Route::post('/network/bindings/{binding}/release', [ObservedBindingController::class, 'release'])->whereUuid('binding');
            Route::get('/migration/imports', [LegacyImportController::class, 'index']);
            Route::post('/migration/imports', [LegacyImportController::class, 'stage']);
            Route::post('/migration/imports/billingnew', [LegacyImportController::class, 'stageBillingNew']);
            Route::get('/migration/imports/{batch}', [LegacyImportController::class, 'show'])->whereUuid('batch');
            Route::get('/migration/imports/{batch}/reconciliation', [LegacyImportController::class, 'reconciliation'])->whereUuid('batch');
            Route::post('/migration/imports/{batch}/commit', [LegacyImportController::class, 'commit'])->whereUuid('batch');
            Route::get('/network/migration-batches', [NetworkPlanController::class, 'batches']);
            Route::post('/network/migration-batches', [NetworkPlanController::class, 'saveBatch']);
            Route::post('/network/migration-batches/{batch}/review', [NetworkPlanController::class, 'reviewBatch'])->whereUuid('batch');
            Route::post('/network/migration-preview', [NetworkPlanController::class, 'migrationPreview']);
            Route::get('/audit-events', [OrganizationController::class, 'audit']);
            Route::patch('/settings/mfa', [IdentitySecurityController::class, 'organizationMfa'])->middleware('throttle:auth-factor');
        });
    });
});
