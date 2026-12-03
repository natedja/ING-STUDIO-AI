<?php
declare(strict_types=1);
// Endpoint platform instagram. Logika bersama ada di app/libraries/social/endpoint.php (social_platform_endpoint).
require __DIR__ . '/../../../app/bootstrap.php';
require APP_DIR . '/social_lib.php';
social_platform_endpoint('instagram');
