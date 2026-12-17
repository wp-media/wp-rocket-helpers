<?php
/**
 * Builds manifest.json for the WP Rocket Helpers Hub from the wp-rocket-helpers repository.
 *
 * One manifest entry is created per ZIP file found in the repository, because the ZIP is what
 * actually gets installed. Metadata is read from the main plugin file inside the ZIP.
 *
 * Usage:
 *   php bin/build-manifest.php [--repo-dir=.] [--out=manifest.json] [--report=manifest-report.md]
 *                              [--commit=<sha>] [--repo=wp-media/wp-rocket-helpers]
 *                              [--overrides=manifest-overrides.json] [--strict]
 *
 * Exit codes: 0 = manifest written, 1 = fatal error, 2 = --strict and at least one problem found.
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

if ( ! class_exists( 'ZipArchive' ) ) {
	fwrite( STDERR, "The PHP zip extension is required.\n" );
	exit( 1 );
}

const MANIFEST_SCHEMA = 1;

const CATEGORY_LABELS = [
	'cache'             => 'Cache',
	'compatibility'     => 'Compatibility',
	'htaccess'          => '.htaccess',
	'lazyload'          => 'LazyLoad',
	'preload'           => 'Preload',
	'priority-elements' => 'Priority Elements',
	'rucss'             => 'Remove Unused CSS',
	'static-files'      => 'CSS & JavaScript',
	'various'           => 'Various',
	'experimental'      => 'Experimental',
	'deprecated'        => 'Deprecated',
];

/** Top-level folders that never contain installable helpers. */
const IGNORED_TOP_LEVEL = [ '_wp-rocket-helper-plugin', '.git', '.github', 'bin', 'node_modules', 'vendor' ];

/** Comment markers telling the user that the code must be edited before the helper does anything useful. */
const NEEDS_EDITING_PATTERN = '~(?:start|stop|end)[ _]editing|edit[ /](?:this|here|these|replace)|uncomment|example\.com|replace\b[^\n]{0,60}\bwith your~i';

$options = getopt( '', [ 'repo-dir::', 'out::', 'report::', 'commit::', 'repo::', 'overrides::', 'strict' ] );

$repo_dir = realpath( $options['repo-dir'] ?? '.' );
if ( false === $repo_dir || ! is_dir( $repo_dir ) ) {
	fwrite( STDERR, "Repository directory not found.\n" );
	exit( 1 );
}

$out_file       = $options['out'] ?? $repo_dir . '/manifest.json';
$report_file    = $options['report'] ?? '';
$repo_name      = $options['repo'] ?? ( getenv( 'GITHUB_REPOSITORY' ) ?: 'wp-media/wp-rocket-helpers' );
$overrides_file = $options['overrides'] ?? $repo_dir . '/manifest-overrides.json';
$strict         = isset( $options['strict'] );
$commit         = $options['commit'] ?? ( getenv( 'GITHUB_SHA' ) ?: detect_commit( $repo_dir ) );

if ( ! preg_match( '~^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$~', $repo_name ) ) {
	fwrite( STDERR, "Invalid --repo value.\n" );
	exit( 1 );
}

if ( ! preg_match( '~^[0-9a-f]{40}$~', (string) $commit ) ) {
	fwrite( STDERR, "Could not determine the commit SHA. Pass --commit=<40 character sha>.\n" );
	exit( 1 );
}

$overrides = [];
if ( is_file( $overrides_file ) ) {
	$overrides = json_decode( (string) file_get_contents( $overrides_file ), true );
	if ( ! is_array( $overrides ) ) {
		fwrite( STDERR, "Overrides file is not valid JSON: {$overrides_file}\n" );
		exit( 1 );
	}
	unset( $overrides['_comment'] );
}

$problems = [];
$helpers  = [];
$seen     = [];

$zip_files = find_zip_files( $repo_dir );

// Non-deprecated helpers first, and a ZIP stored inside its own folder wins over a stray copy next to it.
usort(
	$zip_files,
	static function ( $a, $b ) {
		$rank = static function ( $path ) {
			return [
				0 === strpos( $path, '_deprecated/' ) ? 1 : 0,
				basename( dirname( $path ) ) === basename( $path, '.zip' ) ? 0 : 1,
				$path,
			];
		};

		return $rank( $a ) <=> $rank( $b );
	}
);

foreach ( $zip_files as $relative_zip ) {
	$segments = explode( '/', $relative_zip );
	$top      = $segments[0];
	$slug     = basename( $relative_zip, '.zip' );

	if ( in_array( $top, IGNORED_TOP_LEVEL, true ) || 1 === count( $segments ) ) {
		continue;
	}

	if ( ! preg_match( '~^[A-Za-z0-9._-]+$~', $slug ) ) {
		$problems[] = [ $relative_zip, 'ZIP file name contains unsupported characters; skipped.' ];
		continue;
	}

	$status   = 'active';
	$category = $top;
	if ( '_deprecated' === $top ) {
		$status   = 'deprecated';
		$category = 'deprecated';
	} elseif ( '_experimental' === $top ) {
		$status   = 'experimental';
		$category = 'experimental';
	}

	$inspection = inspect_zip( $repo_dir . '/' . $relative_zip, $slug );
	if ( isset( $inspection['error'] ) ) {
		$problems[] = [ $relative_zip, $inspection['error'] . ' Skipped.' ];
		continue;
	}

	foreach ( $inspection['warnings'] as $warning ) {
		$problems[] = [ $relative_zip, $warning ];
	}

	// The PHP file kept next to the ZIP is what people review on GitHub: it must match the ZIP.
	$source_dir = dirname( $repo_dir . '/' . $relative_zip );
	$candidates = [
		$source_dir . '/' . $inspection['main_basename'],
		$source_dir . '/' . $slug . '/' . $inspection['main_basename'],
	];
	$reviewable = null;
	foreach ( $candidates as $candidate ) {
		if ( is_file( $candidate ) ) {
			$reviewable = $candidate;
			break;
		}
	}
	if ( null === $reviewable ) {
		$problems[] = [ $relative_zip, 'No PHP file next to the ZIP to review the code on GitHub.' ];
	} elseif ( normalize_code( (string) file_get_contents( $reviewable ) ) !== normalize_code( $inspection['main_code'] ) ) {
		$problems[] = [ $relative_zip, 'ZIP is out of date: its main PHP file differs from the one in the folder.' ];
	}

	$id = $slug;
	if ( isset( $seen[ $id ] ) ) {
		if ( 'deprecated' !== $status ) {
			// Two installable helpers cannot share a slug: they would unpack into the same plugin folder.
			$problems[] = [ $relative_zip, "Duplicate ZIP: \"{$slug}\" is already provided by another ZIP. Skipped." ];
			continue;
		}
		$id = $slug . '--deprecated';
	}
	if ( isset( $seen[ $id ] ) ) {
		$problems[] = [ $relative_zip, "Duplicate ZIP: \"{$id}\" is already provided by another ZIP. Skipped." ];
		continue;
	}
	$seen[ $id ] = $status;

	// A ZIP stored next to its folder (instead of inside it) still points to that folder for code review.
	$helper_path = dirname( $relative_zip );
	if ( basename( $helper_path ) !== $slug && is_dir( $repo_dir . '/' . $helper_path . '/' . $slug ) ) {
		$helper_path .= '/' . $slug;
	}

	$readme_text = $inspection['readme'];
	if ( '' === $readme_text && is_file( $source_dir . '/README.md' ) ) {
		$readme_text = (string) file_get_contents( $source_dir . '/README.md' );
	}
	$tested = parse_last_tested( $readme_text );

	$headers = $inspection['headers'];
	$name    = $headers['name'];

	if ( 'deprecated' !== $status && ! preg_match( '~^WP Rocket \| ~', $name ) ) {
		$problems[] = [ $relative_zip, "Plugin Name \"{$name}\" does not follow the \"WP Rocket | …\" convention." ];
	}
	if ( 'deprecated' !== $status && '' === $headers['description'] ) {
		$problems[] = [ $relative_zip, 'Plugin header has no Description.' ];
	}
	if ( 'deprecated' !== $status && '' === $tested['wp_rocket'] ) {
		$problems[] = [ $relative_zip, 'README has no "Last tested with" WP Rocket version.' ];
	}

	$helper = [
		'slug'             => $id,
		'name'             => $name,
		'title'            => clean_title( $name ),
		'description'      => $headers['description'],
		'version'          => $headers['version'],
		'category'         => $category,
		'status'           => $status,
		'path'             => $helper_path,
		'plugin_file'      => $inspection['install_dir'] . '/' . $inspection['main_basename'],
		'zip_url'          => 'https://raw.githubusercontent.com/' . $repo_name . '/' . $commit . '/' . encode_path( $relative_zip ),
		'sha256'           => hash_file( 'sha256', $repo_dir . '/' . $relative_zip ),
		'size'             => filesize( $repo_dir . '/' . $relative_zip ),
		'source_url'       => 'https://github.com/' . $repo_name . '/tree/' . $commit . '/' . encode_path( $helper_path ),
		'needs_editing'    => (bool) preg_match( NEEDS_EDITING_PATTERN, $inspection['all_code'] ),
		'tested_wp_rocket' => $tested['wp_rocket'],
		'tested_wordpress' => $tested['wordpress'],
		'conflicts'        => [],
	];

	$helpers[ $id ] = $helper;
}

// Hand-maintained overrides: conflicts, wording fixes, forcing or clearing the "needs editing" flag, hiding.
$overridable = [ 'title', 'description', 'needs_editing', 'conflicts', 'hidden', 'tested_wp_rocket', 'tested_wordpress' ];
foreach ( $overrides as $slug => $values ) {
	if ( ! isset( $helpers[ $slug ] ) ) {
		$problems[] = [ 'manifest-overrides.json', "Unknown helper \"{$slug}\"." ];
		continue;
	}
	if ( ! is_array( $values ) ) {
		continue;
	}
	foreach ( $values as $key => $value ) {
		if ( ! in_array( $key, $overridable, true ) ) {
			$problems[] = [ 'manifest-overrides.json', "Unsupported key \"{$key}\" for \"{$slug}\"." ];
			continue;
		}
		$helpers[ $slug ][ $key ] = $value;
	}
}

// Conflicts are symmetrical: declaring A conflicts with B is enough.
foreach ( $helpers as $slug => $helper ) {
	$conflicts = [];
	foreach ( (array) $helper['conflicts'] as $other ) {
		if ( ! is_string( $other ) || ! isset( $helpers[ $other ] ) || $other === $slug ) {
			$problems[] = [ 'manifest-overrides.json', "\"{$slug}\" declares a conflict with an unknown helper." ];
			continue;
		}
		$conflicts[] = $other;
	}
	$helpers[ $slug ]['conflicts'] = $conflicts;
}
foreach ( $helpers as $slug => $helper ) {
	foreach ( $helper['conflicts'] as $other ) {
		if ( ! in_array( $slug, $helpers[ $other ]['conflicts'], true ) ) {
			$helpers[ $other ]['conflicts'][] = $slug;
		}
	}
}

$helpers = array_values(
	array_filter(
		$helpers,
		static function ( $helper ) {
			return empty( $helper['hidden'] );
		}
	)
);
foreach ( $helpers as &$helper ) {
	unset( $helper['hidden'] );
	sort( $helper['conflicts'] );
}
unset( $helper );

usort(
	$helpers,
	static function ( $a, $b ) {
		return [ $a['category'], strtolower( $a['title'] ), $a['slug'] ] <=> [ $b['category'], strtolower( $b['title'] ), $b['slug'] ];
	}
);

$used_categories = [];
foreach ( CATEGORY_LABELS as $key => $label ) {
	foreach ( $helpers as $helper ) {
		if ( $helper['category'] === $key ) {
			$used_categories[ $key ] = $label;
			break;
		}
	}
}
foreach ( $helpers as $helper ) {
	if ( ! isset( $used_categories[ $helper['category'] ] ) ) {
		$used_categories[ $helper['category'] ] = ucwords( str_replace( '-', ' ', $helper['category'] ) );
		$problems[] = [ $helper['path'], "Category \"{$helper['category']}\" has no label in build-manifest.php." ];
	}
}

$manifest = [
	'schema'     => MANIFEST_SCHEMA,
	'repo'       => $repo_name,
	'commit'     => $commit,
	'categories' => $used_categories,
	'helpers'    => $helpers,
];

$json = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
if ( false === $json ) {
	fwrite( STDERR, 'Could not encode the manifest: ' . json_last_error_msg() . "\n" );
	exit( 1 );
}

if ( false === file_put_contents( $out_file, $json . "\n" ) ) {
	fwrite( STDERR, "Could not write {$out_file}\n" );
	exit( 1 );
}

// Folders that look like helpers but ship no ZIP cannot be installed from the hub.
foreach ( find_plugin_dirs_without_zip( $repo_dir ) as $dir ) {
	$problems[] = [ $dir, 'Helper has no ZIP file, so it is not listed in the hub.' ];
}

usort(
	$problems,
	static function ( $a, $b ) {
		return [ $a[1], $a[0] ] <=> [ $b[1], $b[0] ];
	}
);

if ( '' !== $report_file ) {
	$lines   = [];
	$lines[] = '# Helpers manifest report';
	$lines[] = '';
	$lines[] = sprintf( '%d helpers listed, %d things to look at. Commit `%s`.', count( $helpers ), count( $problems ), $commit );
	$lines[] = '';
	$group   = null;
	foreach ( $problems as $problem ) {
		// Group by message with the variable parts (quoted names) removed.
		$key = preg_replace( '~"[^"]*"~', '"…"', $problem[1] );
		if ( $key !== $group ) {
			$group   = $key;
			$lines[] = '';
			$lines[] = '## ' . $key;
			$lines[] = '';
		}
		$lines[] = '- `' . $problem[0] . '`' . ( $key !== $problem[1] ? ' — ' . $problem[1] : '' );
	}
	file_put_contents( $report_file, implode( "\n", $lines ) . "\n" );
}

fwrite( STDOUT, sprintf( "Manifest written: %d helpers, %d problems reported.\n", count( $helpers ), count( $problems ) ) );

exit( $strict && $problems ? 2 : 0 );

/**
 * Returns the current commit SHA of a git checkout, or an empty string.
 */
function detect_commit( string $repo_dir ): string {
	$output = [];
	$code   = 1;
	exec( 'git -C ' . escapeshellarg( $repo_dir ) . ' rev-parse HEAD 2>/dev/null', $output, $code );

	return 0 === $code && isset( $output[0] ) ? trim( $output[0] ) : '';
}

/**
 * Lists ZIP files, as paths relative to the repository root, sorted.
 *
 * @return string[]
 */
function find_zip_files( string $repo_dir ): array {
	$found    = [];
	$iterator = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $repo_dir, FilesystemIterator::SKIP_DOTS ),
			static function ( SplFileInfo $file ) {
				return '.git' !== $file->getFilename();
			}
		)
	);

	foreach ( $iterator as $file ) {
		if ( $file->isFile() && 'zip' === strtolower( $file->getExtension() ) ) {
			$found[] = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $repo_dir ) + 1 ) );
		}
	}

	sort( $found );

	return $found;
}

/**
 * Lists folders holding a plugin file but no ZIP, neither inside nor next to the folder.
 *
 * @return string[]
 */
function find_plugin_dirs_without_zip( string $repo_dir ): array {
	$found    = [];
	$iterator = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $repo_dir, FilesystemIterator::SKIP_DOTS ),
			static function ( SplFileInfo $file ) {
				return '.git' !== $file->getFilename();
			}
		)
	);

	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() || 'php' !== strtolower( $file->getExtension() ) ) {
			continue;
		}

		$relative = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $repo_dir ) + 1 ) );
		$segments = explode( '/', $relative );
		if ( count( $segments ) < 3 || in_array( $segments[0], IGNORED_TOP_LEVEL, true ) ) {
			continue;
		}

		$headers = parse_plugin_headers( (string) file_get_contents( $file->getPathname(), false, null, 0, 8192 ) );
		if ( '' === $headers['name'] ) {
			continue;
		}

		$dir = dirname( $file->getPathname() );
		if ( glob( $dir . '/*.zip' ) || is_file( $dir . '.zip' ) ) {
			continue;
		}

		$found[] = dirname( $relative );
	}

	$found = array_values( array_unique( $found ) );
	sort( $found );

	return $found;
}

/**
 * Reads what WordPress would install from a helper ZIP.
 *
 * @return array Either [ 'error' => string ] or the inspection result.
 */
function inspect_zip( string $zip_path, string $slug ): array {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_path ) ) {
		return [ 'error' => 'ZIP file cannot be opened.' ];
	}

	$entries = [];
	for ( $i = 0; $i < $zip->numFiles; $i++ ) {
		$name = $zip->getNameIndex( $i );
		if ( false === $name ) {
			continue;
		}
		$name = str_replace( '\\', '/', $name );
		// WordPress ignores macOS resource forks when unpacking.
		if ( 0 === strpos( $name, '__MACOSX/' ) ) {
			continue;
		}
		if ( false !== strpos( $name, '../' ) || 0 === strpos( $name, '/' ) ) {
			$zip->close();

			return [ 'error' => 'ZIP contains an unsafe path.' ];
		}
		$entries[] = $name;
	}

	$warnings = [];
	$roots    = [];
	foreach ( $entries as $name ) {
		$root           = explode( '/', $name )[0];
		$roots[ $root ] = ( false !== strpos( $name, '/' ) );
	}

	// Mirrors Plugin_Upgrader: a single top-level folder becomes the plugin folder, otherwise the ZIP name does.
	if ( 1 === count( $roots ) && true === reset( $roots ) ) {
		$wrapper     = (string) key( $roots );
		$prefix      = $wrapper . '/';
		$install_dir = $wrapper;
		if ( $wrapper !== $slug ) {
			$warnings[] = "Folder inside the ZIP is named \"{$wrapper}\" instead of \"{$slug}\".";
		}
	} else {
		$prefix      = '';
		$install_dir = $slug;
		$warnings[]  = 'ZIP has no wrapping folder (files sit at its root).';
	}

	if ( ! preg_match( '~^[A-Za-z0-9._-]+$~', $install_dir ) ) {
		$zip->close();

		return [ 'error' => 'Folder inside the ZIP has unsupported characters.' ];
	}

	$main_basename = '';
	$main_code     = '';
	$headers       = [];
	$all_code      = '';
	$readme        = '';
	$mains         = 0;

	foreach ( $entries as $name ) {
		if ( '' !== $prefix && 0 !== strpos( $name, $prefix ) ) {
			continue;
		}
		$inner = substr( $name, strlen( $prefix ) );
		if ( '' === $inner || '/' === substr( $inner, -1 ) ) {
			continue;
		}

		$extension = strtolower( pathinfo( $inner, PATHINFO_EXTENSION ) );
		$is_root   = false === strpos( $inner, '/' );

		if ( 'php' === $extension ) {
			$code      = to_utf8( (string) $zip->getFromName( find_original_name( $zip, $name ) ) );
			$all_code .= "\n" . $code;

			if ( $is_root ) {
				$candidate = parse_plugin_headers( $code );
				if ( '' !== $candidate['name'] ) {
					++$mains;
					// WordPress uses the first plugin file it finds, in alphabetical order.
					if ( '' === $main_basename || strcmp( $inner, $main_basename ) < 0 ) {
						$main_basename = $inner;
						$main_code     = $code;
						$headers       = $candidate;
					}
				}
			}
		} elseif ( $is_root && 'readme.md' === strtolower( $inner ) ) {
			$readme = to_utf8( (string) $zip->getFromName( find_original_name( $zip, $name ) ) );
		}
	}

	$zip->close();

	if ( '' === $main_basename ) {
		return [ 'error' => 'No PHP file with a "Plugin Name" header at the root of the plugin.' ];
	}
	if ( ! preg_match( '~^[A-Za-z0-9._-]+\.php$~', $main_basename ) ) {
		return [ 'error' => 'Main plugin file name has unsupported characters.' ];
	}
	if ( $mains > 1 ) {
		$warnings[] = 'ZIP contains more than one file with a "Plugin Name" header.';
	}

	return [
		'install_dir'   => $install_dir,
		'main_basename' => $main_basename,
		'main_code'     => $main_code,
		'all_code'      => $all_code,
		'headers'       => $headers,
		'readme'        => $readme,
		'warnings'      => $warnings,
	];
}

/**
 * Finds the entry name as stored in the archive (it may use backslashes).
 */
function find_original_name( ZipArchive $zip, string $normalized ): string {
	if ( false !== $zip->locateName( $normalized ) ) {
		return $normalized;
	}

	return str_replace( '/', '\\', $normalized );
}

/**
 * Parses the WordPress plugin header, the same way get_file_data() does (first 8 KB only).
 *
 * @return array{name:string,description:string,version:string}
 */
function parse_plugin_headers( string $code ): array {
	$code    = str_replace( "\r", "\n", substr( $code, 0, 8192 ) );
	$headers = [
		'name'        => 'Plugin Name',
		'description' => 'Description',
		'version'     => 'Version',
	];

	foreach ( $headers as $key => $label ) {
		if ( preg_match( '~^(?:[ \t]*<\?php)?[ \t/*#@]*' . preg_quote( $label, '~' ) . ':(.*)$~mi', $code, $match ) ) {
			$value           = trim( (string) preg_replace( '~\s*(?:\*/|\?>).*~', '', $match[1] ) );
			$headers[ $key ] = clean_text( $value );
		} else {
			$headers[ $key ] = '';
		}
	}

	return $headers;
}

/**
 * Reads the "Last tested with" section of a helper README.
 *
 * @return array{wp_rocket:string,wordpress:string}
 */
function parse_last_tested( string $readme ): array {
	$tested = [
		'wp_rocket' => '',
		'wordpress' => '',
	];

	$position = stripos( $readme, 'last tested with' );
	if ( false === $position ) {
		return $tested;
	}

	$section = substr( $readme, $position, 400 );

	if ( preg_match( '~WP[ -]?Rocket\s+v?(\d+(?:\.\d+|\.x){0,3})~i', $section, $match ) ) {
		$tested['wp_rocket'] = $match[1];
	}
	if ( preg_match( '~WordPress\s+v?(\d+(?:\.\d+|\.x){0,3})~i', $section, $match ) ) {
		$tested['wordpress'] = $match[1];
	}

	return $tested;
}

/**
 * Removes the "WP Rocket | " style prefix so the hub can show a short title.
 */
function clean_title( string $name ): string {
	$title = (string) preg_replace( '~^\s*(?:WP Rocket(?: Helper(?: Plugin)?)?|WPR)\s*(?:\||:|-|–|—)\s*~iu', '', $name );
	$title = rtrim( trim( $title ), '.' );

	return '' === $title ? $name : $title;
}

/**
 * Normalizes text taken from plugin headers.
 */
function clean_text( string $text ): string {
	$text = to_utf8( $text );
	$text = strip_tags( $text );
	$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

	return trim( (string) preg_replace( '~\s+~u', ' ', $text ) );
}

/**
 * Converts legacy Windows-1252 content to UTF-8 so the manifest is always valid JSON.
 */
function to_utf8( string $text ): string {
	if ( 0 === strncmp( $text, "\xEF\xBB\xBF", 3 ) ) {
		$text = substr( $text, 3 );
	}

	if ( preg_match( '~~u', $text ) ) {
		return $text;
	}

	$converted = function_exists( 'iconv' ) ? @iconv( 'Windows-1252', 'UTF-8//IGNORE', $text ) : false;

	return false === $converted ? (string) preg_replace( '~[^\x09\x0A\x0D\x20-\x7E]~', '', $text ) : $converted;
}

/**
 * Makes code comparable regardless of line endings, BOM, trailing whitespace and blank lines.
 */
function normalize_code( string $code ): string {
	$code = to_utf8( $code );
	$code = str_replace( [ "\r\n", "\r" ], "\n", $code );
	$code = (string) preg_replace( '~[ \t]+$~m', '', $code );
	$code = (string) preg_replace( '~\n{2,}~', "\n", $code );

	return trim( $code );
}

/**
 * URL-encodes each segment of a repository path.
 */
function encode_path( string $path ): string {
	return implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
}
