<?php

declare(strict_types=1);

/**
 * The installed plugin registers its per-tenant daily expiry sweep with the core
 * scheduler. The schedule command name is `plugin:{slug}:{taskKey}` — for the
 * extracted plugin the slug is `vb-oem-cert`, so the registered name is
 * `plugin:vb-oem-cert:expiry-check` (Gotcha #3: the slug prefix moves to vb-*,
 * while the ServiceProvider's scheduledTasks() key stays `expiry-check`).
 */

require_once __DIR__.'/oc_bootstrap.php';

beforeEach(function () {
    ocInstallForTest();
});

it('registers the expiry-check cron under the vb-oem-cert slug in the schedule', function () {
    $this->artisan('schedule:list')
        ->expectsOutputToContain('plugin:vb-oem-cert:expiry-check')
        ->assertSuccessful();
});
