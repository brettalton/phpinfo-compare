<?php
declare( strict_types = 1 );

use PhpInfoCompare\Comparator;

require_once __DIR__ . '/../src/Comparator.php';

// Resolve every input from this file so CI and local runs can start in any directory.
//
const SCRIPT = __DIR__ . '/../compare.php';
const LEFT = __DIR__ . '/fixtures/before.txt';
const RIGHT = __DIR__ . '/fixtures/after.html';

const SAME = 0;
const DIFFERENT = 1;
const INPUT_ERROR = 2;

function check( bool $ok, string $message ): void
{

    if ( !$ok )
    {
        throw new RuntimeException( $message );
    }
}

// Invoke the real CLI without a shell. Check its exit code and both output streams.
//
function runCli( int $expected, array $arguments, string $stdin = '' ): string
{
    $command = [ PHP_BINARY, SCRIPT, ...$arguments ];
    $descriptors = [
        [ 'pipe', 'r' ],
        [ 'pipe', 'w' ],
        [ 'pipe', 'w' ],
    ];

    $process = proc_open( $command, $descriptors, $pipes, __DIR__ );
    check( is_resource( $process ), 'Could not start compare.php' );

    // Closing the input pipe lets the child see EOF even for an empty snapshot.
    //
    fwrite( $pipes[0], $stdin );
    fclose( $pipes[0] );

    $stdout = stream_get_contents( $pipes[1] );
    $stderr = stream_get_contents( $pipes[2] );
    fclose( $pipes[1] );
    fclose( $pipes[2] );

    $status = proc_close( $process );
    $invocation = 'compare.php ' . implode( ' ', $arguments );

    check( $status === $expected, "$invocation expected exit $expected, got $status. $stderr" );

    if ( $expected === INPUT_ERROR )
    {
        check( $stdout === '', "$invocation wrote an error to stdout" );
        check( $stderr !== '', "$invocation did not explain the error" );
    }

    else
    {
        check( $stderr === '', "$invocation wrote an unexpected diagnostic. $stderr" );
    }

    return $stdout;
}

function testEquivalentInputs( string $text, string $html ): void
{
    $help = runCli( SAME, [ '--help' ] );
    check( str_contains( $help, 'BEFORE AFTER' ), 'Help is missing the input order' );

    $equal = runCli( SAME, [ LEFT, LEFT ] );
    check( $equal === "0 differences\n", 'Identical text should give a zero count' );
    runCli( SAME, [ RIGHT, RIGHT ] );

    // Saved files can differ in line endings, encoding markers and HTML quoting.
    //
    $withBom = "\xEF\xBB\xBF" . str_replace( "\n", "\r\n", $text );
    $withExtraClass = str_replace( 'class="e"', "class='e extra'", $html );

    runCli( SAME, [ '-', LEFT ], rtrim( $text ) );
    runCli( SAME, [ '-', LEFT ], $withBom );
    runCli( SAME, [ RIGHT, '-' ], $withExtraClass );

    // Reordering distinct settings in the same module should be invisible.
    //
    $original = "build => portable\nobsolete => no value";
    $reordered = "obsolete => no value\nbuild => portable";

    runCli( SAME, [ LEFT, '-' ], str_replace( $original, $reordered, $text ) );
}

function testMixedFormats(): void
{
    $output = runCli( DIFFERENT, [ '--format=json', LEFT, RIGHT ] );
    $report = json_decode( $output, true, flags: JSON_THROW_ON_ERROR );

    check( $report['differences'] === 4, 'Expected four differences between the fixtures' );
    check( count( $report['rows'] ) === 4, 'Equal settings leaked into the default report' );

    // These fixtures change just one scope for each of two directives.
    //
    [ $memory, $upload, $added, $removed ] = $report['rows'];

    check( $memory['name'] === 'memory_limit' && $memory['scope'] === 'local', 'Wrong local setting' );
    check( $memory['before'] === '128M' && $memory['after'] === '256M', 'Wrong local values' );
    check( $upload['name'] === 'upload_max_filesize' && $upload['scope'] === 'master', 'Wrong master setting' );
    check( $upload['before'] === '2M' && $upload['after'] === '8M', 'Wrong master values' );

    // A literal "no value" must remain distinct from a missing setting.
    //
    check( $added['status'] === 'added' && $added['before'] === null, 'Missing addition' );
    check( $removed['status'] === 'removed' && $removed['after'] === null, 'Missing removal' );
    check( $added['after'] === 'no value' && $removed['before'] === 'no value', 'Lost literal value' );

    $all = runCli( DIFFERENT, [ '--all', RIGHT, LEFT ] );
    check( str_contains( $all, 'equal "Core / display_errors' ), 'Missing unchanged directive with --all' );
}

function testLibrary( string $text, string $html ): void
{
    // An application should receive the same data as a CLI consumer, without output or global state.
    //
    $json = runCli( SAME, [ '--format=json', '--exit-zero', '-', RIGHT ], $text );
    $expected = json_decode( $json, true, flags: JSON_THROW_ON_ERROR );
    $directory = getcwd();
    ob_start();
    $report = Comparator::compare( $text, $html );
    $all = Comparator::compare( $text, $text, all: true );
    $output = ob_get_clean();

    check( $report === $expected && $report['differences'] === 4, 'CLI and library results disagree' );
    check( $output === '' && getcwd() === $directory, 'Comparison changed the caller environment' );
    check( $all['differences'] === 0 && count( $all['rows'] ) === 9, 'Unexpected rows from repeated calls' );

    // A path or URL passed to the library is plain input. It must never be opened.
    //
    $invalid = [ LEFT, 'https://example.invalid/', '', "phpinfo()\ninvalid => \0", str_repeat( 'x', Comparator::MAX_BYTES + 1 ) ];

    foreach ( $invalid as $input )
    {

        try
        {
            Comparator::compare( $text, $input );
        }

        catch ( RuntimeException $error )
        {
            check( str_starts_with( $error->getMessage(), 'After input:' ), 'Missing input label' );
            continue;
        }

        throw new RuntimeException( 'Library accepted invalid input' );
    }
}

function testNativeFormatting(): void
{
    // The PHP text renderer includes module credits. The HTML renderer pads two-cell rows.
    //
    $text = "phpinfo()\nPhar\nSupported handlers => a b \nModule credits go here.\n"
        . "Directive => Local Value => Master Value\nphar.example => value  => value\n";
    $html = '<h2>Phar</h2><table>'
        . '<tr><td class="e">Supported handlers </td><td class="v">a b  </td></tr>'
        . '<tr><td class="e">phar.example</td><td class="v">value </td><td class="v">value</td></tr></table>';
    $same = Comparator::compare( $text, $html );
    check( $same['differences'] === 0, 'Formatting created a false difference' );

    $changed = Comparator::compare( $text, str_replace( 'value </td>', 'value</td>', $html ) );
    check( $changed['differences'] === 1, 'A meaningful trailing space was lost' );
}

function testMaskedChanges(): void
{
    // Even when both displayed values are identical, a credential change must still count.
    //
    $left = "phpinfo()\napi_token => first";
    $right = "phpinfo()\napi_token => second";
    $report = Comparator::compare( $left, $right );
    check( $report['differences'] === 1, 'A masked difference was lost' );
    $row = $report['rows'][0];
    check( $row['before'] === '[redacted]' && $row['after'] === '[redacted]', 'Unmasked credential' );
}

function testRepeatedSettings( string $text ): void
{
    // The second build belongs to the original module. The third starts a new one.
    //
    $repeated = $text . "build => portable\nNext\nbuild => 0\nlast => 00\n";
    $output = runCli( DIFFERENT, [ LEFT, '-' ], $repeated );

    check( str_contains( $output, 'build (local) #2' ), 'Lost duplicate in the same section' );
    check( str_contains( $output, 'Next / build' ), 'Lost duplicate in another section' );
    check( str_contains( $output, 'last' ), 'Lost trailing setting' );

    $blank = runCli( DIFFERENT, [ LEFT, '-' ], $text . "zero => 0\nblank => \n" );
    check( str_contains( $blank, '2 differences' ), 'Dropped zero or an empty string' );
}

function testReportPrivacy( string $text, string $html ): void
{
    $input = $text . "test => <script>alert(1)</script>\napi_key => hidden-value\nEnvironment\nX => private-text\n";

    foreach ( [ 'json', 'html', 'text' ] as $format )
    {
        $output = runCli( DIFFERENT, [ "--format=$format", '--all', LEFT, '-' ], $input );

        check( !str_contains( $output, 'private-text' ), "$format included environment data" );
        check( !str_contains( $output, 'hidden-value' ), "$format included a credential" );
        check( str_contains( $output, '[redacted]' ), "$format omitted the masked setting" );

        if ( $format === 'html' )
        {
            check( !str_contains( $output, '<script>' ), 'HTML report contains executable markup' );
            check( str_contains( $output, '&lt;script&gt;' ), 'HTML report lost the escaped text' );
        }
    }

    // Request variables must be excluded before comparison, even when populated on one side.
    //
    $private = '<h2>PHP Variables</h2><table><tr><td class="e">secret</td><td class="v">hidden</td></tr></table>';
    runCli( SAME, [ '-', RIGHT ], $html . $private );
}

function testLargeInputs( string $text ): void
{
    // Exercise the end of a long report as well as its count.
    //

    for ( $i = 0; $i < 1100; ++$i )
    {
        $text .= "new$i => 1\n";
    }

    $output = runCli( DIFFERENT, [ LEFT, '-' ], $text );
    check( str_contains( $output, '1100 differences' ), 'Incorrect count for a long report' );
    check( substr_count( $output, "\nadded " ) === 1100, 'Truncated report' );

    // Extend a temporary file past the 8 MiB limit without allocating a large PHP string.
    //
    $oversize = tempnam( sys_get_temp_dir(), 'snapshot-' );
    check( $oversize !== false, 'Could not create a temporary fixture' );

    try
    {
        $file = fopen( $oversize, 'w' );
        fwrite( $file, $text );
        $extended = ftruncate( $file, 8 * 1024 * 1024 + 1 );
        fclose( $file );

        check( $extended, 'Could not extend the temporary fixture' );
        runCli( INPUT_ERROR, [ LEFT, $oversize ] );
    }

    finally
    {
        unlink( $oversize );
    }
}

function testRejectedInputs(): void
{
    // All URL cases must fail before opening a network connection.
    //
    $invalidArguments = [
        [],
        [ '--bad' ],
        [ '-', '-' ],
        [ '--exit-zero', LEFT, '-' ],
        [ LEFT, __DIR__ . '/missing' ],
        [ 'php://input', LEFT ],
        [ '--https', 'http://example.invalid', LEFT ],
        [ 'https://example.invalid', LEFT ],
        [ '--https', 'https://user:pass@example.invalid', LEFT ],
    ];

    foreach ( $invalidArguments as $arguments )
    {
        runCli( INPUT_ERROR, $arguments );
    }

    $badSnapshots = [ '', "bad\0data", '<html>Login</html>', 'phpinfo()', "phpinfo()\nkey => \xff" ];

    foreach ( $badSnapshots as $bad )
    {
        runCli( INPUT_ERROR, [ LEFT, '-' ], $bad );
    }
}

// Exercise the installed PHP runtime without saving environment or request variables.
//
function testNativeSnapshot(): void
{
    ob_start();
    phpinfo( INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES );
    $snapshot = ob_get_clean();

    $output = runCli( DIFFERENT, [ '--all', LEFT, '-' ], $snapshot );
    check( str_contains( $output, 'Core / memory_limit' ), 'Failed to parse native CLI output' );
}

$text = file_get_contents( LEFT );
$html = file_get_contents( RIGHT );

testEquivalentInputs( $text, $html );
testMixedFormats();
testLibrary( $text, $html );
testNativeFormatting();
testMaskedChanges();
testRepeatedSettings( $text );
testReportPrivacy( $text, $html );
testLargeInputs( $text );
testRejectedInputs();
testNativeSnapshot();

echo "All PHP checks passed on ", PHP_VERSION, ".\n";
