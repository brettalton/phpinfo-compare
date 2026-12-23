<?php
declare(strict_types=1);

// Exercise the standalone program, including status and both output streams.
const SCRIPT = __DIR__ . '/../compare.php';
const LEFT = __DIR__ . '/fixtures/before.txt';
const RIGHT = __DIR__ . '/fixtures/after.html';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function run(int $expected, array $args, string $stdin = ''): string
{
    $proc = proc_open([PHP_BINARY, SCRIPT, ...$args], [
        ['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w'],
    ], $pipes, __DIR__);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($proc);
    check($status === $expected, "Expected $expected, got $status for " . implode(' ', $args) . " $err");
    check($expected === 2 ? ($out === '' && $err !== '') : ($err === ''), 'Unexpected output streams');
    return $out;
}

check(str_contains(run(0, ['--help']), 'BEFORE AFTER'), 'Missing help');
check(run(0, [LEFT, LEFT]) === "0 differences\n", 'Equal text');
run(0, [RIGHT, RIGHT]);
run(0, ['-', LEFT], rtrim(file_get_contents(LEFT)));
$before = file_get_contents(LEFT);
$after = file_get_contents(RIGHT);
run(0, ['-', LEFT], "\xEF\xBB\xBF" . str_replace("\n", "\r\n", $before));
run(0, [RIGHT, '-'], str_replace('class="e"', "class='e extra'", $after));
$json = json_decode(run(1, ['--format=json', LEFT, RIGHT]), true, flags: JSON_THROW_ON_ERROR);
check($json['differences'] === 4, 'Unexpected difference count');
[$memory, $upload, $added, $removed] = $json['rows'];
check($memory['scope'] === 'local' && $memory['before'] === '128M' && $memory['after'] === '256M', 'Local');
check($upload['scope'] === 'master' && $upload['after'] === '8M', 'Master');
check($added['status'] === 'added' && $added['before'] === null && $added['after'] === 'no value', 'Added');
check($removed['status'] === 'removed' && $removed['after'] === null, 'Removed');
check(str_contains(run(1, ['--all', RIGHT, LEFT]), 'equal "Core / display_errors'), 'Show equal');
run(0, [LEFT, '-'], str_replace("build => portable\nobsolete => no value", "obsolete => no value\nbuild => portable", $before));
$repeats = $before . "build => portable\nNext\nbuild => 0\nlast => 00\n";
$out = run(1, [LEFT, '-'], $repeats);
check(str_contains($out, 'build (local) #2') && str_contains($out, 'Next / build') && str_contains($out, 'last'), 'Repeated or trailing entries');
check(str_contains(run(1, [LEFT, '-'], $before . "zero => 0\nblank => \n"), '2 differences'), 'Zero or blank');
$malicious = $before . "test => <script>alert(1)</script>\napi_key => hidden-value\nEnvironment\nX => private-text\n";
foreach (['json', 'html', 'text'] as $format) {
    $out = run(1, ["--format=$format", '--all', LEFT, '-'], $malicious);
    check(!str_contains($out, 'private-text') && !str_contains($out, 'hidden-value') && str_contains($out, '[redacted]'), 'Privacy');
    if ($format === 'html') {
        check(!str_contains($out, '<script>') && str_contains($out, '&lt;script&gt;'), 'HTML escaping');
    }
}
$private = $after . '<h2>PHP Variables</h2><table><tr><td class="e">secret</td><td class="v">hidden</td></tr></table>';
run(0, ['-', RIGHT], $private);
$many = $before;
for ($i = 0; $i < 1100; ++$i) {
    $many .= "new$i => 1\n";
}
check(str_contains(run(1, [LEFT, '-'], $many), '1100 differences'), 'Truncated diff');
$oversize = tempnam(sys_get_temp_dir(), 'snapshot-');
try {
    $file = fopen($oversize, 'w');
    fwrite($file, $before);
    ftruncate($file, 8 * 1024 * 1024 + 1);
    fclose($file);
    run(2, [LEFT, $oversize]);
} finally {
    unlink($oversize);
}
foreach ([[], ['--bad'], ['-', '-'], [LEFT, __DIR__ . '/missing'], ['php://input', LEFT],
          ['--https', 'http://example.invalid', LEFT], ['https://example.invalid', LEFT],
          ['--https', 'https://user:pass@example.invalid', LEFT]] as $args) {
    run(2, $args);
}
foreach (['', "bad\0data", "<html>Login</html>", 'phpinfo()', "phpinfo()\nkey => \xff"] as $bad) {
    run(2, [LEFT, '-'], $bad);
}
ob_start();
phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);
$real = ob_get_clean();
check(str_contains(run(1, ['--all', LEFT, '-'], $real), 'Core / memory_limit'), 'Native snapshot');
echo "All PHP checks passed on ", PHP_VERSION, ".\n";
