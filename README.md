# phpinfo-compare

Find configuration changes between two PHP installations. Compare saved
`phpinfo()` HTML pages, `php -i` text files or one of each. Get a short
terminal diff, a side-by-side HTML report or JSON for an automated check.

One file, `compare.php`, runs on the PHP 8.4+ command line. HTML **input**
uses the native DOM extension (usually packaged as `php-xml` on Linux).
No Composer packages, cURL or web server are required.

## Try it

Download the repository as a ZIP or clone it. In its directory, run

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

## Compare your installations

Use a private working directory. Run the following on each machine, choosing
a different filename for each snapshot. The selected flags omit environment
variables, request data and credits at capture time.

```sh
umask 077
php -r 'phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES);' > before.txt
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

The parser reads standard English phpinfo tables and single-line
`key => value` rows. Custom templates, multiline values and values containing
the CLI delimiter can be ambiguous. Use HTML for those cases. Inputs must
be UTF-8, at most 8 MiB and at most 20,000 comparable values each.

Environment, request-variable and credit sections are skipped. Common
sensitive names such as passwords, tokens and session storage paths are
masked **after** comparison. Changes still count. Other rows can reveal
hosts, paths and secrets. Review all snapshots and reports before sharing.
Keep them outside your web root and version control.

## Upgrading and testing

Replace the old script and pass the two sources as arguments. There are
no URLs or credentials to edit in the file. Web requests return 404.
The old example export has been replaced by small synthetic fixtures.

Run `php tests/test.php` for the offline suite. It requires DOM and
`proc_open`. See the [PHP manual](https://www.php.net/manual/en/function.phpinfo.php)
for capture flags and [LICENSE](LICENSE) for the GPL terms.
