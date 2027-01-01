<?php
declare(strict_types=1);
// Developer fast path (paid signup). See lib/DwFastPath.php.
require_once '/var/www/html/lib/DwFastPath.php';
DwFastPath::route('start');
