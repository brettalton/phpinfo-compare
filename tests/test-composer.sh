#!/bin/sh
set -eu

# Install a copy so missing package files or broken relative paths fail here.
#
project=$( CDPATH='' cd -P "$( dirname "$0" )/.." && pwd -P )
work=$( mktemp -d "${TMPDIR:-/tmp}/composer app.XXXXXXXX" )
trap 'rm -rf "$work"' EXIT
cd "$work"

unset COMPOSER COMPOSER_BIN_DIR COMPOSER_VENDOR_DIR
export COMPOSER_HOME="$work/.composer" COMPOSER_ROOT_VERSION=1.0.0
export COMPOSER_DISABLE_NETWORK=1 COMPOSER_MIRROR_PATH_REPOS=1 COMPOSER_NO_INTERACTION=1
printf '%s\n' '{"name":"example/app","repositories":[{"packagist.org":false}]}' > composer.json
composer --no-plugins config repositories.local path "$project"
composer --no-plugins --no-scripts require --dev 'brettalton/phpinfo-compare:*@dev'

# A build using either command should get the same report as an application using PSR-4.
#
cp "$project/tests/fixtures/before.txt" "$project/tests/fixtures/after.html" .
vendor/bin/phpinfo-compare --exit-zero --format=json before.txt - < after.html > report.json
vendor/bin/compare.php --exit-zero --format=json before.txt after.html > legacy.json
cmp report.json legacy.json

php <<'PHP'
<?php
use PhpInfoCompare\Comparator;

require 'vendor/autoload.php';

$report = Comparator::compare( file_get_contents( 'before.txt' ), file_get_contents( 'after.html' ) );
$cli = json_decode( file_get_contents( 'report.json' ), true, flags: JSON_THROW_ON_ERROR );

if ( $report['differences'] !== 4 || $report !== $cli )
{
    throw new RuntimeException( 'The Composer commands and library must agree on the four changes.' );
}
PHP

printf '%s\n' 'Composer autoload and both installed commands passed.'
