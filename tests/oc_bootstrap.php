<?php

declare(strict_types=1);

/**
 * Shared bootstrap for the OEM Certifications test suite.
 *
 * The plugin is mounted read-only at env OC_SRC (default /oc-src) inside the app
 * container; only the plugin's tests/ dir is synced into the worktree. So the
 * plugin's own classes are NOT on Composer's autoload map. This file:
 *
 *   - registers a PSR-4 autoloader mapping Vctrs\Plugins\VbOemCert\ → OC_SRC/src
 *     (for unit / job tests that reference plugin classes without installing it);
 *   - provides ocRunMigrations() to create the plugin tables directly (unit tests);
 *   - provides ocBindTenant() to bind a TenantContext;
 *   - provides ocInstallSignedAndBoot() — the proven signed-install → refresh →
 *     explicit-migrate → bootProviders sequence used by feature tests.
 *
 * Every function is guarded so requiring this file from multiple test files is safe.
 */

use App\Models\User;
use App\Plugins\ArtifactSigning;
use App\Plugins\PluginInstaller;
use App\Plugins\PluginManager;
use App\Plugins\PluginMigrator;
use App\Support\TenantContext;
use Illuminate\Support\Facades\File;

if (! function_exists('ocSrc')) {
    function ocSrc(): string
    {
        return getenv('OC_SRC') ?: '/oc-src';
    }
}

// ── PSR-4 autoloader for the mounted plugin src (idempotent) ────────────────────
if (! defined('OC_AUTOLOAD_REGISTERED')) {
    define('OC_AUTOLOAD_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'Vctrs\\Plugins\\VbOemCert\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $rel = substr($class, strlen($prefix));
        $file = ocSrc().'/src/'.str_replace('\\', '/', $rel).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}

if (! function_exists('ocRunMigrations')) {
    /**
     * Run the plugin's migration files directly (idempotent — each migration
     * short-circuits when its table already exists). Used by unit/job tests that
     * exercise plugin services against real tables without a full install.
     */
    function ocRunMigrations(): void
    {
        $dir = ocSrc().'/database/migrations';
        foreach (glob($dir.'/*.php') ?: [] as $path) {
            $migration = require $path; // returns the anonymous Migration instance
            $migration->up();
        }
    }
}

if (! function_exists('ocBindTenant')) {
    /**
     * Bind (and return) a TenantContext for the given user in PLUGIN_TEST_TENANT.
     */
    function ocBindTenant(string $userId, string $tenantId = PLUGIN_TEST_TENANT, string $type = 'rooftop'): TenantContext
    {
        // Empty traceId (matching the in-plugin test convention): the AuditObserver
        // then mints a fresh uuid per write, so multiple writes to the same
        // resource in one test don't collide on the audit_events unique key.
        $ctx = new TenantContext($userId, $type, $tenantId, '');
        app()->instance(TenantContext::class, $ctx);

        return $ctx;
    }
}

if (! function_exists('ocZip')) {
    /**
     * Recursively zip the mounted plugin source (manifest + src/ + database/ +
     * dist/) and return the temp ZIP path. Mirrors the shipping artifact the
     * installer expects. The path filter MUST agree with scripts/build-zip.sh and
     * the harness zip regex (Gotcha #6).
     */
    function ocZip(?string $srcDir = null): string
    {
        $srcDir = rtrim($srcDir ?? ocSrc(), '/');
        $zipPath = tempnam(sys_get_temp_dir(), 'oc-zip-').'.zip';

        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($srcDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($it as $file) {
            $rel = ltrim(str_replace($srcDir, '', $file->getPathname()), '/');
            if (! preg_match('#^(manifest\.json|src/|database/|dist/)#', $rel)) {
                continue; // ship only what install + runtime need
            }
            if ($file->isDir()) {
                $zip->addEmptyDir($rel);
            } else {
                $zip->addFile($file->getPathname(), $rel);
            }
        }
        $zip->close();

        return $zipPath;
    }
}

if (! function_exists('ocInstallSignedAndBoot')) {
    /**
     * Install the plugin from a freshly-signed ZIP (real VCTRS key from env),
     * then boot it so its routes/widgets/tables are live.
     *
     * CORE GAP (documented, not patched): PluginInstaller::installFromZip() runs
     * plugin migrations BEFORE PluginManager::refresh(), and PluginManager is a
     * boot-discovered singleton, so the uploaded plugin's migrations are silently
     * skipped at install time. We therefore refresh() the manager (so it
     * rediscovers the freshly-installed dir), then run the plugin migrations
     * explicitly via PluginMigrator, then bootProviders() to execute the plugin's
     * register() (routes) — this proves the plugin code itself is correct.
     */
    function ocInstallSignedAndBoot(TenantContext $ctx): void
    {
        $priv = getenv('OC_PRIV');
        $pub = getenv('OC_PUB');

        config()->set('plugins.registry_pubkey', $pub);
        config()->set('plugins.require_signature', true);

        // Each install extracts the plugin to storage/app/plugins/<slug> — a
        // NON-transactional on-disk write that survives the test's DB rollback.
        // Remove any leftover dir and force a rescan so every test installs clean.
        File::deleteDirectory(storage_path('app/plugins/vb-oem-cert'));
        app(PluginManager::class)->refresh();

        $zip = ocZip();
        $sig = ArtifactSigning::signBytes((string) file_get_contents($zip), (string) $priv);

        try {
            app(PluginInstaller::class)->installFromZip($zip, $ctx, $sig, null);
        } finally {
            @unlink($zip);
        }

        $mgr = app(PluginManager::class);
        $mgr->refresh();
        app(PluginMigrator::class)->migrate('vb-oem-cert');
        $mgr->bootProviders();
    }
}

if (! function_exists('ocInstallForTest')) {
    /**
     * Install + boot the signed plugin for PLUGIN_TEST_TENANT (routes/tables/manifest
     * live) using a throwaway owner context, WITHOUT pinning the acting user — for
     * HTTP feature tests that then create their own role-specific users and actingAs
     * them (the request re-resolves the tenant context per call). Returns the installer.
     */
    function ocInstallForTest(): User
    {
        $installer = pluginTestUser('rooftop_owner');
        $ctx = ocBindTenant($installer->id);
        ocInstallSignedAndBoot($ctx);

        return $installer;
    }
}

if (! function_exists('ocFeatureUser')) {
    /**
     * Feature-test setup: create a user with the given role in PLUGIN_TEST_TENANT,
     * bind its context, and install+boot the signed plugin so its routes/tables are
     * live. Returns the user for actingAs().
     *
     * @param  list<string>  $overrides  membership permission overrides
     */
    function ocFeatureUser(string $role = 'rooftop_owner', array $overrides = []): User
    {
        $user = pluginTestUser($role, $overrides);
        $ctx = ocBindTenant($user->id);
        ocInstallSignedAndBoot($ctx);

        return $user;
    }
}
