<?php
declare(strict_types=1);
// OAuth: who an api token belongs to (no brand code) (paid-fast-path). See lib/DwOAuth.php.
require_once '/var/www/html/lib/DwOAuth.php';
DwOAuth::whoamiRoute();
