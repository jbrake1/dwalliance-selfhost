<?php
declare(strict_types=1);

/**
 * Folder address without a trailing slash (refs #113).
 *
 * On a customer domain "/docs" serves nothing, while "/docs/" serves the brand's PUBLIC docs/index.html.
 * 404.php calls locationFor() when no file matched (after Link Tree), and 301s to the slash version
 * when such a folder index exists. Pure lookup, no writes. Returns null for "not a folder".
 */
final class DwFolderSlash
{
    /**
     * @param string[] $parts      decoded request path segments (as seen by the visitor)
     * @param string[] $fileParts  the same segments with any multi-domain site prefix, i.e. the real file path
     */
    public static function locationFor(PDO $db, string $brandCode, array $parts, array $fileParts, string $path, string $method, string $uri): ?string
    {
        if (!in_array($method, ['GET', 'HEAD'], true) || $parts === [] || $fileParts === []) {
            return null;
        }
        if ($path === '' || substr($path, -1) === '/') {
            return null;
        }
        $folder = implode('/', $fileParts);
        $q = $db->prepare("SELECT 1 FROM files WHERE brand = ? AND file_name = 'index.html' AND TRIM(BOTH '/' FROM COALESCE(file_path, '')) = ? AND public_private = 'PUBLIC' LIMIT 1");
        $q->execute([$brandCode, $folder]);
        if (!$q->fetchColumn()) {
            return null;
        }
        // Rebuild from decoded segments so the target always starts with exactly one "/" (no "//host" open redirect).
        $loc = '/' . implode('/', array_map('rawurlencode', $parts)) . '/';
        $qs = '';
        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $qs = preg_replace('/[\x00-\x20\x7f]/', '', substr($uri, $pos + 1)) ?? '';
        }
        return $qs !== '' ? $loc . '?' . $qs : $loc;
    }
}
