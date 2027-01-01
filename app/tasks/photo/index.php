<?php
declare(strict_types=1);
// /tasks/photo (refs #100): read a whiteboard / notebook photo that is already saved in /files and propose tasks.
// Writes nothing: the review screen (or an AI) edits the proposals and saves them with /tasks create {tasks: [...]}.
// read  -> proposals (+ the default team's members pre-selected as suggested assignees)
// image -> the photo bytes (base64) for a task's source photo, for anyone with TASK READ on the brand
require_once '/var/www/html/lib/DwTasks.php';
require_once '/var/www/html/lib/DwTaskReader.php';

[$sent, $action, $session, $me, $brand, $db] = DwTasks::start('/tasks/photo', 'TASK',
    ['read' => 'READ', 'image' => 'READ'],
    [
        'action' => 'required: read or image',
        'session' => 'required',
        'file_id' => 'read: required, the /files id of the photo (upload it with /files create first so it is saved before reading). image: the photo id, or send task_id',
        'task_id' => 'image: optional, returns that task\'s source photo',
        'text' => 'read: optional text already read from the photo (on-device OCR such as Apple Vision, or an AI that read it). Without text the server vision reader is used if it is configured',
        'split_locations' => 'read: optional, default true = one task per location ("stair replace 3, 6, 9" -> 3 tasks); false = one task listing all locations',
        'reader' => 'read: optional auto (default: your text if sent, else the server CLI reader, else the vision API), text, cli or vision_api',
        'auto_assign' => 'read: optional, default true = suggest the default team\'s members as assignees (shown pre-selected on the review screen; the user can clear them)',
    ],
    [
        'read' => 'TASK READ. file_id (+ text or the server reader). Returns reader, text, proposed [{description, location, locations, source_line, source_line_no, item_number}], ignored, suggested_assignees [{person_id, team_id, name, team_name}]. Writes nothing.',
        'image' => 'TASK READ. task_id or file_id of a task photo → file_name, file_type, file_data (base64).',
    ],
    []
);

const MIME = ['JPG' => 'image/jpeg', 'PNG' => 'image/png', 'GIF' => 'image/gif', 'WEBP' => 'image/webp', 'PDF' => 'application/pdf'];

if ($action === 'image') {
    $taskId = DwTasks::id($sent, 'task_id');
    $fileId = DwTasks::id($sent, 'file_id');
    if ($taskId !== null) {
        $fileId = DwTasks::needTask($db, $sent, $brand, $taskId)['source_file_id'];
        if ($fileId === null) {
            DwTasks::fail($sent, 'this task has no source photo', 404, 'no_photo');
        }
    } elseif ($fileId === null) {
        DwTasks::fail($sent, 'send task_id or file_id', 400, 'task_id_required');
    } else {
        $q = $db->prepare('SELECT 1 FROM tasks WHERE source_file_id = ? AND brand = ? LIMIT 1');
        $q->execute([$fileId, $brand]);
        if (!$q->fetchColumn()) {
            DwTasks::fail($sent, 'no task on this brand uses that photo (use /files read for other files)', 404, 'no_photo');
        }
    }
    $q = $db->prepare('SELECT id, file_name, file_type, created, file_data FROM files WHERE id = ? AND brand = ?');
    $q->execute([$fileId, $brand]);
    $f = $q->fetch(PDO::FETCH_ASSOC);
    if (!$f) {
        DwTasks::fail($sent, 'photo not found', 404, 'file_not_found');
    }
    $f['file_data'] = base64_encode((string)$f['file_data']);
    DwTasks::ok(['photo' => $f]);
}

// read
$fileId = DwTasks::id($sent, 'file_id', true);
$file = DwTasks::fileOnBrand($db, $brand, $fileId);
if ($file === null) {
    DwTasks::fail($sent, 'file not found on this brand: upload the photo with /files create first', 404, 'file_not_found');
}
$split = DwTasks::boolField($sent, 'split_locations', DwTaskReader::SPLIT_LOCATIONS_DEFAULT);
$auto = DwTasks::boolField($sent, 'auto_assign', true);
$text = DwTasks::text($sent, 'text', 20000);
$reader = 'client_text';
$want = strtolower(trim((string)($sent['reader'] ?? 'auto')));
if (!in_array($want, ['auto', 'text', 'cli', 'vision_api'], true)) {
    DwTasks::fail($sent, 'reader must be auto, text, cli or vision_api', 400, 'bad_reader');
}
$parsed = null;
$readerNote = null;
if ($text === null || $want === 'cli' || $want === 'vision_api') {
    if (!isset(MIME[$file['file_type']]) || $file['file_type'] === 'PDF') {
        DwTasks::fail($sent, 'the photo must be JPG, PNG, GIF or WEBP', 400, 'not_an_image');
    }
    $useCli = DwTaskReader::cliConfigured() && $want !== 'vision_api';
    $useVision = !$useCli && DwTaskReader::visionConfigured() && $want !== 'cli';
    if (!$useCli && !$useVision) {
        DwTasks::fail($sent, 'no server photo reader is configured: read the text on the device (e.g. Apple Vision) and send it as text. The photo is saved.', 503, 'reader_unavailable', ['file_id' => $fileId]);
    }
    $q = $db->prepare('SELECT file_data FROM files WHERE id = ? AND brand = ?');
    $q->execute([$fileId, $brand]);
    $bytes = (string)$q->fetchColumn();
    try {
        if ($useCli) {
            $run = DwTaskReader::cliRun($bytes, strtolower($file['file_type']) === 'jpg' ? 'jpg' : strtolower($file['file_type']));
            if ($run['exit'] !== 0 || trim($run['stdout']) === '') {
                throw new RuntimeException('reader command exited ' . $run['exit']);
            }
            $reader = 'cli';
            $parsed = DwTaskReader::fromJsonLines($run['stdout'], (bool)$split);
            if ($parsed === null) {
                $readerNote = 'reader output was not valid JSON lines; used the line rules on its text';
                $text = mb_substr($run['stdout'], 0, 20000);
            } else {
                $readerNote = 'reader returned JSON lines';
                $text = $text ?? '';
            }
        } else {
            $text = DwTaskReader::visionText($bytes, MIME[$file['file_type']]);
            $reader = 'vision_api';
        }
    } catch (Throwable $e) {
        error_log('tasks/photo reader failed: ' . get_class($e));
        DwTasks::fail($sent, 'the photo reader failed; the photo is saved, try again or send text', 502, 'reader_failed', ['file_id' => $fileId]);
    }
}
$parsed = $parsed ?? DwTaskReader::parse($text, (bool)$split);

$suggested = [];
$defaultTeam = null;
if ($auto) {
    $q = $db->prepare('SELECT id, name FROM teams WHERE brand = ? AND is_default = 1 LIMIT 1');
    $q->execute([$brand]);
    if ($t = $q->fetch(PDO::FETCH_ASSOC)) {
        $defaultTeam = ['team_id' => $t['id'], 'name' => $t['name']];
        $m = $db->prepare('SELECT person_id FROM team_members WHERE team_id = ? AND brand = ? ORDER BY created, id');
        $m->execute([$t['id'], $brand]);
        $pids = $m->fetchAll(PDO::FETCH_COLUMN);
        $names = DwTasks::names($db, $brand, $pids);
        foreach ($pids as $pid) {
            $suggested[] = ['person_id' => $pid, 'team_id' => $t['id'], 'name' => $names[$pid] ?? null, 'team_name' => $t['name']];
        }
    }
}
DwTasks::ok([
    'file_id' => $fileId,
    'reader' => $reader,
    'reader_note' => $readerNote,
    'readers_available' => ['text' => true, 'cli' => DwTaskReader::cliConfigured(), 'vision_api' => DwTaskReader::visionConfigured()],
    'split_locations' => (bool)$split,
    'text' => $text,
    'items' => $parsed['items'],
    'proposed' => array_map(fn($p) => $p + ['source_file_id' => $fileId], $parsed['proposed']),
    'ignored' => $parsed['ignored'],
    'default_team' => $defaultTeam,
    'suggested_assignees' => $suggested,
    'next' => 'Show the photo beside proposed (edit, merge, delete), then POST /tasks/ {action: create, tasks: [...each with source_file_id, source_line, source_line_no, assign: suggested_assignees the user kept]}',
]);
