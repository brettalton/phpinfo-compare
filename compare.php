#!/usr/bin/env php
<?php
declare( strict_types = 1 );

use PhpInfoCompare\Comparator;

// Distributed under the GNU GPL. See LICENSE.
//

// Never expose snapshot paths or network access through a web request.
//

if ( PHP_SAPI !== 'cli' )
{
    http_response_code( 404 );
    exit;
}

require_once __DIR__ . '/src/Comparator.php';

const USAGE = <<<'HELP'
Usage: phpinfo-compare [options] BEFORE AFTER
       php compare.php [options] BEFORE AFTER

Options: --format=text|json|html  --all  --https  --exit-zero  --help

Compare two phpinfo() HTML files or php -i text snapshots.
Use - for one input from stdin. Use --https to allow HTTPS URLs.
Only differences are shown unless --all is set. Treat reports as private.
Exit status: 0 equal, 1 different, 2 input, usage or output error.
With --exit-zero, a successful report always exits 0. Errors still exit 2.
HELP;

// An explicit opt-in keeps normal comparisons offline.
//
function openHttpsSnapshot( string $url, bool $allowHttps )
{
    $validUrl = str_starts_with( $url, 'https://' ) && filter_var( $url, FILTER_VALIDATE_URL );

    if ( !$allowHttps || !$validUrl || parse_url( $url, PHP_URL_USER ) !== null )
    {
        throw new RuntimeException( 'Use a local file, stdin or --https with a credential-free HTTPS URL.' );
    }

    // Stay on the requested endpoint and verify both the certificate and the hostname.
    //
    $context = stream_context_create( [
        'http' => [
            'timeout' => 10,
            'follow_location' => 0,
            'header' => "Connection: close\r\n",
        ],

        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ] );

    $stream = @fopen( $url, 'rb', false, $context );

    if ( $stream )
    {
        $status = stream_get_meta_data( $stream )['wrapper_data'][0] ?? '';

        if ( !preg_match( '~^HTTP/\S+ 200\b~', $status ) )
        {
            fclose( $stream );

            throw new RuntimeException( 'Expected HTTP 200. Redirects are disabled.' );
        }
    }

    return $stream;
}

// Read one byte past the limit to distinguish a full snapshot from a truncated one.
//
function readSnapshot( string $source, bool $allowHttps, string $label ): string
{

    try
    {
        $stream = match ( true )
        {
            $source === '-' => STDIN,
            str_contains( $source, '://' ) => openHttpsSnapshot( $source, $allowHttps ),
            @is_file( $source ) => @fopen( $source, 'rb' ),
            default => false,
        };

        if ( !$stream )
        {
            throw new RuntimeException( 'Cannot open snapshot. Check the file or HTTPS connection.' );
        }

        return readContents( $stream );
    }

    catch ( RuntimeException $error )
    {
        // Identify the input without printing a private filename or URL.
        //
        throw new RuntimeException( "$label input: " . $error->getMessage() );
    }
}

function readContents( $stream ): string
{
    $data = @stream_get_contents( $stream, Comparator::MAX_BYTES + 1 );
    $metadata = stream_get_meta_data( $stream );
    $complete = feof( $stream ) && !( $metadata['timed_out'] ?? false );

    if ( $stream !== STDIN )
    {
        fclose( $stream );
    }

    // A peer can close the connection before sending the advertised number of bytes.
    //

    foreach ( $metadata['wrapper_data'] ?? [] as $header )
    {

        if ( preg_match( '/^Content-Length:\s*(\d+)/i', $header, $match ) && (int) $match[1] !== strlen( (string) $data ) )
        {
            $complete = false;
        }
    }

    if ( $data === false || strlen( $data ) > Comparator::MAX_BYTES || !$complete )
    {
        throw new RuntimeException( 'Incomplete snapshot or input over 8 MiB.' );
    }

    return $data;
}

// Quoting values keeps line breaks and other control characters out of the terminal.
//
function displayValue( ?string $value ): string
{
    $flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    return $value === null ? '(absent)' : json_encode( $value, $flags );
}

function settingLabel( array $row ): string
{
    $label = "{$row['section']} / {$row['name']} ({$row['scope']})";

    if ( $row['occurrence'] > 1 )
    {
        $label .= ' #' . $row['occurrence'];
    }

    return $label;
}

// Keep the report self-contained so opening it never contacts a server.
//
function htmlHeader( string $summary ): string
{

    return <<<HTML
<!doctype html>
<html lang="en">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'">
<title>PHP comparison</title>
<style>
body
{
    margin: 4vw;
    font: 1rem/1.5 system-ui;
    color: #172433;
    background: #fafbfd;
}

table
{
    width: 100%;
    table-layout: fixed;
    border-collapse: collapse;
    background: white;
}

th, td
{
    padding: .65em;
    text-align: left;
    vertical-align: top;
    border-bottom: 1px solid #ced9e4;
    overflow-wrap: anywhere;
}

thead
{
    background: #193954;
    color: white;
}

td
{
    font: .95rem/1.5 monospace;
    white-space: pre-wrap;
}

.added
{
    color: #09633f;
}

.removed
{
    color: #9c2e2c;
}

.changed
{
    color: #805000;
}

@media ( max-width: 40em )
{
    th, td
    {
        padding: .3em;
        font-size: .8rem;
    }
}
</style>
<h1>PHP comparison</h1>
<p>$summary</p>
<table>
<thead><tr><th>Setting</th><th>Before</th><th>After</th></tr></thead>
<tbody>

HTML;
}

function report( array $result, string $format ): string
{

    if ( $format === 'json' )
    {
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

        return json_encode( $result, $flags ) . "\n";
    }

    $html = $format === 'html';
    $count = $result['differences'];
    $summary = $count === 1 ? '1 difference' : "$count differences";
    $output = $html ? htmlHeader( $summary ) : "$summary\n";

    foreach ( $result['rows'] as $row )
    {
        $setting = settingLabel( $row );
        $status = $row['status'];
        $left = displayValue( $row['before'] );
        $right = displayValue( $row['after'] );

        if ( !$html )
        {
            $output .= "$status " . displayValue( $setting ) . "  before=$left  after=$right\n";
            continue;
        }

        // Only the status comes from the program. Escape all snapshot content.
        //
        $setting = htmlspecialchars( $setting, ENT_QUOTES, 'UTF-8' );
        $left = htmlspecialchars( $left, ENT_QUOTES, 'UTF-8' );
        $right = htmlspecialchars( $right, ENT_QUOTES, 'UTF-8' );

        $output .= "<tr><th scope=\"row\">$setting<br><span class=\"$status\">$status</span></th>"
            . "<td>$left</td><td>$right</td></tr>\n";
    }

    return $output . ( $html ? "</tbody></table></html>\n" : '' );
}

function parseOptions( array $arguments ): array
{
    $format = 'text';
    $all = false;
    $allowHttps = false;
    $exitZero = false;
    $literal = false;
    $sources = [];

    foreach ( $arguments as $argument )
    {
        // A single dash reads stdin. After a double dash all names are literal.
        //

        if ( $literal || $argument === '-' || !str_starts_with( $argument, '-' ) )
        {
            $sources[] = $argument;
            continue;
        }

        switch ( $argument )
        {
            case '--':
                $literal = true;
                break;

            case '--all':
                $all = true;
                break;

            case '--https':
                $allowHttps = true;
                break;

            case '--exit-zero':
                $exitZero = true;
                break;

            case '--format=text':
            case '--format=json':
            case '--format=html':
                $format = substr( $argument, strlen( '--format=' ) );
                break;

            case '--help':
            case '-h':
                writeOutput( USAGE . "\n" );
                exit( 0 );

            default:
                throw new RuntimeException( USAGE );
        }
    }

    if ( count( $sources ) !== 2 || $sources === [ '-', '-' ] )
    {
        throw new RuntimeException( USAGE );
    }

    return compact( 'sources', 'format', 'all', 'allowHttps', 'exitZero' );
}

// A pipe can accept only part of a write. Stop if its reader has gone away.
//
function writeOutput( string $output ): void
{
    $length = strlen( $output );
    $offset = 0;

    while ( $offset < $length )
    {
        $written = @fwrite( STDOUT, substr( $output, $offset, 65536 ) );

        if ( !$written )
        {
            throw new RuntimeException( 'Could not write report.' );
        }

        $offset += $written;
    }
}

// Keep stdout reserved for reports and stderr for diagnostics.
//
function main( array $arguments ): int
{
    $options = parseOptions( $arguments );
    [ $left, $right ] = $options['sources'];

    $before = readSnapshot( $left, $options['allowHttps'], 'Before' );
    $after = readSnapshot( $right, $options['allowHttps'], 'After' );

    $result = Comparator::compare( $before, $after, $options['all'] );
    writeOutput( report( $result, $options['format'] ) );

    return $result['differences'] && !$options['exitZero'] ? 1 : 0;
}

try
{
    exit( main( array_slice( $argv ?? [], 1 ) ) );
}

catch ( RuntimeException $error )
{
    fwrite( STDERR, $error->getMessage() . "\n" );
    exit( 2 );
}
