<?php
declare(strict_types=1);
// Staged preview for /files (2026-11-23). A files row can hold unpublished bytes in staging_data next to the live
// file_data. People signed in with FILE access on the brand see staging_data at the page's own URL; everyone else keeps
// getting file_data. Staged bytes live 10 minutes from staging_created, then are cleared. publish_staging copies them
// into file_data. While a row is staged nothing for that file is written to disk (no html-cache entry, no try_files
// copy), so no visitor can leave a stale or preview copy behind.
//   files.staging_data     LONGBLOB NULL   the staged bytes
//   files.staging_created  DATETIME NULL   when they were staged (DB clock); expiry is DB-side NOW() - 10 MINUTE
//   files.staging_new      TINYINT(1)      1 = placeholder row made by create+staging for a new path. file_data is
//                                          empty; the public gets 404; the row is deleted when its staging expires.
require_once '/var/www/html/lib/Dw.php';

final class DwStaging
{
    public const TTL_MINUTES = 10;
    // Live-staged test, for use inside SQL on the files table.
    public const LIVE_SQL = '(staging_data IS NOT NULL AND staging_created IS NOT NULL AND staging_created > NOW() - INTERVAL 10 MINUTE)';
    private const STAMP = '/var/lib/app/data/staging-purge.stamp';
    private const PURGE_EVERY = 30; // seconds between purges triggered from 404.php on one node

    /** True for staging: true / 1 / "1" / "true" / "yes", or target: "staging". */
    public static function wanted(array $sent): bool
    {
        if (isset($sent['target']) && is_string($sent['target']) && strtolower(trim($sent['target'])) === 'staging') {
            return true;
        }
        if (!array_key_exists('staging', $sent)) {
            return false;
        }
        $v = $sent['staging'];
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v)) {
            return $v === 1;
        }
        return is_string($v) && in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on', 'staging'], true);
    }

    /**
     * Clear expired staging. Placeholder rows (staging_new = 1) are deleted; real rows only lose staging_data.
     * Idempotent and cheap (index on staging_created). Returns [deleted placeholders, cleared rows].
     */
    public static function purgeExpired(PDO $db): array
    {
        $cut = 'staging_created IS NOT NULL AND staging_created <= NOW() - INTERVAL ' . self::TTL_MINUTES . ' MINUTE';
        $d = $db->exec('DELETE FROM files WHERE staging_new = 1 AND ' . $cut);
        $c = $db->exec('UPDATE files SET staging_data = NULL, staging_created = NULL WHERE ' . $cut);
        return [(int)$d, (int)$c];
    }

    /** purgeExpired at most every PURGE_EVERY seconds on this node (stat of a stamp file). Never throws. */
    public static function maybePurge(PDO $db): void
    {
        try {
            $mt = @filemtime(self::STAMP);
            if (is_int($mt) && time() - $mt < self::PURGE_EVERY) {
                return;
            }
            if (!@touch(self::STAMP) && random_int(1, 20) !== 1) {
                return;
            }
            self::purgeExpired($db);
        } catch (Throwable $e) {
            error_log('DwStaging::maybePurge: ' . get_class($e));
        }
    }

    /**
     * Session of the viewer for a preview: cookie "session" (API session id), or on a customer domain the
     * __Host-dw_s sign-in cookie. Valid only on this brand, with FILE READ/READ_PRIVATE/CREATE/UPDATE or SUPER_ADMIN.
     */
    public static function viewerCanPreview(string $brand, string $host): bool
    {
        try {
            $s = Dw::session([]);
            if ($s === null && $host !== '') {
                require_once '/var/www/html/lib/DwDomain.php';
                if (!DwDomain::isAppHost($host)) {
                    require_once '/var/www/html/lib/DwEdit.php';
                    $s = DwEdit::siteSession($host);
                }
            }
            if ($s === null || !hash_equals((string)$s['brand'], $brand)) {
                return false;
            }
            return Dw::allows($s, 'FILE', ['READ', 'READ_PRIVATE', 'CREATE', 'UPDATE']);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Rows staged right now (metadata only). */
    public static function liveStaged(PDO $db): array
    {
        $q = $db->query('SELECT id, brand, file_name, file_path, file_type FROM files WHERE staging_created IS NOT NULL AND ' . self::LIVE_SQL . ' LIMIT 500');
        $r = $q ? $q->fetchAll(PDO::FETCH_ASSOC) : [];
        return is_array($r) ? $r : [];
    }

    /** Remove this node's disk copies of one file: host-keyed html/media cache and the try_files copy. */
    public static function clearNodeCopies(PDO $db, array $row): int
    {
        require_once '/var/www/html/lib/DwHtmlCache.php';
        $brand = (string)($row['brand'] ?? '');
        $name = (string)($row['file_name'] ?? '');
        if ($brand === '' || $name === '') {
            return 0;
        }
        $path = trim((string)($row['file_path'] ?? ''), '/');
        $rel = $path !== '' ? $path . '/' . $name : $name;
        $n = 0;
        try {
            $n = DwHtmlCache::purgeFile($brand, (string)($row['id'] ?? ''), $db, $rel);
        } catch (Throwable $e) {
        }
        $legacy = DwHtmlCache::WEB_ROOT . '/' . $brand . '/' . $rel;
        $had = is_file($legacy);
        DwHtmlCache::unlinkLegacy($brand, $path, $name);
        if ($had && !is_file($legacy)) {
            $n++;
        }
        return $n;
    }
}
