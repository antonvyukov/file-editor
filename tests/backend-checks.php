<?php
define( 'ABSPATH', __DIR__ . '/' );

require dirname( __DIR__ ) . '/includes/class-flmngr-security.php';
require dirname( __DIR__ ) . '/includes/class-flmngr-backend.php';

function check_backend( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

$backend = new FILE_EDITOR_Backend( new FILE_EDITOR_Security() );
$class   = new ReflectionClass( $backend );
$range   = $class->getMethod( 'parse_byte_range' );
$range->setAccessible( true );

check_backend( array( 0, 9 ) === $range->invoke( $backend, 'bytes=0-', 10 ), 'Open-ended ranges should reach end of file.' );
check_backend( array( 2, 5 ) === $range->invoke( $backend, 'bytes=2-5', 10 ), 'Explicit ranges should preserve requested bounds.' );
check_backend( array( 7, 9 ) === $range->invoke( $backend, 'bytes=-3', 10 ), 'Suffix ranges should return the requested tail.' );
check_backend( false === $range->invoke( $backend, 'bytes=10-', 10 ), 'Ranges starting at EOF should be unsatisfiable.' );
check_backend( false === $range->invoke( $backend, 'bytes=-0', 10 ), 'A zero-length suffix should be unsatisfiable.' );
check_backend( false === $range->invoke( $backend, 'bytes=0-1,3-4', 10 ), 'Multiple ranges should be rejected rather than falling back to a full response.' );
check_backend( false === $range->invoke( $backend, 'invalid', 10 ), 'Malformed ranges should be rejected rather than falling back to a full response.' );
check_backend( false === $range->invoke( $backend, 'bytes=0-', 0 ), 'Empty files cannot satisfy a byte range.' );

$disposition = $class->getMethod( 'attachment_disposition' );
$disposition->setAccessible( true );
$header = $disposition->invoke( $backend, 'файл name.txt' );
check_backend( false !== strpos( $header, 'filename="' . preg_replace( '/[^A-Za-z0-9._-]/', '_', 'файл name.txt' ) . '"' ), 'Download header should include an ASCII fallback filename.' );
check_backend( false !== strpos( $header, "filename*=UTF-8''" . rawurlencode( 'файл name.txt' ) ), 'Download header should include the UTF-8 filename.' );

$duplicate_name = $class->getMethod( 'build_duplicate_name' );
$duplicate_name->setAccessible( true );
check_backend( 'file-copy.php' === $duplicate_name->invoke( $backend, 'file.php', false ), 'Duplicate suffix should be inserted before the file extension.' );
check_backend( 'folder-copy' === $duplicate_name->invoke( $backend, 'folder', true ), 'Duplicate suffix should be appended to folder names.' );
check_backend( '.env-copy' === $duplicate_name->invoke( $backend, '.env', false ), 'Extensionless dotfiles should have the suffix appended.' );

echo "Backend checks passed.\n";
