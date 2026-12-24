<?php
declare( strict_types = 1 );

namespace PhpInfoCompare;

use Dom;
use Generator;
use RuntimeException;

// Distributed under the GNU GPL. See LICENSE.
//
final class Comparator
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    private const MAX_VALUES = 20000;
    private const UTF8_BOM = "\xEF\xBB\xBF";
    private const SENSITIVE_SETTING = '/password|passwd|secret|token|api[._ -]?key|private[._ -]?key|'
        . 'authorization|cookie|session\.save_path|access[._ -]?key/i';

    // Accept snapshot contents only. Callers decide where the data lives and how to report errors.
    //
    /**
     * @return array{
     *     differences: int,
     *     rows: list<array{
     *         section: string, name: string, scope: string, occurrence: int,
     *         status: string, before: ?string, after: ?string
     *     }>
     * }
     * @throws RuntimeException If either snapshot cannot be compared.
     */
    public static function compare( string $before, string $after, bool $all = false ): array
    {
        $left = self::snapshot( $before, 'Before' );
        $right = self::snapshot( $after, 'After' );

        return self::differences( $left, $right, $all );
    }

    private static function snapshot( string $data, string $label ): array
    {

        try
        {

            if ( strlen( $data ) > self::MAX_BYTES )
            {
                throw new RuntimeException( 'Input over 8 MiB.' );
            }

            if ( !preg_match( '//u', $data ) || str_contains( $data, "\0" ) )
            {
                throw new RuntimeException( 'Expected a UTF-8 snapshot.' );
            }

            if ( str_starts_with( $data, self::UTF8_BOM ) )
            {
                $data = substr( $data, strlen( self::UTF8_BOM ) );
            }

            // A CLI value may itself contain HTML. Prefer the CLI signature when present.
            //
            $isText = preg_match( '/^\s*(?:phpinfo\(\)|PHP Version =>)/', $data );
            $isHtml = !$isText && stripos( $data, '<tr' ) !== false;

            return self::indexSettings( $isHtml ? self::htmlRows( $data ) : self::textRows( $data ) );
        }

        catch ( RuntimeException $error )
        {
            throw new RuntimeException( "$label input: " . $error->getMessage(), 0, $error );
        }
    }

    // Exclude request data even when a server puts it between configuration tables.
    //
    private static function excludedSection( string $section ): bool
    {

        return in_array( strtolower( $section ), [
            'environment', 'php variables', 'apache environment', 'http headers information',
            'http request headers', 'http response headers', 'php credits', 'license', 'php license',
        ], true );
    }

    // Only direct cells belong to this row. Nested tables can contain unrelated labels.
    //
    private static function htmlFields( Dom\Element $row ): array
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

        $fields = array_map( static fn( $cell ) => $cell->textContent, $cells );

        // PHP pads both cells of general information rows. Directive values can end in real spaces.
        //

        if ( count( $fields ) === 2 && str_ends_with( $fields[0], ' ' ) && str_ends_with( $fields[1], ' ' ) )
        {
            $fields[1] = substr( $fields[1], 0, -1 );
        }

        $fields[0] = trim( $fields[0] );

        return $fields;
    }

    private static function htmlRows( string $data ): Generator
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

            if ( self::excludedSection( $section ) )
            {
                continue;
            }

            $fields = self::htmlFields( $node );

            if ( $fields )
            {
                yield [ $section, ...$fields ];
            }
        }
    }

    // Iterate without allocating a second copy of every line in a large CLI snapshot.
    //
    private static function snapshotLines( string $data ): Generator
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

            yield rtrim( substr( $data, $start, $end - $start ), "\r" );
            $start = $end + 1;
        }
    }

    private static function textRows( string $data ): Generator
    {
        $signature = '/^(phpinfo\(\)|PHP Version => .+|Directive => Local Value => Master Value)\r?$/m';

        if ( !preg_match( $signature, $data ) )
        {
            throw new RuntimeException( 'Expected php -i text or a saved phpinfo() page.' );
        }

        $section = 'General';
        $columns = 2;

        foreach ( self::snapshotLines( $data ) as $line )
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

                if ( self::excludedSection( $section ) )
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

            $heading = trim( $line );

            if ( in_array( $heading, [ 'Environment', 'PHP Variables', 'PHP Credits', 'PHP License' ], true ) )
            {
                break;
            }

            // Features is a cURL table subheading. It does not start another module.
            //

            if ( $section === 'curl' && $heading === 'Features' )
            {
                continue;
            }

            // Ignore prose such as the credits inside Phar, where a sentence precedes the directives.
            //

            if ( !str_ends_with( $heading, '.' ) && preg_match( '/^\w[\w .+-]{0,79}$/D', $heading ) )
            {
                $section = $heading;
                $columns = 2;
            }
        }
    }

    // Build the same lookup keys for CLI and HTML input, independent of module order.
    //
    private static function indexSettings( iterable $rows ): array
    {
        $values = [];
        $seen = [];

        foreach ( $rows as $row )
        {
            [ $section, $name, $local ] = $row;

            // Section names are repeated in each lookup key and in every reported row.
            //

            if ( strlen( $section ) > 256 )
            {
                throw new RuntimeException( 'Unexpectedly long phpinfo() section name.' );
            }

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

            if ( count( $values ) > self::MAX_VALUES )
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

    private static function differences( array $before, array $after, bool $all ): array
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

            if ( preg_match( self::SENSITIVE_SETTING, $name ) )
            {
                $left = $left === null ? null : '[redacted]';
                $right = $right === null ? null : '[redacted]';
            }

            $rows[] = compact( 'section', 'name', 'scope', 'occurrence', 'status' )
                + [ 'before' => $left, 'after' => $right ];
        }

        return [ 'differences' => $changes, 'rows' => $rows ];
    }
}
