#!/bin/sh

# Run from outside the checkout so neither the library nor the fixtures depend on the caller's cwd.
#
set -eu

project=$( CDPATH='' cd -P "$( dirname "$0" )/.." && pwd -P )
compare="$project/compare.php"
left="$project/tests/fixtures/before.txt"
right="$project/tests/fixtures/after.html"

work=$( mktemp -d "${TMPDIR:-/tmp}/phpinfo-compare.XXXXXXXX" )
trap 'rm -rf "$work"' EXIT
cd "$work"

test_pipeline()
{
    # Two actual pipes connect the PHP producer, the comparator and an independent JSON reader.
    #
    php -r 'fpassthru( STDIN );' < "$left" |
        "$compare" --format=json --exit-zero - "$right" 2> err |
        php -r 'exit( json_decode( stream_get_contents( STDIN ), true, flags: JSON_THROW_ON_ERROR )["differences"] === 4 ? 0 : 1 );'
    [ ! -s err ]

    # Redirection retains the comparator's own status, even in a shell with set -e.
    #
    code=0
    "$compare" --format=json "$left" - < "$right" > diff.json 2> err || code=$?
    [ "$code" -eq 1 ] && [ ! -s err ] || exit 1
    "$compare" --exit-zero --format=json "$left" "$right" > report.json
    cmp diff.json report.json
}

test_literal_paths()
{
    cp "$left" './-before file'
    "$compare" -- '-before file' "$left" < /dev/null > out 2> err
    [ ! -s err ]
    grep -qx '0 differences' out
}

test_upload_limit()
{
    # Exercise native configuration output from the running PHP build, without loading request data.
    #
    php -d upload_max_filesize=2M -r 'phpinfo( INFO_CONFIGURATION );' > before.txt
    php -d upload_max_filesize=8M -r 'phpinfo( INFO_CONFIGURATION );' |
        "$compare" --exit-zero before.txt - > out

    cmp out - <<'EXPECTED'
2 differences
changed "PHP Core / upload_max_filesize (local)"  before="2M"  after="8M"
changed "PHP Core / upload_max_filesize (master)"  before="2M"  after="8M"
EXPECTED
    cat out

    # Capture the pipeline status as a build would, including in zsh where status is read-only.
    #
    compare_exit=0
    php -d upload_max_filesize=2M -r 'phpinfo( INFO_CONFIGURATION );' |
        "$compare" before.txt - > out || compare_exit=$?
    [ "$compare_exit" -eq 0 ]
    grep -qx '0 differences' out
}

test_errors()
{
    # A report-only job still has to fail on input and output errors.
    #
    code=0
    "$compare" --exit-zero "$left" - < /dev/null > out 2> err || code=$?
    [ "$code" -eq 2 ] && [ ! -s out ] && [ -s err ] || exit 1

    if [ -c /dev/full ]
    then
        code=0
        "$compare" --exit-zero "$left" "$right" > /dev/full 2> err || code=$?
        [ "$code" -eq 2 ] && [ -s err ] || exit 1
    fi
}

test_pipeline
test_literal_paths
test_upload_limit
test_errors
printf '%s\n' 'CLI pipeline and redirection checks passed.'
