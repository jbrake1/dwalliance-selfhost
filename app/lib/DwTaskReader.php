<?php
declare(strict_types=1);
// Photo -> proposed tasks for /tasks/photo (refs #100).
// Two steps, kept apart so the reader is pluggable:
//   1. lines():  get the text of the photo. Readers, in order:
//        - "client_text": the caller sends the text it already read (e.g. Apple Vision OCR on the phone/Mac, or an
//          AI agent that read the photo itself). Always available.
//        - "cli": a command-line AI run non-interactively (claude -p, grok -p, gemini -p ...), only if
//          DW_TASK_READER_CMD is set in the container env (see cliConfigured()). It gets the photo as a temp file
//          outside the web root and a strict prompt asking for JSON lines of tasks; valid JSON is used as is,
//          anything else is fed to the line rules below as text.
//        - "vision_api": an OpenAI-compatible chat/completions vision endpoint, only if DW_TASK_READER_URL,
//          DW_TASK_READER_MODEL and DW_TASK_READER_KEY are set in the container env. Nothing is configured by default.
//   2. parse():  deterministic rules that turn the text into tasks, the same whichever reader ran:
//        - a line that starts with a number ("1.", "2)", "3 -", "4:") starts a numbered item; following lines
//          without a number continue it; lines before the first numbered item are returned as ignored
//        - trailing numbers are locations ("stair replace 3, 6, 9" -> locations 3, 6, 9)
//        - a number run into a word ("13garbage") ends the locations and starts a new task ("garbage ...")
//        - split_locations (default true, still an open question for the operator): one task per location; false gives one
//          task with all its locations in location ("3, 6, 9")
final class DwTaskReader
{
    public const SPLIT_LOCATIONS_DEFAULT = true;

    public static function visionConfigured(): bool
    {
        foreach (['DW_TASK_READER_URL', 'DW_TASK_READER_MODEL', 'DW_TASK_READER_KEY'] as $k) {
            $v = getenv($k);
            if (!is_string($v) || $v === '') {
                return false;
            }
        }
        return true;
    }

    /** Ask the configured vision API to transcribe the photo. Returns text or throws. Never logs the key. */
    public static function visionText(string $bytes, string $mime): string
    {
        $url = (string)getenv('DW_TASK_READER_URL');
        if (!preg_match('#^https://#', $url)) {
            throw new RuntimeException('DW_TASK_READER_URL must be https');
        }
        $payload = [
            'model' => (string)getenv('DW_TASK_READER_MODEL'),
            'temperature' => 0,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'text', 'text' => 'Transcribe the handwritten or written text in this photo of a whiteboard or notebook exactly as written, one line per written line, keeping numbers and punctuation. Output only the text, no commentary.'],
                    ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . base64_encode($bytes)]],
                ],
            ]],
        ];
        $ctx = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer " . getenv('DW_TASK_READER_KEY') . "\r\n",
            'content' => json_encode($payload),
            'timeout' => 60,
            'ignore_errors' => true,
        ]]);
        $raw = @file_get_contents($url, false, $ctx);
        $js = is_string($raw) ? json_decode($raw, true) : null;
        $text = $js['choices'][0]['message']['content'] ?? null;
        if (!is_string($text) || trim($text) === '') {
            throw new RuntimeException('vision reader returned no text');
        }
        return $text;
    }

    // ------------------------------------------------------------------ CLI reader (claude -p / grok -p / gemini -p)
    // DW_TASK_READER_CMD      absolute path of the CLI executable, e.g. /usr/local/bin/claude (required to enable)
    // DW_TASK_READER_ARGS     JSON array of arguments; {prompt} and {image} are replaced. Default ["-p","{prompt}"].
    //                         The prompt already names the image path, so "-p {prompt}" works for CLIs that read files.
    // DW_TASK_READER_TIMEOUT  seconds, 5..300, default 90
    // DW_TASK_READER_TMP      directory for the temp photo, default the system temp dir (never under the web root)
    // DW_TASK_READER_HOME     optional HOME for the CLI (where its sign-in lives), e.g. /var/lib/app/ai-cli
    // The CLI runs with proc_open and an argument array (no shell), without any DW_* variable in its environment
    // (so it never sees the DB password), and its output is never logged.
    public const CLI_PROMPT = 'You are reading a photo of a maintenance to-do list (whiteboard or notebook). The image file is: {image}' . "\n"
        . 'Rules: a line that starts with a number is a to-do item; trailing numbers are locations (for example "stair replace 3, 6, 9" has locations 3, 6, 9); '
        . 'a number run into a word (like "13garbage") ends the locations and starts a new task ("garbage ..."); lines before the first numbered line are headers. '
        . 'Output ONLY JSON lines, one JSON object per task, nothing else, no code fences, no commentary: '
        . '{"item": <the number written in front>, "description": "<task text without the locations>", "locations": ["3","6","9"], "source_line": "<the line exactly as written>"}';

    public static function cliConfigured(): bool
    {
        $cmd = getenv('DW_TASK_READER_CMD');
        return is_string($cmd) && $cmd !== '' && $cmd[0] === '/' && is_file($cmd) && is_executable($cmd);
    }

    /** @return list<string> argv (first = command) */
    public static function cliArgv(string $imagePath): array
    {
        $cmd = (string)getenv('DW_TASK_READER_CMD');
        $raw = getenv('DW_TASK_READER_ARGS');
        $args = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : ['-p', '{prompt}'];
        if (!is_array($args) || array_filter($args, fn($a) => !is_string($a)) !== []) {
            throw new RuntimeException('DW_TASK_READER_ARGS must be a JSON array of strings');
        }
        $prompt = str_replace('{image}', $imagePath, self::CLI_PROMPT);
        $out = [$cmd];
        foreach ($args as $a) {
            $out[] = str_replace(['{prompt}', '{image}'], [$prompt, $imagePath], $a);
        }
        return $out;
    }

    /** Environment for the child: everything except DW_* (DB password etc.), plus HOME if configured. */
    private static function cliEnv(): array
    {
        $env = [];
        foreach (getenv() as $k => $v) {
            if (is_string($k) && !str_starts_with($k, 'DW_') && is_string($v)) {
                $env[$k] = $v;
            }
        }
        $home = getenv('DW_TASK_READER_HOME');
        if (is_string($home) && $home !== '') {
            $env['HOME'] = $home;
        }
        $env['PATH'] = $env['PATH'] ?? '/usr/local/bin:/usr/bin:/bin';
        return $env;
    }

    /**
     * Run the CLI on the photo bytes. Returns ['stdout' => string, 'exit' => int, 'seconds' => float].
     * Throws on timeout or start failure. The temp file is always removed.
     */
    public static function cliRun(string $bytes, string $ext): array
    {
        $tmpDir = getenv('DW_TASK_READER_TMP');
        $tmpDir = is_string($tmpDir) && $tmpDir !== '' ? $tmpDir : sys_get_temp_dir();
        $real = realpath($tmpDir);
        if ($real === false || str_starts_with($real, '/var/www/') || str_starts_with($real, '/srv/app/html')) {
            throw new RuntimeException('reader temp dir must exist and be outside the web root');
        }
        $base = tempnam($real, 'dwtask');
        if ($base === false) {
            throw new RuntimeException('could not make a temp file');
        }
        $img = $base . '.' . preg_replace('/[^a-z]/', '', strtolower($ext));
        $timeout = (int)(getenv('DW_TASK_READER_TIMEOUT') ?: 90);
        $timeout = max(5, min(300, $timeout));
        $t0 = microtime(true);
        try {
            if (!rename($base, $img) || file_put_contents($img, $bytes) === false) {
                throw new RuntimeException('could not write the temp photo');
            }
            chmod($img, 0600);
            $pipes = [];
            $proc = proc_open(self::cliArgv($img), [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $real, self::cliEnv());
            if (!is_resource($proc)) {
                throw new RuntimeException('could not start the reader command');
            }
            fclose($pipes[0]);
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);
            $out = '';
            $limit = 1024 * 1024;
            while (true) {
                $left = $timeout - (microtime(true) - $t0);
                if ($left <= 0) {
                    proc_terminate($proc, 15);
                    usleep(200000);
                    proc_terminate($proc, 9);
                    fclose($pipes[1]);
                    fclose($pipes[2]);
                    proc_close($proc);
                    throw new RuntimeException('reader command timed out after ' . $timeout . 's');
                }
                $r = [$pipes[1], $pipes[2]];
                $w = $e = null;
                if (@stream_select($r, $w, $e, 0, (int)min(500000, $left * 1000000)) === false) {
                    break;
                }
                foreach ($r as $stream) {
                    $chunk = fread($stream, 65536);
                    if ($stream === $pipes[1] && is_string($chunk) && strlen($out) < $limit) {
                        $out .= $chunk;
                    }
                }
                if (feof($pipes[1]) && feof($pipes[2])) {
                    break;
                }
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            return ['stdout' => $out, 'exit' => $exit, 'seconds' => round(microtime(true) - $t0, 2)];
        } finally {
            @unlink($img);
            @unlink($base);
        }
    }

    /**
     * Turn CLI output into proposals. Valid JSON lines (or one JSON array) of {description, locations, item,
     * source_line} → used directly (validated). Anything else → null, so the caller runs parse() on the text.
     */
    public static function fromJsonLines(string $out, bool $splitLocations = self::SPLIT_LOCATIONS_DEFAULT): ?array
    {
        $txt = trim(preg_replace('/^```[a-z]*\s*|\s*```$/m', '', trim($out)) ?? '');
        if ($txt === '') {
            return null;
        }
        $rows = null;
        if ($txt[0] === '[') {
            $rows = json_decode($txt, true);
        } else {
            $rows = [];
            foreach (preg_split('/\R/u', $txt) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $j = json_decode($line, true);
                if (!is_array($j)) {
                    return null;
                }
                $rows[] = $j;
            }
        }
        if (!is_array($rows) || $rows === [] || count($rows) > 200) {
            return null;
        }
        $proposed = [];
        $n = 0;
        foreach ($rows as $r) {
            if (!is_array($r) || !isset($r['description']) || !is_string($r['description'])) {
                return null;
            }
            $desc = trim($r['description']);
            if ($desc === '' || mb_strlen($desc) > 65000) {
                return null;
            }
            $locs = [];
            foreach ((array)($r['locations'] ?? []) as $l) {
                if (!is_string($l) && !is_int($l)) {
                    return null;
                }
                $l = trim((string)$l);
                if ($l !== '' && mb_strlen($l) <= 100) {
                    $locs[] = $l;
                }
            }
            $item = isset($r['item']) && is_numeric($r['item']) ? (int)$r['item'] : null;
            $src = isset($r['source_line']) && is_string($r['source_line']) ? mb_substr(trim($r['source_line']), 0, 500) : null;
            $n++;
            $base = ['description' => $desc, 'source_line' => $src, 'source_line_no' => null, 'item_number' => $item, 'locations' => $locs];
            if ($splitLocations && count($locs) > 1) {
                foreach ($locs as $loc) {
                    $proposed[] = ['location' => $loc] + $base;
                }
            } else {
                $proposed[] = ['location' => $locs === [] ? null : implode(', ', $locs)] + $base;
            }
        }
        $nums = array_filter(array_map(fn($r) => isset($r['item']) && is_numeric($r['item']) ? (int)$r['item'] : null, $rows), fn($v) => $v !== null);
        $items = $nums === [] ? $n : count(array_unique($nums));
        return ['proposed' => $proposed, 'ignored' => [], 'items' => $items];
    }

    /** @return array{proposed: list<array>, ignored: list<string>, items: int} */
    public static function parse(string $text, bool $splitLocations = self::SPLIT_LOCATIONS_DEFAULT): array
    {
        $items = [];
        $ignored = [];
        $cur = null;
        foreach (preg_split('/\R/u', $text) ?: [] as $i => $raw) {
            $line = trim(preg_replace('/\s+/u', ' ', (string)$raw) ?? '');
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\(?(\d{1,3})\s*[.):\-]\s*(.+)$/u', $line, $m) || preg_match('/^(\d{1,3})\s+([A-Za-z].*)$/u', $line, $m)) {
                if ($cur !== null) {
                    $items[] = $cur;
                }
                $cur = ['number' => (int)$m[1], 'text' => trim($m[2]), 'source_line' => $line, 'source_line_no' => $i + 1];
                continue;
            }
            if ($cur !== null) {
                $cur['text'] .= ' ' . $line;
                $cur['source_line'] .= ' / ' . $line;
                continue;
            }
            $ignored[] = $line;
        }
        if ($cur !== null) {
            $items[] = $cur;
        }

        $proposed = [];
        foreach ($items as $item) {
            // "…1, 9, 13garbage can…" -> "…1, 9, 13" | "garbage can…" (3+ letters, so 3rd/4th/2x4 stay put)
            $segments = preg_split('/(?<=\d)(?=[A-Za-z]{3,})/u', $item['text']) ?: [$item['text']];
            foreach ($segments as $seg) {
                [$desc, $locs] = self::splitTrailingLocations(trim($seg));
                if ($desc === '') {
                    continue;
                }
                $base = ['description' => $desc, 'source_line' => mb_substr($item['source_line'], 0, 500), 'source_line_no' => $item['source_line_no'], 'item_number' => $item['number'], 'locations' => $locs];
                if ($splitLocations && count($locs) > 1) {
                    foreach ($locs as $loc) {
                        $proposed[] = ['location' => $loc] + $base;
                    }
                } else {
                    $proposed[] = ['location' => $locs === [] ? null : implode(', ', $locs)] + $base;
                }
            }
        }
        return ['proposed' => $proposed, 'ignored' => $ignored, 'items' => count($items)];
    }

    /** "stair replace 3, 6, 9" -> ["stair replace", ["3","6","9"]]. Locations may carry one letter (12A). */
    public static function splitTrailingLocations(string $seg): array
    {
        $num = '\d{1,5}[A-Za-z]?';
        if (preg_match('/^(.*?)[\s,:#\-]*(' . $num . '(?:\s*(?:,|&|\band\b|\s)\s*' . $num . ')*)\s*[.,;]*$/u', $seg, $m) && trim($m[1]) !== '') {
            $locs = preg_split('/\s*(?:,|&|\band\b|\s)\s*/u', trim($m[2]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            return [rtrim(trim($m[1]), ' ,;:-'), array_values($locs)];
        }
        return [rtrim($seg, ' ,;:-.'), []];
    }
}
