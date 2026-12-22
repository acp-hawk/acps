<?php
require_once __DIR__ . '/config/env.php';
require_once __DIR__ . '/config/api/google_cloud_service.php';

// Legacy mailer entrypoint. Gmail sending and test transport are handled by
// google_cloud_service.php and google_admin_api.php.
if (PHP_SAPI === 'cli') {
    echo "ACPS mailer compatibility entrypoint. Configure transport in the Admin Cloud & Email Setup panel.\n";
    exit(0);
}
http_response_code(204);
