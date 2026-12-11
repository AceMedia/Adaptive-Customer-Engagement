<?php
/**
 * The shared Ace AI library must be byte for byte the copy described by its MANIFEST.json, in every plugin
 * that carries it. Update the canonical copy, then run bin/sync-shared-ai.py there; never edit a copy in place.
 */
$dir = dirname( __DIR__ ) . '/includes/shared-ai';
$manifest = json_decode( (string) file_get_contents( $dir . '/MANIFEST.json' ), true );
$fail = function ( $m ) { fwrite( STDERR, "FAIL $m\n" ); exit( 1 ); };
if ( ! is_array( $manifest ) || empty( $manifest['files'] ) ) { $fail( 'includes/shared-ai/MANIFEST.json is missing or unreadable' ); }
$on_disk = array_map( 'basename', glob( $dir . '/*.php' ) );
sort( $on_disk );
$listed = array_keys( $manifest['files'] );
sort( $listed );
if ( $on_disk !== $listed ) { $fail( 'library files differ from the manifest: ' . implode( ', ', array_diff( $on_disk, $listed ) + array_diff( $listed, $on_disk ) ) ); }
foreach ( $manifest['files'] as $name => $hash ) {
	if ( hash_file( 'sha256', $dir . '/' . $name ) !== $hash ) { $fail( "$name differs from the shared library $manifest[version]; sync it from the canonical copy" ); }
}
if ( ! preg_match( "/\\\$GLOBALS\\['acemedia_ai_bundles'\\]\\['" . preg_quote( $manifest['version'], '/' ) . "'\\]/", (string) file_get_contents( $dir . '/bootstrap.php' ) ) ) { $fail( 'bootstrap.php does not register version ' . $manifest['version'] ); }
echo 'PASS shared AI library ' . $manifest['version'] . ' matches its manifest (' . count( $manifest['files'] ) . " files)\n";
