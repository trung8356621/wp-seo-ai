<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__.'/class-integration.php';
require_once __DIR__.'/class-scopes.php';
require_once __DIR__.'/class-resource-registry.php';
require_once __DIR__.'/class-connection-store.php';
require_once __DIR__.'/class-audit-log.php';
require_once __DIR__.'/class-client-ip.php';
require_once __DIR__.'/class-rate-limiter.php';
require_once __DIR__.'/class-gateway.php';
require_once __DIR__.'/class-admin.php';

\OmiSeoAiBridge\AiIntegration\Integration::boot();
