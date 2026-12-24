# phpinfo-compare

Find configuration changes between two PHP installations. Compare saved
`phpinfo()` HTML pages, `php -i` text files or one of each. Get a short
terminal diff, a side-by-side HTML report or JSON for an automated check.

Run `compare.php` on PHP 8.4+ or call `PhpInfoCompare\Comparator` directly
from an application. HTML **input** uses the native DOM extension (usually
packaged as `php-xml` on Linux). No framework, third-party PHP packages,
cURL or web server are required.

## Try it

Clone the repository and run the example from its directory.

```sh
php compare.php tests/fixtures/before.txt tests/fixtures/after.html
```

The sample has four differences, so the command exits with status 1.

```text
4 differences
changed "Core / memory_limit (local)"  before="128M"  after="256M"
changed "Core / upload_max_filesize (master)"  before="2M"  after="8M"
added "example / new flag (local)"  before=(absent)  after="no value"
removed "example / obsolete (local)"  before="no value"  after=(absent)
```

## Diagnose an upload limit

An upload works in staging but fails in production. To reproduce a configuration
change on one machine, run these commands from the repository root. The `-d`
options apply only to those PHP processes. Your `php.ini` stays untouched.

```sh
snapshots=$( mktemp -d )
php -d upload_max_filesize=2M -r 'phpinfo( INFO_CONFIGURATION );' > "$snapshots/before.txt"
php -d upload_max_filesize=8M -r 'phpinfo( INFO_CONFIGURATION );' |
    ./compare.php --exit-zero "$snapshots/before.txt" -
```

```text
2 differences
changed "PHP Core / upload_max_filesize (local)"  before="2M"  after="8M"
changed "PHP Core / upload_max_filesize (master)"  before="2M"  after="8M"
```

One directive changed in two places. The local value is effective for this
request. The master value is the startup default. For an actual website,
compare private snapshots from the two web runtimes, which may load different
configuration files from the CLI. Also check `post_max_size` for the whole
request. Keep snapshots private and remove them when finished.

### Check the fix in a build

Use the same shell and the original snapshot. A build that requires matching
settings can keep the default exit codes. This run reproduces the original
limit and shows the status returned to the caller.

```sh
compare_exit=0
php -d upload_max_filesize=2M -r 'phpinfo( INFO_CONFIGURATION );' |
    ./compare.php "$snapshots/before.txt" - || compare_exit=$?
printf 'Exit status %s\n' "$compare_exit"
```

```text
0 differences
Exit status 0
```

Repeating the 8M comparison without `--exit-zero` returns 1. A missing or
invalid snapshot returns 2. A build can handle those outcomes separately.

## Use it in a PHP application

The [comparator](src/Comparator.php) takes two strings containing snapshot
**contents**. It returns an array with the same fields as the JSON report.
It never opens paths or URLs, reads stdin, prints output or exits. Catch
`RuntimeException` to handle an unreadable snapshot in your own application.

This example prints a concise change list for a deployment log without
printing the setting values. Run the block from the repository root.

```sh
php <<'PHP'
<?php
use PhpInfoCompare\Comparator;

require_once __DIR__ . '/src/Comparator.php';

$before = file_get_contents( __DIR__ . '/tests/fixtures/before.txt' );
$after = file_get_contents( __DIR__ . '/tests/fixtures/after.html' );
$report = Comparator::compare( $before, $after );

foreach ( $report['rows'] as $row )
{
    printf( "%s %s (%s)\n", $row['status'], $row['name'], $row['scope'] );
}
PHP
```

```text
changed memory_limit (local)
changed upload_max_filesize (master)
added new flag (local)
removed obsolete (local)
```

Pass `all: true` as the third argument to include matches.

### Install with Composer

For a build check, run these commands in the application that owns your
`composer.json`. This installs the package directly from GitHub.

```sh
composer config repositories.phpinfo-compare vcs https://github.com/brettalton/phpinfo-compare.git
composer require --dev brettalton/phpinfo-compare:dev-master
```

Commit `composer.lock` to pin the revision. Omit `--dev` if the application
needs the comparator in production. With Composer's autoloader already
loaded, omit the `require_once` above and call
`\PhpInfoCompare\Comparator::compare( $before, $after )` with the two strings.

Save a JSON report from two snapshot files in the application directory.

```sh
vendor/bin/phpinfo-compare --exit-zero --format=json before.txt after.txt > comparison.json
```

With a custom binary directory, use `composer exec -- phpinfo-compare` in
place of `vendor/bin/phpinfo-compare`. Existing scripts can keep using
`vendor/bin/compare.php`. In a checkout of this repository, run
`./bin/phpinfo-compare` or `php compare.php` directly.

## Compare your installations

Use a private working directory. Run the following on each machine, choosing
a different filename for each snapshot. The selected flags omit environment
variables, request data and credits at capture time.

```sh
umask 077
php -r 'phpinfo( INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES );' > before.txt
```

Bring both files to one machine and run any of these commands.

```sh
php compare.php before.txt after.txt
php compare.php --format=html --all before.txt after.txt > comparison.html
php compare.php --format=json before.txt after.txt > comparison.json
php -i | php compare.php before.txt -
```

Open the HTML file locally. The report contains no scripts or external
assets. Use `--all` with any format to include identical values. Use `--`
before filenames starting with a dash. Only one input can be `-`.

A CLI snapshot describes the CLI installation. To diagnose a web request,
use saved HTML from the relevant PHP-FPM or Apache environment. Compare
like environments when possible. Enabling a public phpinfo page can expose
sensitive information.

### Pipelines and unattended jobs

On Linux and macOS you can run `./compare.php` directly with PHP on your
`PATH`. Only the report goes to stdout. Errors go to stderr. This example
captures the current CLI settings in memory and saves a JSON report even
when the settings differ.

```sh
umask 077
php -r 'phpinfo( INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES );' |
    ./compare.php --exit-zero --format=json before.txt - > comparison.json
```

Use `--exit-zero` in a `set -e` script that needs to process differences.
It changes status 1 to 0 and leaves errors at 2. To fail a check on drift,
keep the default and inspect the command's status before processing the file.
Shell pipelines normally return the last command's status. Use `pipefail`
where available, or capture each step separately when both statuses matter.

### Existing HTTPS endpoints

Prefer saved files. To read an existing trusted endpoint directly, enable
HTTPS explicitly. PHP needs OpenSSL and `allow_url_fopen` for this option.

```sh
php compare.php --https before.html https://example.invalid/private/phpinfo
```

The reader checks TLS, expects HTTP 200, uses a 10-second stream timeout
and refuses redirects, plain HTTP and embedded login credentials. For
authenticated sources, save the response with your usual authenticated
client or pipe it through stdin. Avoid secrets in URLs and shell history.

## Reading the results

| Status | Meaning |
| --- | --- |
| 0 | Parsed settings match |
| 1 | One or more settings differ |
| 2 | Usage, input or report error |

Rows match by section, setting, local or master scope and occurrence
within the same label. Reordering different settings has no effect.
Two-column rows use the local scope. Each changed scope counts separately.
JSON contains `differences` and `rows`. An absent value is JSON `null`.
An empty string, `"0"` and PHP's `"no value"` remain distinct.
Each row includes `section`, `name`, `scope`, `occurrence` (starting at 1),
`status` (`added`, `removed`, `changed` or `equal`), `before` and `after`.

The parser reads standard English phpinfo tables and single-line
`key => value` rows. Custom templates, multiline values and values containing
the CLI delimiter can be ambiguous. Use HTML for those cases. Inputs must
be UTF-8, at most 8 MiB and at most 20,000 comparable values each. Section
names are limited to 256 bytes.

Environment, request-variable and credit sections are skipped. Common
sensitive names such as passwords, tokens and session storage paths are
masked **after** comparison. Changes still count. Other rows can reveal
hosts, paths and secrets. Review all snapshots and reports before sharing.
Keep them outside your web root and version control.

## Upgrading and testing

Keep `compare.php` and `src/Comparator.php` together with the directory
structure intact. Pass the two sources as arguments. There are no URLs or
credentials to edit in the file. Direct web requests to the CLI return 404.
The old example export has been replaced by small synthetic fixtures.

From this repository, run `composer test` or run `php tests/test.php` and
`sh tests/test-cli.sh` directly. The suites require DOM and `proc_open` and
cover the library, CLI, pipes, redirection and upload-limit example.
`sh tests/test-composer.sh` also installs a local copy into a temporary
Composer application and compares both commands with the autoloaded class.
[GitHub Actions](https://github.com/brettalton/phpinfo-compare/actions/workflows/test.yml)
tests PHP 8.4, 8.5 and 8.6, plus Ubuntu's own PHP packages on 26.04 LTS
and 26.10 for x86-64 and ARM64.

See the [PHP manual](https://www.php.net/manual/en/function.phpinfo.php)
for capture flags and [LICENSE](LICENSE) for the GPL terms.
