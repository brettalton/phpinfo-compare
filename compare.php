<?php
declare( strict_types = 1 );

// Distributed under the GNU GPL. See LICENSE.
//

// Never expose snapshot paths or network access through a web request.
//

if ( PHP_SAPI !== 'cli' )
{
    http_response_code( 404 );
    exit;
}

const MAX_BYTES = 8 * 1024 * 1024;
const MAX_VALUES = 20000;
const UTF8_BOM = "\xEF\xBB\xBF";
const SENSITIVE_SETTING = '/password|passwd|secret|token|api[._ -]?key|private[._ -]?key|'
    . 'authorization|cookie|session\.save_path|access[._ -]?key/i';

const USAGE = <<<'HELP'
Usage: php compare.php [--format=text|json|html] [--all] [--https] BEFORE AFTER

Compare two phpinfo() HTML files or php -i text snapshots.
Use - for one input from stdin. Use --https to allow HTTPS URLs.
Only differences are shown unless --all is set. Treat reports as private.
Exit status: 0 equal, 1 different, 2 input or usage error.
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
function readSnapshot( string $source, bool $allowHttps ): string
{
    $stream = match ( true )
    {
        $source === '-' => STDIN,
        str_contains( $source, '://' ) => openHttpsSnapshot( $source, $allowHttps ),
        is_file( $source ) => @fopen( $source, 'rb' ),
        default => false,
    };

    if ( !$stream )
    {
        throw new RuntimeException( 'Cannot open snapshot. Check the file or HTTPS connection.' );
    }

    $data = @stream_get_contents( $stream, MAX_BYTES + 1 );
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

    if ( $data === false || strlen( $data ) > MAX_BYTES || !$complete )
    {
        throw new RuntimeException( 'Incomplete snapshot or input over 8 MiB.' );
    }

    if ( !preg_match( '//u', $data ) || str_contains( $data, "\0" ) )
    {
        throw new RuntimeException( 'Expected a UTF-8 snapshot.' );
    }

    return str_starts_with( $data, UTF8_BOM ) ? substr( $data, strlen( UTF8_BOM ) ) : $data;
}

// Exclude request data even when a server puts it between configuration tables.
//
function excludedSection( string $section ): bool
{

    return in_array( strtolower( $section ), [
        'environment', 'php variables', 'apache environment', 'http headers information',
        'http request headers', 'http response headers', 'php credits', 'license', 'php license',
    ], true );
}

// Only direct cells belong to this row. Nested tables can contain unrelated labels.
//
function htmlFields( Dom\Element $row ): array
{
    $cells = [];

    foreach ( $row->childNodes as $child )
    {

        if ( $child instanceof Dom\Element && $child->localName === 'td' )
        {
            $cells[] = $child;
        }
    }

    // phpinfo uses class e for a setting and class v for its local and optional master values.
    //

    if ( !in_array( count( $cells ), [ 2, 3 ], true )
        || !$cells[0]->classList->contains( 'e' )
        || !$cells[1]->classList->contains( 'v' ) )
    {

        return [];
    }

    return array_map( static fn( $cell ) => trim( $cell->textContent ), $cells );
}

function htmlRows( string $data ): Generator
{

    if ( !class_exists( Dom\HTMLDocument::class ) )
    {
        throw new RuntimeException( 'HTML input requires PHP 8.4+ with the DOM extension (php-xml).' );
    }

    $doc = Dom\HTMLDocument::createFromString( $data, LIBXML_NOERROR, 'UTF-8' );
    $section = 'General';

    // Walk headings and rows together so each setting stays associated with its module.
    //

    foreach ( $doc->querySelectorAll( 'h1, h2, tr' ) as $node )
    {

        if ( $node->localName !== 'tr' )
        {
            $section = trim( $node->textContent );

            if ( str_starts_with( $section, 'PHP Version ' ) )
            {
                yield [ 'General', 'PHP Version', substr( $section, strlen( 'PHP Version ' ) ) ];
                $section = 'General';
            }

            if ( in_array( $section, [ 'PHP Credits', 'Environment', 'PHP Variables' ], true ) )
            {
                break;
            }

            continue;
        }

        if ( excludedSection( $section ) )
        {
            continue;
        }

        $fields = htmlFields( $node );

        if ( $fields )
        {
            yield [ $section, ...$fields ];
        }
    }
}

// Iterate without allocating a second copy of every line in a large CLI snapshot.
//
function snapshotLines( string $data ): Generator
{
    $length = strlen( $data );
    $start = 0;

    while ( $start < $length )
    {
        $end = strpos( $data, "\n", $start );

        if ( $end === false )
        {
            $end = $length;
        }

        yield trim( substr( $data, $start, $end - $start ), "\r\t" );
        $start = $end + 1;
    }
}

function textRows( string $data ): Generator
{
    $signature = '/^(phpinfo\(\)|PHP Version => .+|Directive => Local Value => Master Value)\r?$/m';

    if ( !preg_match( $signature, $data ) )
    {
        throw new RuntimeException( 'Expected php -i text or a saved phpinfo() page.' );
    }

    $section = 'General';
    $columns = 2;

    foreach ( snapshotLines( $data ) as $line )
    {

        if ( $line === '' || $line === 'phpinfo()' )
        {
            continue;
        }

        // Split off a master value only after a directive table header.
        //

        if ( $line === 'Directive => Local Value => Master Value' )
        {
            $columns = 3;
            continue;
        }

        if ( str_contains( $line, ' => ' ) )
        {

            if ( excludedSection( $section ) )
            {
                continue;
            }

            $fields = explode( ' => ', $line, $columns );

            // PHP may wrap syntax colours in spans even in CLI output.
            //

            if ( str_starts_with( $fields[0], 'highlight.' ) )
            {
                $fields = array_map( 'strip_tags', $fields );
            }

            yield [ $section, ...$fields ];
            continue;
        }

        if ( in_array( $line, [ 'Environment', 'PHP Variables', 'PHP Credits', 'PHP License' ], true ) )
        {
            break;
        }

        // Features is a cURL table subheading. It does not start another module.
        //

        if ( $section === 'curl' && $line === 'Features' )
        {
            continue;
        }

        if ( preg_match( '/^[\w][\w .+-]{0,79}$/D', $line ) )
        {
            $section = $line;
            $columns = 2;
        }
    }
}


// Build the same lookup keys for CLI and HTML input, independent of module order.
//
function indexSettings( iterable $rows ): array
{
    $values = [];
    $seen = [];

    foreach ( $rows as $row )
    {
        [ $section, $name, $local ] = $row;

        if ( $name === '' )
        {
            continue;
        }

        // Position only matters for duplicate labels in the same module.
        //
        $occurrence = ( $seen[$section][$name] ?? 0 ) + 1;
        $seen[$section][$name] = $occurrence;
        $scopes = [ 'local' => $local, 'master' => $row[3] ?? null ];

        foreach ( $scopes as $scope => $value )
        {

            if ( $value !== null )
            {
                // JSON preserves embedded punctuation that could collide with a separator.
                //
                $key = json_encode( [ $section, $name, $scope, $occurrence ], JSON_THROW_ON_ERROR );
                $values[$key] = $value;
            }
        }

        if ( count( $values ) > MAX_VALUES )
        {
            throw new RuntimeException( 'Snapshot exceeds 20,000 values.' );
        }
    }

    if ( !$values )
    {
        throw new RuntimeException( 'No comparable phpinfo() settings found.' );
    }

    return $values;
}

function snapshot( string $source, bool $allowHttps, string $label ): array
{

    try
    {
        $data = readSnapshot( $source, $allowHttps );

        // A CLI value may itself contain HTML. Prefer the CLI signature when present.
        //
        $isText = preg_match( '/^\s*(?:phpinfo\(\)|PHP Version =>)/', $data );
        $isHtml = !$isText && stripos( $data, '<tr' ) !== false;

        return indexSettings( $isHtml ? htmlRows( $data ) : textRows( $data ) );
    }

    catch ( RuntimeException $error )
    {
        // Identify the input without printing a private filename or URL.
        //
        throw new RuntimeException( "$label input: " . $error->getMessage() );
    }
}

function compare( array $before, array $after, bool $all ): array
{
    $changes = 0;
    $rows = [];

    // The union includes settings found on only one server.
    //
    $keys = array_keys( $before + $after );
    sort( $keys, SORT_STRING );

    foreach ( $keys as $key )
    {
        $left = $before[$key] ?? null;
        $right = $after[$key] ?? null;

        // Only a missing value is null. Empty strings, zero and "no value" are data.
        //
        $status = match ( true )
        {
            $left === $right => 'equal',
            $left === null => 'added',
            $right === null => 'removed',
            default => 'changed',
        };

        if ( $status !== 'equal' )
        {
            ++$changes;
        }

        elseif ( !$all )
        {
            continue;
        }

        [ $section, $name, $scope, $occurrence ] = json_decode( $key, true, flags: JSON_THROW_ON_ERROR );

        // Mask after comparing so a secret change still appears in every report format.
        //

        if ( preg_match( SENSITIVE_SETTING, $name ) )
        {
            $left = $left === null ? null : '[redacted]';
            $right = $right === null ? null : '[redacted]';
        }

        $rows[] = compact( 'section', 'name', 'scope', 'occurrence', 'status' )
            + [ 'before' => $left, 'after' => $right ];
    }

    return [ 'differences' => $changes, 'rows' => $rows ];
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

            case '--format=text':
            case '--format=json':
            case '--format=html':
                $format = substr( $argument, strlen( '--format=' ) );
                break;

            case '--help':
            case '-h':
                echo USAGE, "\n";
                exit( 0 );

            default:
                throw new RuntimeException( USAGE );
        }
    }

    if ( count( $sources ) !== 2 || $sources === [ '-', '-' ] )
    {
        throw new RuntimeException( USAGE );
    }

    return compact( 'sources', 'format', 'all', 'allowHttps' );
}

// Keep stdout reserved for reports and stderr for errors, including short writes.
//
function main( array $arguments ): int
{
    $options = parseOptions( $arguments );
    [ $left, $right ] = $options['sources'];

    $before = snapshot( $left, $options['allowHttps'], 'Before' );
    $after = snapshot( $right, $options['allowHttps'], 'After' );

    $result = compare( $before, $after, $options['all'] );
    $output = report( $result, $options['format'] );

    if ( @fwrite( STDOUT, $output ) !== strlen( $output ) )
    {
        throw new RuntimeException( 'Could not write report.' );
    }

    return $result['differences'] ? 1 : 0;
}

try
{
    exit( main( array_slice( $argv, 1 ) ) );
}

catch ( RuntimeException $error )
{
    fwrite( STDERR, $error->getMessage() . "\n" );
    exit( 2 );
}
