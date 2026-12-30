<?php
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_CONTENT_DIR', __DIR__ );
define( 'FILE_EDITOR_PLUGIN_DIR', __DIR__ . '/' );
define( 'FILE_EDITOR_OPTION_KEY', 'file_editor_settings' );

function get_option( $key, $default = false ) {
    return array( 'root_scope' => 'uploads' );
}
function wp_parse_args( $args, $defaults ) {
    return array_merge( $defaults, (array) $args );
}
function file_editor_get_default_options() {
    return array( 'root_scope' => 'uploads', 'allowed_roles' => array() );
}
function wp_upload_dir() {
    return array( 'basedir' => sys_get_temp_dir() );
}
function untrailingslashit( $path ) {
    return rtrim( $path, '/\\' );
}
function __( $text ) {
    return $text;
}
function current_user_can( $capability ) {
    global $test_is_admin;
    return $test_is_admin;
}
function is_super_admin() {
    return false;
}

class WP_Error {
    private $code;
    public function __construct( $code ) {
        $this->code = $code;
    }
    public function get_error_code() {
        return $this->code;
    }
}
function is_wp_error( $value ) {
    return $value instanceof WP_Error;
}

require dirname( __DIR__ ) . '/includes/class-flmngr-security.php';

function check( $condition, $message ) {
    if ( ! $condition ) {
        throw new RuntimeException( $message );
    }
}

$security = new FILE_EDITOR_Security();
$dir = sys_get_temp_dir() . '/file-editor-security-' . bin2hex( random_bytes( 6 ) );
mkdir( $dir );
mkdir( $dir . '/nested' );
file_put_contents( $dir . '/plain.txt', 'safe' );
file_put_contents( $dir . '/nested/run.php', '<?php' );
touch( $dir . '/plain.txt', time() - 60 );
check( true === $security->is_existing_file_older_than( $dir . '/plain.txt', time() ), 'Newer source timestamps should qualify for update.' );
check( false === $security->is_existing_file_older_than( $dir . '/plain.txt', time() - 120 ), 'Older source timestamps must not replace a newer destination.' );

$test_is_admin = false;
check( true === $security->assert_can_modify_existing_path( $dir . '/plain.txt' ), 'Non-admin should be allowed to modify a regular file.' );
check( is_wp_error( $security->assert_can_modify_existing_path( $dir . '/nested/run.php' ) ), 'Non-admin must not modify an executable file.' );
check( is_wp_error( $security->assert_can_modify_existing_path( $dir ) ), 'Non-admin must not modify a directory containing executable code.' );

$test_is_admin = true;
check( true === $security->assert_can_modify_existing_path( $dir ), 'Admin should retain executable-file access.' );

unlink( $dir . '/nested/run.php' );
unlink( $dir . '/plain.txt' );
rmdir( $dir . '/nested' );
rmdir( $dir );
echo "Security checks passed.\n";
