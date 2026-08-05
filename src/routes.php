<?php

use Illuminate\Support\Facades\Route;
use Vctrs\Plugins\VbOemCert\Http\Controllers\AgencyOverviewController;
use Vctrs\Plugins\VbOemCert\Http\Controllers\CertificationAdminController;
use Vctrs\Plugins\VbOemCert\Http\Controllers\CertificationController;
use Vctrs\Plugins\VbOemCert\Http\Controllers\ComplianceReportController;
use Vctrs\Plugins\VbOemCert\Http\Controllers\RequirementAdminController;
use Vctrs\Plugins\VbOemCert\Http\Controllers\RequirementController;

// ── Session-authed /api/v1/oem-cert/* (extracted-plugin browser surface) ───────
// The ESM UI (dist/entry.js) fetches these as the logged-in user via the
// `session-api` group (auth:sanctum + tenant). Every handler returns the
// canonical ApiResponse envelope so the vendored axios client kit can unwrap it.
Route::middleware(['web', 'session-api'])
    ->prefix('api/v1/oem-cert')
    ->name('oem-cert.api.')
    ->group(function () {
        // ── Reads ─────────────────────────────────────────────────────────────
        Route::get('/overview', [CertificationController::class, 'overview'])
            ->middleware('can:oem_cert.view.rooftop')->name('overview');
        Route::get('/staff/{id}', [CertificationController::class, 'staff'])
            ->middleware('can:oem_cert.view.rooftop')->name('staff.show');
        Route::get('/assignable-staff', [CertificationController::class, 'assignableStaff'])
            ->middleware('can:oem_cert.view.rooftop')->name('assignable-staff');
        Route::get('/vault-documents', [CertificationController::class, 'vaultDocuments'])
            ->middleware('can:oem_cert.manage.rooftop')->name('vault-documents');

        Route::get('/requirements', [RequirementController::class, 'index'])
            ->middleware('can:oem_cert.view.rooftop')->name('requirements.index');

        Route::get('/compliance-report', [ComplianceReportController::class, 'index'])
            ->middleware('can:oem_cert.reports.view.rooftop')->name('compliance-report');

        Route::get('/agency-overview', [AgencyOverviewController::class, 'index'])
            ->middleware('can:oem_cert.view.agency')->name('agency-overview');

        // ── Certification mutations (manage tier) ─────────────────────────────
        Route::post('/certifications', [CertificationController::class, 'store'])
            ->middleware('can:oem_cert.manage.rooftop')->name('certifications.store');
        Route::put('/certifications/{id}', [CertificationController::class, 'update'])
            ->middleware('can:oem_cert.manage.rooftop')->where('id', '[0-9a-f-]+')->name('certifications.update');
        Route::delete('/certifications/{id}', [CertificationController::class, 'destroy'])
            ->middleware('can:oem_cert.manage.rooftop')->where('id', '[0-9a-f-]+')->name('certifications.destroy');

        // ── Certification admin (audited edit / soft-delete / restore) ────────
        Route::put('/certifications/{id}/admin', [CertificationAdminController::class, 'update'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('certifications.admin.update');
        Route::delete('/certifications/{id}/admin', [CertificationAdminController::class, 'softDelete'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('certifications.admin.softDelete');
        Route::post('/certifications/{id}/admin/restore', [CertificationAdminController::class, 'restore'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('certifications.admin.restore');

        // ── Requirement mutations (requirements.write tier) ───────────────────
        Route::post('/requirements', [RequirementController::class, 'store'])
            ->middleware('can:oem_cert.requirements.write.rooftop')->name('requirements.store');
        Route::put('/requirements/{id}', [RequirementController::class, 'update'])
            ->middleware('can:oem_cert.requirements.write.rooftop')->where('id', '[0-9a-f-]+')->name('requirements.update');
        Route::delete('/requirements/{id}', [RequirementController::class, 'destroy'])
            ->middleware('can:oem_cert.requirements.write.rooftop')->where('id', '[0-9a-f-]+')->name('requirements.destroy');

        // ── Requirement admin (audited edit / soft-delete / restore) ──────────
        Route::put('/requirements/{id}/admin', [RequirementAdminController::class, 'update'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('requirements.admin.update');
        Route::delete('/requirements/{id}/admin', [RequirementAdminController::class, 'softDelete'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('requirements.admin.softDelete');
        Route::post('/requirements/{id}/admin/restore', [RequirementAdminController::class, 'restore'])
            ->middleware('can:oem_cert.admin.manage.rooftop')->where('id', '[0-9a-f-]+')->name('requirements.admin.restore');
    });
