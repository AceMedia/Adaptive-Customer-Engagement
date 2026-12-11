<?php
/**
 * Regression: SQL must never compare a DATETIME column with an empty string.
 * MySQL logs "Incorrect DATETIME value: ''" for that (seen on the chats due-follow-up count).
 * Run: php tests/datetime-empty-compare-test.php
 */
$root    = dirname( __DIR__ );
$schema  = (string) file_get_contents( $root . '/includes/Database/Schema.php' );
preg_match_all( '/^\s*(\w+)\s+(?:DATETIME|DATE|TIMESTAMP)\b/mi', $schema, $m );
$columns = array_unique( $m[1] );
if ( ! in_array( 'follow_up_at', $columns, true ) ) {
	fwrite( STDERR, "FAIL could not read DATETIME columns from Schema.php\n" );
	exit( 1 );
}
$bad = array();
$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	if ( 'php' !== $file->getExtension() || false !== strpos( $file->getPathname(), '/shared-ai/' ) ) {
		continue;
	}
	foreach ( file( $file->getPathname() ) as $n => $line ) {
		foreach ( $columns as $col ) {
			// SQL only: a PHP assignment is "$col = ''", SQL is "alias.col != ''" or "col = ''" inside a string.
			if ( preg_match( '/(?<![$\w])(?:\w+\.)?' . preg_quote( $col, '/' ) . '\s*(?:!=|<>|=)\s*(?:\\\\?[\'"]){2}/', $line ) ) {
				$bad[] = substr( $file->getPathname(), strlen( $root ) + 1 ) . ':' . ( $n + 1 ) . " {$col}";
			}
		}
	}
}
$repo = (string) file_get_contents( $root . '/includes/Database/Repositories/ChatConversationRepository.php' );
if ( false === strpos( $repo, "cc.follow_up_at > '1000-01-01 00:00:00'" ) ) {
	$bad[] = 'ChatConversationRepository due_only filter lost its zero-date guard';
}
if ( $bad ) {
	fwrite( STDERR, "FAIL\n" . implode( "\n", $bad ) . "\n" );
	exit( 1 );
}
echo 'PASS ', count( $columns ), " DATETIME columns, no empty-string comparisons\n";
