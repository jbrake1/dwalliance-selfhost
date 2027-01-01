<?php
declare(strict_types=1);
// OAuth: RFC 8414 authorization server metadata (paid-fast-path). See lib/DwOAuth.php.
require_once '/var/www/html/lib/DwOAuth.php';
DwOAuth::metadataRoute();
