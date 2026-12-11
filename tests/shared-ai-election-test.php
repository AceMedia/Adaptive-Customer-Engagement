<?php
/**
 * Two plugins carrying the shared AI library must elect the newest copy in either load order, both as source
 * and as the release ZIP builds it (source-only blocks removed). Runs tests/shared-ai-bundle-election.php per case.
 */
$root = dirname( __DIR__ );
$tmp = sys_get_temp_dir() . '/acemedia-ai-election-' . getmypid();
$copy = function ( $to, $strip ) use ( $root ) {
	@mkdir( $to . '/shared-ai', 0777, true );
	foreach ( glob( $root . '/includes/shared-ai/*' ) as $file ) {
		$data = file_get_contents( $file );
		if ( $strip ) { $data = preg_replace( '#^[ \t]*// acecrawl-source-only:start\n.*?^[ \t]*// acecrawl-source-only:end\n#ms', '', $data ); }
		file_put_contents( $to . '/shared-ai/' . basename( $file ), $data );
	}
	return $to . '/shared-ai';
};
$dirs = array( 'source-a' => $copy( "$tmp/a", false ), 'source-b' => $copy( "$tmp/b", false ), 'release-a' => $copy( "$tmp/c", true ), 'release-b' => $copy( "$tmp/d", true ) );
$cases = array( array( 'source-a', 'source-b' ), array( 'source-b', 'source-a' ), array( 'release-a', 'release-b' ), array( 'release-b', 'release-a' ), array( 'release-a', 'source-b' ), array( 'source-b', 'release-a' ) );
$failed = 0;
foreach ( $cases as $case ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/shared-ai-bundle-election.php' ) . ' ' . escapeshellarg( $dirs[ $case[0] ] ) . ' ' . escapeshellarg( $dirs[ $case[1] ] ) . ' 2>&1';
	exec( $cmd, $out, $code );
	echo ( 0 === $code ? 'PASS ' : 'FAIL ' ) . $case[0] . ' then ' . $case[1] . "\n";
	if ( 0 !== $code ) { echo '  ' . implode( "\n  ", array_slice( $out, 0, 3 ) ) . "\n"; ++$failed; }
	$out = array();
}
exec( 'rm -rf ' . escapeshellarg( $tmp ) );
if ( $failed ) { fwrite( STDERR, "FAIL $failed election case(s)\n" ); exit( 1 ); }
echo "Shared AI election passed in every load order\n";
