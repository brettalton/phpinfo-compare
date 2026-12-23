<?php
declare(strict_types=1);

// Distributed under the GNU GPL. See LICENSE.
// Keep snapshots outside any web root. This is a command-line program.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const USAGE = <<<'HELP'
Usage: php compare.php [--format=text|json|html] [--all] [--https] BEFORE AFTER

Compare two phpinfo() HTML files or php -i text snapshots.
Use - for one input from stdin. Use --https to allow HTTPS URLs.
Only differences are shown unless --all is set. Treat reports as private.
Exit status: 0 equal, 1 different, 2 input or usage error.
HELP;
const MAX_BYTES = 8 * 1024 * 1024;

function readSnapshot(string $source, bool $https): string
{
    if ($source === '-') {
        $stream = STDIN;
    } elseif (str_contains($source, '://')) {
        if (!$https || !str_starts_with($source, 'https://')
            || !filter_var($source, FILTER_VALIDATE_URL) || parse_url($source, PHP_URL_USER) !== null) {
            throw new RuntimeException('Use a local file, stdin or --https with a credential-free HTTPS URL.');
        }
        $context = stream_context_create([
            'http' => ['timeout' => 10, 'follow_location' => 0, 'header' => "Connection: close\r\n"],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $stream = @fopen($source, 'rb', false, $context);
        if ($stream && !preg_match('~^HTTP/\S+ 200\b~', stream_get_meta_data($stream)['wrapper_data'][0] ?? '')) {
            fclose($stream);
            throw new RuntimeException('Expected HTTP 200. Redirects are disabled.');
        }
    } else {
        $stream = is_file($source) ? @fopen($source, 'rb') : false;
    }
    if (!$stream) {
        throw new RuntimeException('Cannot open snapshot. Check the file or HTTPS connection.');
    }
    $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
    $data = @stream_get_contents($stream, MAX_BYTES + 1);
    $complete = feof($stream) && !(stream_get_meta_data($stream)['timed_out'] ?? false);
    if ($stream !== STDIN) {
        fclose($stream);
    }
    foreach ($headers as $header) {
        if (preg_match('/^Content-Length:\s*(\d+)/i', $header, $match) && (int)$match[1] !== strlen((string)$data)) {
            $complete = false;
        }
    }
    if ($data === false || strlen($data) > MAX_BYTES || !$complete) {
        throw new RuntimeException('Incomplete snapshot or input over 8 MiB.');
    }
    if (!preg_match('//u', $data) || str_contains($data, "\0")) {
        throw new RuntimeException('Expected a UTF-8 snapshot.');
    }
    return str_starts_with($data, "\xEF\xBB\xBF") ? substr($data, 3) : $data;
}

// Runtime variables, request data and credits are outside the configuration.
function excludedSection(string $section): bool
{
    return in_array(strtolower($section), [
        'environment', 'php variables', 'apache environment', 'http headers information',
        'http request headers', 'http response headers', 'php credits', 'license', 'php license',
    ], true);
}

function htmlRows(string $data): Generator
{
    if (!class_exists(Dom\HTMLDocument::class)) {
        throw new RuntimeException('HTML input requires PHP 8.4+ with the DOM extension (php-xml).');
    }
    $doc = Dom\HTMLDocument::createFromString($data, LIBXML_NOERROR, 'UTF-8');
    $section = 'General';
    foreach ($doc->querySelectorAll('h1, h2, tr') as $node) {
        if ($node->localName !== 'tr') {
            $section = trim($node->textContent);
            if (str_starts_with($section, 'PHP Version ')) {
                yield ['General', 'PHP Version', substr($section, 12)];
                $section = 'General';
            }
            if (in_array($section, ['PHP Credits', 'Environment', 'PHP Variables'], true)) {
                break;
            }
            continue;
        }
        if (excludedSection($section)) {
            continue;
        }
        $cells = [];
        foreach ($node->childNodes as $child) {
            if ($child instanceof Dom\Element && $child->localName === 'td') {
                $cells[] = $child;
            }
        }
        if (!in_array(count($cells), [2, 3], true) || !$cells[0]->classList->contains('e')
            || !$cells[1]->classList->contains('v')) {
            continue;
        }
        $row = [$section];
        foreach ($cells as $cell) {
            $row[] = trim($cell->textContent);
        }
        yield $row;
    }
}

function textRows(string $data): Generator
{
    if (!preg_match('/^(phpinfo\(\)|PHP Version => .+|Directive => Local Value => Master Value)\r?$/m', $data)) {
        throw new RuntimeException('Expected php -i text or a saved phpinfo() page.');
    }
    $section = 'General';
    $directives = false;
    // Iterate one line at a time, even for inputs with many blank lines.
    for ($start = 0, $length = strlen($data); $start < $length; $start = $end + 1) {
        $end = strpos($data, "\n", $start);
        if ($end === false) {
            $end = $length;
        }
        $line = substr($data, $start, $end - $start);
        $line = trim($line, "\r\t");
        if ($line === '' || $line === 'phpinfo()') {
            continue;
        }
        if ($line === 'Directive => Local Value => Master Value') {
            $directives = true;
        } elseif (str_contains($line, ' => ')) {
            if (!excludedSection($section)) {
                $fields = explode(' => ', $line, $directives ? 3 : 2);
                if (str_starts_with($fields[0], 'highlight.')) {
                    $fields = array_map('strip_tags', $fields);
                }
                yield [$section, ...$fields];
            }
        } elseif (preg_match('/^[\w][\w .+-]{0,79}$/D', $line)) {
            if (in_array($line, ['Environment', 'PHP Variables', 'PHP Credits', 'PHP License'], true)) {
                break;
            }
            // cURL prints a one-cell subheading inside its own table.
            if ($section === 'curl' && $line === 'Features') {
                continue;
            }
            $section = $line;
            $directives = false;
        }
    }
}

function snapshot(string $source, bool $https, string $label): array
{
    try {
        $data = readSnapshot($source, $https);
        $isText = preg_match('/^\s*(?:phpinfo\(\)|PHP Version =>)/', $data);
        $rows = !$isText && stripos($data, '<tr') !== false ? htmlRows($data) : textRows($data);
        $result = [];
        $seen = [];
        foreach ($rows as $row) {
            [$section, $name, $local] = $row;
            if ($name === '') {
                continue;
            }
            // Position only matters for duplicate labels in the same section.
            $occurrence = ($seen[$section][$name] ?? 0) + 1;
            $seen[$section][$name] = $occurrence;
            foreach (['local' => $local, 'master' => $row[3] ?? null] as $scope => $value) {
                if ($value !== null) {
                    $key = json_encode([$section, $name, $scope, $occurrence], JSON_THROW_ON_ERROR);
                    $result[$key] = $value;
                }
            }
            if (count($result) > 20000) {
                throw new RuntimeException('Snapshot exceeds 20,000 values.');
            }
        }
        if (!$result) {
            throw new RuntimeException('No comparable phpinfo() settings found.');
        }
        return $result;
    } catch (RuntimeException $e) {
        throw new RuntimeException("$label input: " . $e->getMessage());
    }
}

function compare(array $before, array $after, bool $all): array
{
    $changes = 0;
    $rows = [];
    $keys = array_keys($before + $after);
    sort($keys, SORT_STRING);
    foreach ($keys as $key) {
        $a = $before[$key] ?? null;
        $b = $after[$key] ?? null;
        $status = match (true) {
            $a === $b => 'equal',
            $a === null => 'added',
            $b === null => 'removed',
            default => 'changed',
        };
        if ($status !== 'equal') {
            ++$changes;
        } elseif (!$all) {
            continue;
        }
        [$section, $name, $scope, $occurrence] = json_decode($key, true, flags: JSON_THROW_ON_ERROR);
        // Compare original strings before masking. A changed secret still counts.
        if (preg_match('/password|passwd|secret|token|api[._ -]?key|private[._ -]?key|authorization|cookie|session\.save_path|access[._ -]?key/i', $name)) {
            $a = $a === null ? null : '[redacted]';
            $b = $b === null ? null : '[redacted]';
        }
        $rows[] = compact('section', 'name', 'scope', 'occurrence', 'status')
            + ['before' => $a, 'after' => $b];
    }
    return ['differences' => $changes, 'rows' => $rows];
}

function displayValue(?string $value): string
{
    return $value === null ? '(absent)' : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

function report(array $result, string $format): string
{
    if ($format === 'json') {
        return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }
    $html = $format === 'html';
    $count = $result['differences'];
    $summary = $count === 1 ? '1 difference' : "$count differences";
    $output = $html ? <<<HTML
<!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
<title>PHP comparison</title>
<style>
body{margin:4vw;font:1rem/1.5 system-ui;color:#172433;background:#fafbfd}
table{width:100%;table-layout:fixed;border-collapse:collapse;background:white}
th,td{padding:.65em;text-align:left;vertical-align:top;border-bottom:1px solid #ced9e4;overflow-wrap:anywhere}
thead{background:#193954;color:white}td{font: .95rem/1.5 monospace;white-space:pre-wrap}
.added{color:#09633f}.removed{color:#9c2e2c}.changed{color:#805000}
@media(max-width:40em){th,td{padding:.3em;font-size:.8rem}}
</style>
<h1>PHP comparison</h1><p>$summary</p>
<table><thead><tr><th>Setting</th><th>Before</th><th>After</th></tr></thead><tbody>

HTML : "$summary\n";
    foreach ($result['rows'] as $row) {
        $setting = "{$row['section']} / {$row['name']} ({$row['scope']})";
        if ($row['occurrence'] > 1) {
            $setting .= ' #' . $row['occurrence'];
        }
        $status = $row['status'];
        $a = displayValue($row['before']);
        $b = displayValue($row['after']);
        if ($html) {
            $output .= "<tr><th scope=\"row\">" . htmlspecialchars($setting, ENT_QUOTES, 'UTF-8')
                . "<br><span class=\"$status\">$status</span></th><td>" . htmlspecialchars($a, ENT_QUOTES, 'UTF-8')
                . '</td><td>' . htmlspecialchars($b, ENT_QUOTES, 'UTF-8') . "</td></tr>\n";
        } else {
            $output .= "$status " . displayValue($setting) . "  before=$a  after=$b\n";
        }
    }
    return $output . ($html ? "</tbody></table></html>\n" : '');
}

try {
    $format = 'text';
    $all = $https = $literal = false;
    $sources = [];
    foreach (array_slice($argv, 1) as $arg) {
        if ($literal || $arg === '-' || !str_starts_with($arg, '-')) {
            $sources[] = $arg;
        } elseif ($arg === '--') {
            $literal = true;
        } elseif ($arg === '--all') {
            $all = true;
        } elseif ($arg === '--https') {
            $https = true;
        } elseif (in_array($arg, ['--format=text', '--format=json', '--format=html'], true)) {
            $format = substr($arg, 9);
        } elseif ($arg === '--help' || $arg === '-h') {
            echo USAGE, "\n";
            exit(0);
        } else {
            throw new RuntimeException(USAGE);
        }
    }
    if (count($sources) !== 2 || $sources === ['-', '-']) {
        throw new RuntimeException(USAGE);
    }
    $before = snapshot($sources[0], $https, 'Before');
    $after = snapshot($sources[1], $https, 'After');
    $result = compare($before, $after, $all);
    $output = report($result, $format);
    if (@fwrite(STDOUT, $output) !== strlen($output)) {
        throw new RuntimeException('Could not write report.');
    }
    exit($result['differences'] ? 1 : 0);
} catch (RuntimeException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
