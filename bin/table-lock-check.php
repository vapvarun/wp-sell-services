<?php
/**
 * table-lock-check.php - every CREATE TABLE in a plugin or theme must be listed in audit/tables.lock.
 *
 * Standard: ~/.claude/workflows/wbcom-scope-and-schema-standard.md
 *
 * Usage:  php table-lock-check.php <plugin-dir>          check (exit 1 on drift, 2 on a wrong path: no such dir or no PHP file scanned)
 *         php table-lock-check.php <plugin-dir> --init   write audit/tables.lock from the code (first adoption only)
 *
 * The lock lists one table token per line, as written after CREATE TABLE with the prefix part
 * stripped ("lrn_courses", or "{$table}" for a variable name), plus a count when a token repeats:
 *   lrn_courses
 *   {$table} x12
 * Lines starting with # are comments. Editing the lock needs the owner's yes in the commit body.
 */

$dir  = rtrim( $argv[1] ?? '.', '/' );
$init = in_array( '--init', $argv, true );
$skip = '#/(tests?|vendor|node_modules|\.git|\.phpstan-stubs|\.[a-z-]*cache|bin|dist|build)/#';

if ( ! is_dir( $dir ) ) {
	echo "FAIL no such dir: $dir\n";
	exit( 2 );
}

$found   = array();
$scanned = 0;
$it      = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $f ) {
	$path = $f->getPathname();
	if ( 'php' !== $f->getExtension() || preg_match( $skip, substr( $path, strlen( $dir ) ) ) ) {
		continue;
	}
	++$scanned;
	$src = file_get_contents( $path );
	// Strip comments so docblocks that mention CREATE TABLE never count.
	$code = '';
	foreach ( token_get_all( $src ) as $t ) {
		if ( is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$code .= is_array( $t ) ? $t[1] : $t;
	}
	if ( ! preg_match_all( '/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"\']?([^\s(`"\']+)/i', $code, $m ) ) {
		continue;
	}
	foreach ( $m[1] as $name ) {
		// "{$wpdb->prefix}lrn_x" / "$wpdb->prefix . 'lrn_x" / "{$p}lrn_x" -> "lrn_x"; a bare variable stays as written.
		$name = preg_replace( '/^\{?\$[a-z_>\-]*prefix\}?/i', '', $name );
		$name = preg_replace( '/^\{\$[a-z_]*(prefix|pfx|p)\}/i', '', $name );
		$name = '' === $name ? '{$table}' : $name;
		$found[ $name ] = ( $found[ $name ] ?? 0 ) + 1;
	}
}
// A gate that scanned nothing has checked nothing: a wrong path must not read as "no custom tables".
if ( ! $scanned ) {
	echo "FAIL no PHP files scanned under $dir - wrong path?\n";
	exit( 2 );
}
ksort( $found );

$lock_file = "$dir/audit/tables.lock";
$render    = static function ( array $set ): string {
	$out = '';
	foreach ( $set as $n => $c ) {
		$out .= $c > 1 ? "$n x$c\n" : "$n\n";
	}
	return $out;
};

if ( $init ) {
	if ( ! is_dir( "$dir/audit" ) ) {
		mkdir( "$dir/audit", 0755, true );
	}
	file_put_contents( $lock_file, "# Allowed CREATE TABLE statements. Editing this file needs the owner's yes in the commit body.\n# Standard: wbcom-scope-and-schema-standard.md\n" . $render( $found ) );
	echo 'wrote ' . count( $found ) . " entries to $lock_file\n";
	exit( 0 );
}

if ( ! file_exists( $lock_file ) ) {
	echo $found ? 'FAIL no audit/tables.lock; ' . array_sum( $found ) . " CREATE TABLE statements found. Run with --init once, owner-approved.\n" : "OK no custom tables\n";
	exit( $found ? 1 : 0 );
}

$lock = array();
foreach ( file( $lock_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
	$line = trim( $line );
	if ( '' === $line || '#' === $line[0] ) {
		continue;
	}
	$c                = preg_match( '/^(\S+)\s+x(\d+)$/', $line, $mm ) ? (int) $mm[2] : 1;
	$lock[ $mm[1] ?? $line ] = $c;
}

$problems = array();
foreach ( $found as $n => $c ) {
	if ( ! isset( $lock[ $n ] ) ) {
		$problems[] = "new table not in lock: $n" . ( $c > 1 ? " x$c" : '' );
	} elseif ( $c > $lock[ $n ] ) {
		$problems[] = "more CREATE TABLE $n than locked ($c > {$lock[$n]})";
	}
}
foreach ( $lock as $n => $c ) {
	if ( ! isset( $found[ $n ] ) || $found[ $n ] < $c ) {
		$problems[] = "lock lists $n" . ( $c > 1 ? " x$c" : '' ) . ' but the code creates ' . ( $found[ $n ] ?? 0 ) . ' - update the lock';
	}
}

if ( $problems ) {
	echo 'FAIL table lock (' . count( $problems ) . ")\n" . implode( "\n", $problems ) . "\n";
	exit( 1 );
}
echo 'OK ' . array_sum( $found ) . " CREATE TABLE statements, all locked\n";
exit( 0 );
