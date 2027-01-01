<?php
declare(strict_types=1);
require_once __DIR__ . '/DwBrand.php';

$files = [
    '/openapi/account_setup.json' => ['openapi/account_setup.json', 'application/json'],
    '/openapi/address.json' => ['openapi/address.json', 'application/json'],
    '/openapi/affiliate.json' => ['openapi/affiliate.json', 'application/json'],
    '/openapi/crm.json' => ['openapi/crm.json', 'application/json'],
    '/openapi/crm_details.json' => ['openapi/crm_details.json', 'application/json'],
    '/openapi/customer_session.json' => ['openapi/customer_session.json', 'application/json'],
    '/openapi/dns.json' => ['openapi/dns.json', 'application/json'],
    '/openapi/domain.json' => ['openapi/domain.json', 'application/json'],
    '/openapi/email.json' => ['openapi/email.json', 'application/json'],
    '/openapi/email_relay.json' => ['openapi/email_relay.json', 'application/json'],
    '/openapi/employees.json' => ['openapi/employees.json', 'application/json'],
    '/openapi/end_user_account_setup.json' => ['openapi/end_user_account_setup.json', 'application/json'],
    '/openapi/files.json' => ['openapi/files.json', 'application/json'],
    '/openapi/index.json' => ['openapi/index.json', 'application/json'],
    '/openapi/link_tree.json' => ['openapi/link_tree.json', 'application/json'],
    '/openapi/newsletter.json' => ['openapi/newsletter.json', 'application/json'],
    '/openapi/note_files.json' => ['openapi/note_files.json', 'application/json'],
    '/openapi/notes.json' => ['openapi/notes.json', 'application/json'],
    '/openapi/permissions.json' => ['openapi/permissions.json', 'application/json'],
    '/openapi/relation.json' => ['openapi/relation.json', 'application/json'],
    '/openapi/session.json' => ['openapi/session.json', 'application/json'],
    '/openapi/store.json' => ['openapi/store.json', 'application/json'],
    '/openapi/tasks.json' => ['openapi/tasks.json', 'application/json'],
    '/openapi/teams.json' => ['openapi/teams.json', 'application/json'],
    '/js/dw/dw.js' => ['js/dw/dw.js', 'text/javascript'],
    '/js/dw/dw-tasks.js' => ['js/dw/dw-tasks.js', 'text/javascript'],
];
$path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
$f = $files[$path] ?? null;
$file = $f !== null ? dirname(__DIR__) . '/' . $f[0] : '';
if ($f === null || !is_file($file)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "not found\n";
    exit;
}
header('Content-Type: ' . $f[1] . '; charset=utf-8');
header('Cache-Control: public, max-age=300');
header('X-Content-Type-Options: nosniff');
echo DwBrand::t((string)file_get_contents($file));
