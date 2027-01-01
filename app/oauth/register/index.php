<?php
declare(strict_types=1);
// OAuth: RFC 7591 dynamic client registration (paid-fast-path). See lib/DwOAuth.php.
require_once '/var/www/html/lib/DwOAuth.php';
DwOAuth::registerRoute();
