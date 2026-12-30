<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_Security' ) ) {
class FILE_EDITOR_Security {

    const MAX_ARCHIVE_FILES       = 2000;
    const MAX_ARCHIVE_FILE_BYTES  = 52428800;  // 50 MB per extracted entry
    const MAX_ARCHIVE_TOTAL_BYTES = 209715200; // 200 MB total extracted payload
    const MAX_DIRECTORY_SCAN_ITEMS = 10000;
    /** audit.log.php is rotated when it grows past this size. */
    const AUDIT_LOG_MAX_BYTES = 1048576;
    /** First line of every backup: stops the copy from running if requested over HTTP. */
    const BACKUP_GUARD = "<?php exit; __halt_compiler(); ?>\n";

    public function get_options() {
        $saved = get_option( FILE_EDITOR_OPTION_KEY, array() );
        return wp_parse_args( $saved, file_editor_get_default_options() );
    }

    /**
     * Checks whether WordPress constants forbid file modifications or code editing.
     */
    public function is_file_mods_disabled() {
        return defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS;
    }

    public function is_file_edit_disabled() {
        return defined( 'DISALLOW_FILE_EDIT' ) && DISALLOW_FILE_EDIT;
    }

    /**
     * Returns true if filename represents an executable script or server config file.
     */
    public function is_executable_filename( $filename ) {
        $name = strtolower( basename( (string) $filename ) );
        if ( '' === $name ) {
            return false;
        }
        if ( in_array( $name, array( '.htaccess', '.user.ini', 'web.config', '.htpasswd' ), true ) ) {
            return true;
        }
        $ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
        return in_array(
            $ext,
            array( 'php', 'phtml', 'phar', 'pht', 'phps', 'php3', 'php4', 'php5', 'php7', 'php8', 'inc', 'cgi', 'pl', 'py', 'sh', 'shtml' ),
            true
        );
    }

    /**
     * Returns true if filename extension indicates a known binary format.
     */
    public function is_binary_extension( $filename ) {
        $ext = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );
        if ( '' === $ext ) {
            return false;
        }
        return in_array(
            $ext,
            array(
                'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico', 'bmp', 'tiff', 'tif', 'psd',
                'mp3', 'wav', 'ogg', 'weba', 'm4a', 'aac', 'flac', 'opus', 'wma',
                'mp4', 'm4v', 'webm', 'ogv', 'mov', 'mkv', 'avi', 'wmv', 'flv',
                'zip', 'tar', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar',
                'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
                'woff', 'woff2', 'ttf', 'otf', 'eot',
                'exe', 'dll', 'so', 'dylib', 'bin', 'dat', 'db', 'sqlite', 'sqlite3',
                'phar', 'wasm', 'pyc', 'class', 'o', 'a', 'swf', 'fla', 'mo',
            ),
            true
        );
    }

    /**
     * Checks whether a file is binary by extension or NUL/control-byte inspection.
     */
    public function is_binary_file( $abs_path ) {
        if ( $this->is_binary_extension( $abs_path ) ) {
            return true;
        }
        if ( ! is_file( $abs_path ) || ! is_readable( $abs_path ) ) {
            return false;
        }
        $sample = @file_get_contents( $abs_path, false, null, 0, 8192 );
        if ( false === $sample || '' === $sample ) {
            return false;
        }
        if ( false !== strpos( $sample, "\0" ) ) {
            return true;
        }
        $len  = strlen( $sample );
        $ctrl = preg_match_all( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $sample );
        return ( false !== $ctrl && $len > 0 && ( $ctrl / $len ) > 0.1 );
    }

    /**
     * Checks if the current WordPress user is allowed to access the file manager.
     * Enforces is_super_admin() on Multisite and restricts ABSPATH/wp-content to admins.
     */
    public function user_has_access() {
        if ( ! is_user_logged_in() ) {
            return false;
        }
        if ( is_multisite() ) {
            return is_super_admin();
        }
        if ( current_user_can( 'manage_options' ) ) {
            return true;
        }

        $options = $this->get_options();
        $scope   = isset( $options['root_scope'] ) ? $options['root_scope'] : 'abspath';
        if ( 'uploads' !== $scope ) {
            // ABSPATH and wp-content scopes allow modifying PHP/plugins -> strict admin only.
            return false;
        }

        $user          = wp_get_current_user();
        $allowed_roles = (array) $options['allowed_roles'];
        foreach ( $allowed_roles as $role ) {
            if ( in_array( $role, (array) $user->roles, true ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Checks if user may create/edit/upload executable code files.
     */
    public function user_can_edit_code() {
        if ( ! $this->user_has_access() ) {
            return false;
        }
        if ( $this->is_file_mods_disabled() || $this->is_file_edit_disabled() ) {
            return false;
        }
        if ( is_multisite() ) {
            return is_super_admin();
        }
        return current_user_can( 'manage_options' );
    }

    /** Historical backups and audit entries are administrative records. */
    public function user_can_view_history() {
        return $this->user_has_access() && ( is_multisite() ? is_super_admin() : current_user_can( 'manage_options' ) );
    }

    /**
     * Verifies AJAX nonce and user role permissions.
     */
    public function verify_ajax_request() {
        if ( ! check_ajax_referer( 'file_editor_nonce', 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => __( 'Invalid security token.', 'file-editor' ) ), 403 );
        }
        if ( ! $this->user_has_access() ) {
            wp_send_json_error( array( 'message' => __( 'Access denied for your account or role.', 'file-editor' ) ), 403 );
        }
    }

    /**
     * Enforces DISALLOW_FILE_MODS / DISALLOW_FILE_EDIT / executable upload rules before any write.
     */
    public function assert_can_write_file( $filename = '', $is_code_edit = false ) {
        if ( $this->is_file_mods_disabled() ) {
            return new WP_Error(
                'disallow_file_mods',
                __( 'File changes are disabled by the DISALLOW_FILE_MODS constant in wp-config.php.', 'file-editor' )
            );
        }
        $is_exec = '' !== $filename && $this->is_executable_filename( $filename );
        if ( ( $is_code_edit || $is_exec ) && $this->is_file_edit_disabled() ) {
            return new WP_Error(
                'disallow_file_edit',
                __( 'Editing and uploading executable files are disabled by the DISALLOW_FILE_EDIT constant in wp-config.php.', 'file-editor' )
            );
        }
        if ( $is_exec && ! current_user_can( 'manage_options' ) && ! is_super_admin() ) {
            return new WP_Error(
                'exec_forbidden',
                __( 'Only an administrator can upload or modify executable files.', 'file-editor' )
            );
        }
        if ( '' !== $filename && ! current_user_can( 'manage_options' ) && ! is_super_admin() && ! $this->is_allowed_type_for_current_user( $filename ) ) {
            return new WP_Error(
                'type_forbidden',
                __( 'This file type is not allowed for your role. You can use the same file types as in the Media Library.', 'file-editor' )
            );
        }
        return true;
    }

    /**
     * Whether a non-admin user may create, upload, rename to or edit a file with this name.
     *
     * Uses the same list as the Media Library (get_allowed_mime_types()), so HTML, SVG
     * and JS are refused for users without unfiltered_html: served from the site's own
     * domain, such files could run scripts against administrators (stored XSS).
     * Inner extensions are checked too ("x.html.jpg"), as sanitize_file_name() does,
     * because some Apache setups serve such files by their inner extension.
     *
     * @param string $filename File name (basename is used).
     */
    public function is_allowed_type_for_current_user( $filename ) {
        $name    = basename( (string) $filename );
        $allowed = get_allowed_mime_types();

        $type = wp_check_filetype( $name, $allowed );
        if ( empty( $type['ext'] ) ) {
            return false;
        }

        $parts = explode( '.', $name );
        array_shift( $parts ); // Base name.
        array_pop( $parts );   // Final extension, checked above.
        if ( empty( $parts ) ) {
            return true;
        }

        $known_exts = array();
        foreach ( array_keys( wp_get_mime_types() ) as $ext_group ) {
            foreach ( explode( '|', $ext_group ) as $ext ) {
                $known_exts[ $ext ] = true;
            }
        }
        $allowed_exts = array();
        foreach ( array_keys( $allowed ) as $ext_group ) {
            foreach ( explode( '|', $ext_group ) as $ext ) {
                $allowed_exts[ $ext ] = true;
            }
        }

        foreach ( $parts as $part ) {
            $part = strtolower( $part );
            if ( $this->is_executable_filename( 'file.' . $part ) ) {
                return false;
            }
            if ( ( isset( $known_exts[ $part ] ) || in_array( $part, array( 'svg', 'svgz', 'xhtml', 'xht', 'shtml' ), true ) ) && ! isset( $allowed_exts[ $part ] ) ) {
                return false;
            }
        }
        return true;
    }

    /** Prevent non-admin uploads-scope users from moving or deleting executable files. */
    public function assert_can_modify_existing_path( $path ) {
        if ( current_user_can( 'manage_options' ) || is_super_admin() ) {
            return true;
        }

        $remaining = self::MAX_DIRECTORY_SCAN_ITEMS;
        $contains_executable = $this->contains_executable_file( $path, $remaining );
        if ( true === $contains_executable ) {
            return new WP_Error( 'exec_forbidden', __( 'Only an administrator can modify or delete executable files.', 'file-editor' ) );
        }
        if ( null === $contains_executable ) {
            return new WP_Error( 'scan_limit', __( 'This folder is too large to check safely; the operation was blocked.', 'file-editor' ) );
        }
        return true;
    }

    public function is_existing_file_older_than( $path, $source_mtime ) {
        return is_file( $path ) && (int) $source_mtime > (int) filemtime( $path );
    }

    private function contains_executable_file( $path, &$remaining, $depth = 0 ) {
        if ( $depth > 128 ) {
            return null;
        }
        if ( is_link( $path ) ) {
            return false;
        }
        if ( is_file( $path ) ) {
            return $this->is_executable_filename( basename( $path ) );
        }
        if ( ! is_dir( $path ) || ! is_readable( $path ) ) {
            return null;
        }

        try {
            $dir = new DirectoryIterator( $path );
        } catch ( UnexpectedValueException $e ) {
            return null;
        }
        foreach ( $dir as $entry ) {
            if ( $entry->isDot() ) {
                continue;
            }
            if ( $remaining-- <= 0 ) {
                return null;
            }
            if ( $entry->isLink() ) {
                continue;
            }
            if ( $this->is_executable_filename( $entry->getFilename() ) && $entry->isFile() ) {
                return true;
            }
            if ( $entry->isDir() ) {
                $found = $this->contains_executable_file( $entry->getPathname(), $remaining, $depth + 1 );
                if ( false !== $found ) {
                    return $found;
                }
            }
        }
        return false;
    }

    /**
     * Sanitizes a relative path WITHOUT corrupting <, %XX, or leading/trailing spaces.
     */
    public function sanitize_relative_path( $raw_path ) {
        $clean = str_replace( array( '\\', "\0" ), array( '/', '' ), (string) $raw_path );
        $clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $clean );
        return (string) $clean;
    }

    /**
     * Checks strict directory boundary (prevents /var/www/html-old bypasses).
     */
    public function is_within_root( $abs_path, $root = null ) {
        $base = null === $root ? $this->get_root_dir() : rtrim( (string) $root, '/\\' );
        $abs  = rtrim( (string) $abs_path, '/\\' );
        return $abs === $base || 0 === strpos( $abs, $base . DIRECTORY_SEPARATOR );
    }

    /**
     * Returns physical root directory based on plugin scope setting.
     */
    public function get_root_dir() {
        $options = $this->get_options();
        $scope = isset( $options['root_scope'] ) ? $options['root_scope'] : 'abspath';

        if ( 'uploads' === $scope ) {
            $upload = wp_upload_dir();
            $base = $upload['basedir'];
        } elseif ( 'wp-content' === $scope ) {
            $base = WP_CONTENT_DIR;
        } else {
            $base = ABSPATH;
        }

        if ( ! file_exists( $base ) ) {
            wp_mkdir_p( $base );
        }

        return untrailingslashit( realpath( $base ) ?: $base );
    }

    /**
     * Returns public base URL matching get_root_dir().
     */
    public function get_root_url() {
        $options = $this->get_options();
        $scope = isset( $options['root_scope'] ) ? $options['root_scope'] : 'abspath';

        if ( 'uploads' === $scope ) {
            $upload = wp_upload_dir();
            return untrailingslashit( $upload['baseurl'] );
        } elseif ( 'wp-content' === $scope ) {
            return untrailingslashit( content_url() );
        }
        return untrailingslashit( site_url() );
    }

    /**
     * Resolves a relative path safely inside the configured root jail.
     * Prevents directory traversal (../) and prefix-sibling escape attacks.
     */
    public function resolve_safe_path( $relative_path, $must_exist = true ) {
        $root  = $this->get_root_dir();
        $clean = $this->sanitize_relative_path( $relative_path );
        $clean = ltrim( $clean, '/' );

        $parts = array_filter( explode( '/', $clean ), function( $p ) {
            return '' !== $p && '.' !== $p;
        } );
        foreach ( $parts as $segment ) {
            if ( '..' === $segment ) {
                return new WP_Error( 'invalid_path', __( 'Attempted to access a path outside the root directory.', 'file-editor' ) );
            }
        }

        $target = empty( $parts ) ? $root : $root . DIRECTORY_SEPARATOR . implode( DIRECTORY_SEPARATOR, $parts );

        if ( $must_exist ) {
            $real = realpath( $target );
            if ( false === $real ) {
                return new WP_Error( 'not_found', __( 'File or directory not found.', 'file-editor' ) );
            }
            if ( ! $this->is_within_root( $real, $root ) ) {
                return new WP_Error( 'outside_root', __( 'The path is outside the allowed area.', 'file-editor' ) );
            }
            return $real;
        }

        $parent = dirname( $target );
        $real_parent = realpath( $parent );
        if ( false === $real_parent || ! $this->is_within_root( $real_parent, $root ) ) {
            return new WP_Error( 'invalid_parent', __( 'The parent directory is unavailable or does not exist.', 'file-editor' ) );
        }

        return $real_parent . DIRECTORY_SEPARATOR . basename( $target );
    }

    /**
     * Converts an absolute path back into a clean relative path from root.
     */
    public function to_relative_path( $abs_path ) {
        $root = rtrim( str_replace( '\\', '/', $this->get_root_dir() ), '/' );
        $norm = rtrim( str_replace( '\\', '/', (string) $abs_path ), '/' );
        if ( $norm === $root ) {
            return '/';
        }
        if ( 0 === strpos( $norm, $root . '/' ) ) {
            $rel = substr( $norm, strlen( $root ) );
            return '' !== $rel ? $rel : '/';
        }
        return '/' . ltrim( $norm, '/' );
    }

    /**
     * Returns canonical normalized path relative to ABSPATH for system protection checks.
     */
    private function normalize_abs( $path ) {
        $real = realpath( $path );
        $use  = false !== $real ? $real : $path;
        return rtrim( str_replace( '\\', '/', (string) $use ), '/' );
    }

    /**
     * Checks whether a path is a critical WordPress system file/folder that MUST NOT be deleted,
     * renamed, or overwritten blindly via upload/extract (code editing remains safely permitted).
     */
    public function is_protected_system_path( $abs_path ) {
        $norm_target = $this->normalize_abs( $abs_path );
        $norm_root   = $this->normalize_abs( $this->get_root_dir() );
        if ( $norm_target === $norm_root ) {
            return true;
        }

        $norm_abspath = $this->normalize_abs( ABSPATH );
        $norm_content = $this->normalize_abs( WP_CONTENT_DIR );
        $norm_backup  = $this->normalize_abs( $this->get_backup_dir( false ) );
        $norm_plugin  = $this->normalize_abs( FILE_EDITOR_PLUGIN_DIR );

        // Never allow deleting/renaming backups directory or active plugin folder itself.
        if ( '' !== $norm_backup && ( $norm_target === $norm_backup || 0 === strpos( $norm_target, $norm_backup . '/' ) ) ) {
            return true;
        }
        if ( $norm_target === $norm_plugin ) {
            return true;
        }

        // Core WordPress folders.
        $protected_dirs = array(
            $norm_abspath . '/wp-admin',
            $norm_abspath . '/wp-includes',
            $norm_content,
            $norm_content . '/plugins',
            $norm_content . '/themes',
            $norm_content . '/uploads',
            $norm_content . '/mu-plugins',
            $norm_content . '/languages',
        );
        if ( in_array( $norm_target, $protected_dirs, true ) ) {
            return true;
        }
        if ( 0 === strpos( $norm_target, $norm_abspath . '/wp-admin/' ) || 0 === strpos( $norm_target, $norm_abspath . '/wp-includes/' ) ) {
            return true;
        }

        // Core WordPress & server config files in ABSPATH root.
        $protected_files = array(
            'wp-config.php',
            'wp-config-sample.php',
            'index.php',
            '.htaccess',
            '.user.ini',
            'web.config',
            'wp-activate.php',
            'wp-blog-header.php',
            'wp-comments-post.php',
            'wp-cron.php',
            'wp-links-opml.php',
            'wp-load.php',
            'wp-login.php',
            'wp-mail.php',
            'wp-settings.php',
            'wp-signup.php',
            'wp-trackback.php',
            'xmlrpc.php',
        );
        foreach ( $protected_files as $core_file ) {
            if ( $norm_target === $norm_abspath . '/' . $core_file ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether a path belongs to strict read-only WordPress core directories (wp-admin, wp-includes).
     * Items inside these directories can be viewed, searched, and downloaded, never created, edited,
     * uploaded, renamed, archived into, extracted into, or deleted.
     */
    public function is_read_only_path( $abs_path ) {
        $norm_target  = $this->normalize_abs( $abs_path );
        $norm_abspath = $this->normalize_abs( ABSPATH );

        $ro_dirs = array(
            $norm_abspath . '/wp-admin',
            $norm_abspath . '/wp-includes',
        );

        foreach ( $ro_dirs as $ro_dir ) {
            if ( $norm_target === $ro_dir || 0 === strpos( $norm_target, $ro_dir . '/' ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if deleting or renaming a directory would remove/move any protected core path inside it.
     */
    public function contains_protected_path( $abs_path ) {
        if ( $this->is_protected_system_path( $abs_path ) ) {
            return true;
        }
        $norm_target  = $this->normalize_abs( $abs_path );
        $norm_abspath = $this->normalize_abs( ABSPATH );
        $norm_content = $this->normalize_abs( WP_CONTENT_DIR );
        $norm_plugin  = $this->normalize_abs( FILE_EDITOR_PLUGIN_DIR );
        $norm_backup  = $this->normalize_abs( $this->get_backup_dir( false ) );

        $anchors = array(
            $norm_abspath . '/wp-admin',
            $norm_abspath . '/wp-includes',
            $norm_abspath . '/wp-config.php',
            $norm_content,
            $norm_content . '/plugins',
            $norm_content . '/themes',
            $norm_content . '/uploads',
            $norm_plugin,
            $norm_backup,
        );
        foreach ( $anchors as $anchor ) {
            if ( 0 === strpos( $anchor, $norm_target . '/' ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns dedicated web-denied directory for backups and audit logs.
     */
    public function get_backup_dir( $ensure = true ) {
        $dir = untrailingslashit( WP_CONTENT_DIR ) . DIRECTORY_SEPARATOR . 'file-editor-backups';
        if ( $ensure ) {
            $this->ensure_protected_dir( $dir );
        }
        return $dir;
    }

    public function ensure_protected_dir( $dir ) {
        if ( ! file_exists( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        if ( ! is_dir( $dir ) ) {
            return false;
        }

        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            $rules = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n";
            @file_put_contents( $htaccess, $rules );
        }

        $webconfig = $dir . DIRECTORY_SEPARATOR . 'web.config';
        if ( ! file_exists( $webconfig ) ) {
            $xml = "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>";
            @file_put_contents( $webconfig, $xml );
        }

        $index = $dir . DIRECTORY_SEPARATOR . 'index.php';
        if ( ! file_exists( $index ) ) {
            @file_put_contents( $index, "<?php\nhttp_response_code( 403 );\nexit;\n" );
        }

        return true;
    }

    /**
     * Saves an un-readable-over-HTTP backup copy inside wp-content/file-editor-backups/*.bak.php.
     */
    public function create_protected_backup( $abs_path ) {
        if ( ! is_file( $abs_path ) || ! is_readable( $abs_path ) ) {
            return false;
        }
        $backup_dir = $this->get_backup_dir( true );
        if ( ! is_dir( $backup_dir ) || ! is_writable( $backup_dir ) ) {
            return false;
        }
        $raw = @file_get_contents( $abs_path );
        if ( false === $raw ) {
            return false;
        }

        $prefix    = $this->get_backup_prefix( $abs_path );
        $stamp     = function_exists( 'current_time' ) ? current_time( 'Ymd-His' ) : gmdate( 'Ymd-His' );
        $base      = $backup_dir . DIRECTORY_SEPARATOR . $prefix . '.' . $stamp;
        $ok        = false;
        // Exclusive creation prevents overwrites, including concurrent saves.
        for ( $i = 0; $i < 1000; $i++ ) {
            $dest = $base . ( $i ? '-' . sprintf( '%03d', $i ) : '' ) . '.bak.php';
            $handle = @fopen( $dest, 'xb' );
            if ( false === $handle ) {
                if ( file_exists( $dest ) || is_link( $dest ) ) { continue; }
                break;
            }
            $payload = self::BACKUP_GUARD . $raw;
            $ok = strlen( $payload ) === @fwrite( $handle, $payload );
            fclose( $handle );
            if ( ! $ok ) { @unlink( $dest ); }
            break;
        }

        if ( $ok ) {
            $this->prune_backups( $backup_dir, $prefix );
        }

        return $ok;
    }

    /**
     * "<safe_base>.<hash>" part of the backup names of one file.
     * Contains only [a-zA-Z0-9._-], so it is safe in glob and file names.
     *
     * @param string $abs_path Absolute path of the original file.
     */
    public function get_backup_prefix( $abs_path ) {
        $rel       = ltrim( $this->to_relative_path( $abs_path ), '/' );
        $safe_base = preg_replace( '/[^a-zA-Z0-9._-]+/', '_', basename( $abs_path ) );
        return $safe_base . '.' . substr( sha1( $rel ), 0, 8 );
    }

    /**
     * Backups of one file, newest first.
     *
     * @param string $abs_path Absolute path of the original file.
     * @return array<int, array{id: string, time: string, size: int}>
     */
    public function list_backups( $abs_path ) {
        $backup_dir = $this->get_backup_dir( false );
        if ( ! is_dir( $backup_dir ) ) {
            return array();
        }
        $prefix = $this->get_backup_prefix( $abs_path );
        $files  = glob( $backup_dir . DIRECTORY_SEPARATOR . $prefix . '.*.bak.php' );
        if ( ! is_array( $files ) ) {
            return array();
        }
        $this->sort_backups( $files );

        $list = array();
        foreach ( $files as $file ) {
            if ( ! preg_match( '/\.(\d{8})-(\d{6})(?:-\d{3})?\.bak\.php$/', $file, $m ) || is_link( $file ) ) {
                continue;
            }
            // Stamps are written in the site's timezone (current_time()).
            $date = DateTime::createFromFormat( 'Ymd His', $m[1] . ' ' . $m[2], function_exists( 'wp_timezone' ) ? wp_timezone() : null );
            $list[] = array(
                'id'   => basename( $file ),
                'time' => $date ? $date->format( 'c' ) : '',
                'size' => max( 0, (int) @filesize( $file ) - strlen( self::BACKUP_GUARD ) ),
            );
        }
        return $list;
    }

    /**
     * Reads one backup of a file, without the guard line.
     *
     * @param string $abs_path Absolute path of the original file.
     * @param string $id       Backup file name from list_backups().
     * @return string|WP_Error
     */
    public function read_backup( $abs_path, $id ) {
        $id     = (string) $id;
        $prefix = $this->get_backup_prefix( $abs_path );
        if ( basename( $id ) !== $id || ! preg_match( '/^' . preg_quote( $prefix, '/' ) . '\.\d{8}-\d{6}(?:-\d{3})?\.bak\.php$/', $id ) ) {
            return new WP_Error( 'invalid_backup', __( 'Backup not found.', 'file-editor' ) );
        }
        $file = $this->get_backup_dir( false ) . DIRECTORY_SEPARATOR . $id;
        if ( ! is_file( $file ) || is_link( $file ) ) {
            return new WP_Error( 'invalid_backup', __( 'Backup not found.', 'file-editor' ) );
        }
        $raw = @file_get_contents( $file );
        if ( false === $raw ) {
            return new WP_Error( 'invalid_backup', __( 'Backup not found.', 'file-editor' ) );
        }
        if ( 0 === strpos( $raw, self::BACKUP_GUARD ) ) {
            $raw = (string) substr( $raw, strlen( self::BACKUP_GUARD ) );
        }
        return $raw;
    }

    /**
     * Audit log entries for one path, newest first (current and previous log file).
     *
     * @param string   $target  Relative path as written to the audit log.
     * @param int      $limit   Maximum entries.
     * @param string[] $actions Only these actions; empty for all.
     * @return array<int, array<string, mixed>>
     */
    public function get_audit_entries( $target, $limit = 20, $actions = array() ) {
        $backup_dir = $this->get_backup_dir( false );
        // The path is stored JSON-encoded, so search for it in the same form.
        $needle  = '"target":' . wp_json_encode( (string) $target );
        $entries = array();

        foreach ( $this->get_audit_log_names() as $log_name ) {
            $log_file = $backup_dir . DIRECTORY_SEPARATOR . $log_name;
            if ( ! is_file( $log_file ) || is_link( $log_file ) ) {
                continue;
            }
            $lines = @file( $log_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
            if ( ! is_array( $lines ) ) {
                continue;
            }
            for ( $i = count( $lines ) - 1; $i >= 0; $i-- ) {
                if ( false === strpos( $lines[ $i ], $needle ) ) {
                    continue;
                }
                $entry = json_decode( $lines[ $i ], true );
                if ( ! is_array( $entry ) || ( $actions && ! in_array( $entry['action'] ?? '', $actions, true ) ) ) {
                    continue;
                }
                $entries[] = array(
                    'ts'      => (string) ( $entry['ts'] ?? '' ),
                    'user'    => (string) ( $entry['user'] ?? '' ),
                    'action'  => (string) ( $entry['action'] ?? '' ),
                    'details' => (string) ( $entry['details'] ?? '' ),
                );
                if ( count( $entries ) >= $limit ) {
                    return $entries;
                }
            }
        }
        return $entries;
    }

    /**
     * Number of backups kept per file (older ones are deleted after each save).
     */
    public function get_backups_per_file() {
        $options = $this->get_options();
        $keep    = isset( $options['backups_per_file'] ) ? (int) $options['backups_per_file'] : 0;

        /**
         * Filters how many backups File Editor keeps for each file.
         *
         * @param int $keep Number of backups per file; 0 disables pruning.
         */
        return max( 0, (int) apply_filters( 'file_editor/backups_per_file', $keep ) );
    }

    /**
     * Applies the per-file limit to every file in the backup folder at once.
     *
     * Used when an administrator deliberately enables or lowers the limit, so that backups
     * piled up by older versions (or of files that are never saved again) are cleaned too.
     *
     * @return int Number of deleted backups.
     */
    public function prune_all_backups() {
        $backup_dir = $this->get_backup_dir( false );
        if ( ! is_dir( $backup_dir ) || is_link( $backup_dir ) ) {
            return 0;
        }

        $files = glob( $backup_dir . DIRECTORY_SEPARATOR . '*.bak.php' );
        if ( ! is_array( $files ) ) {
            return 0;
        }

        // Group by "<safe_base>.<hash>", i.e. one group per original file.
        $groups = array();
        foreach ( $files as $file ) {
            if ( preg_match( '/^(.+)\.\d{8}-\d{6}(?:-\d{3})?\.bak\.php$/', basename( $file ), $m ) ) {
                $groups[ $m[1] ][] = $file;
            }
        }

        $keep    = $this->get_backups_per_file();
        if ( 0 === $keep ) {
            return 0;
        }
        $deleted = 0;
        foreach ( $groups as $group ) {
            if ( count( $group ) <= $keep ) {
                continue;
            }
            $this->sort_backups( $group );
            foreach ( array_slice( $group, $keep ) as $old ) {
                if ( is_file( $old ) && ! is_link( $old ) && @unlink( $old ) ) {
                    $deleted++;
                }
            }
        }

        if ( $deleted > 0 ) {
            $this->log_action( 'backups_pruned', '/' . basename( $backup_dir ), $deleted . ' old backups deleted, keeping ' . $keep . ' per file' );
        }

        return $deleted;
    }

    /** Sort legacy and same-second unique backup names chronologically, newest first. */
    private function sort_backups( &$files ) {
        usort( $files, static function( $a, $b ) {
            $key = static function( $path ) {
                if ( preg_match( '/\.(\d{8}-\d{6})(?:-(\d{3}))?\.bak\.php$/', $path, $m ) ) {
                    return $m[1] . '-' . ( $m[2] ?? '000' );
                }
                return '';
            };
            return strcmp( $key( $b ), $key( $a ) );
        } );
    }

    /**
     * Deletes the oldest backups of one file, keeping get_backups_per_file() newest.
     *
     * @param string $backup_dir Backup directory.
     * @param string $prefix     "<safe_base>.<hash>" part of the backup file names.
     */
    private function prune_backups( $backup_dir, $prefix ) {
        // $prefix contains only [a-zA-Z0-9._-], so it is safe inside a glob pattern.
        $files = glob( $backup_dir . DIRECTORY_SEPARATOR . $prefix . '.*.bak.php' );
        if ( ! is_array( $files ) ) {
            return;
        }

        $keep = $this->get_backups_per_file();
        if ( 0 === $keep || count( $files ) <= $keep ) {
            return;
        }

        // Names end with a Ymd-His stamp, so they sort chronologically.
        $this->sort_backups( $files );
        foreach ( array_slice( $files, $keep ) as $old ) {
            if ( is_file( $old ) && ! is_link( $old ) ) {
                @unlink( $old );
            }
        }
    }

    /**
     * Number of rotated audit logs kept (audit.1.log.php is the newest).
     */
    public function get_audit_logs_kept() {
        /**
         * Filters how many rotated audit logs (1 MB each) File Editor keeps besides the current one.
         *
         * @param int $kept Number of rotated logs, at least 1.
         */
        return max( 1, min( 100, (int) apply_filters( 'file_editor/audit_logs_kept', 5 ) ) );
    }

    /**
     * Audit log file names, newest first.
     *
     * @return string[]
     */
    public function get_audit_log_names() {
        $names = array( 'audit.log.php' );
        for ( $i = 1, $kept = $this->get_audit_logs_kept(); $i <= $kept; $i++ ) {
            $names[] = 'audit.' . $i . '.log.php';
        }
        // Left by versions before 1.38; read until the next rotation replaces it.
        $names[] = 'audit.prev.log.php';
        return $names;
    }

    /**
     * audit.log.php -> audit.1.log.php -> audit.2.log.php ...; the oldest beyond the limit is deleted.
     *
     * @param string $backup_dir Backup directory.
     */
    private function rotate_audit_logs( $backup_dir ) {
        $kept = $this->get_audit_logs_kept();
        $path = function( $name ) use ( $backup_dir ) {
            return $backup_dir . DIRECTORY_SEPARATOR . $name;
        };

        // The single rotated log of older versions becomes the newest numbered one.
        if ( file_exists( $path( 'audit.prev.log.php' ) ) && ! file_exists( $path( 'audit.1.log.php' ) ) ) {
            @rename( $path( 'audit.prev.log.php' ), $path( 'audit.1.log.php' ) );
        }

        // rename() replaces the target, so the oldest log is overwritten without a separate
        // unlink (on Windows an unlinked file can still block a rename onto its name).
        for ( $i = $kept - 1; $i >= 1; $i-- ) {
            if ( file_exists( $path( 'audit.' . $i . '.log.php' ) ) ) {
                @rename( $path( 'audit.' . $i . '.log.php' ), $path( 'audit.' . ( $i + 1 ) . '.log.php' ) );
            }
        }
        @rename( $path( 'audit.log.php' ), $path( 'audit.1.log.php' ) );

        // Logs beyond a lowered limit, and the old single rotated log.
        $existing = glob( $backup_dir . DIRECTORY_SEPARATOR . 'audit.*.log.php' );
        foreach ( is_array( $existing ) ? $existing : array() as $file ) {
            if ( preg_match( '/audit\.(\d+)\.log\.php$/', $file, $m ) && (int) $m[1] > $kept ) {
                @unlink( $file );
            }
        }
        if ( file_exists( $path( 'audit.prev.log.php' ) ) ) {
            @unlink( $path( 'audit.prev.log.php' ) );
        }
    }

    /**
     * Appends an immutable audit entry inside protected audit.log.php.
     */
    public function log_action( $action, $target, $details = '', $extra = array() ) {
        /**
         * Fires for every File Editor audit event, before it is written to audit.log.php.
         *
         * Fires even when the audit log itself cannot be written, so that other
         * loggers (for example Simple History) still receive the event.
         *
         * @param string $action  Action key, e.g. edit_save, delete, rename, upload, blocked_edit.
         * @param string $target  Path relative to the File Editor root.
         * @param string $details Short details string, the same as written to audit.log.php.
         * @param array  $extra   Additional data. For edit_save and edit_rollback:
         *                        old_content, new_content (strings or false).
         */
        do_action( 'file_editor/action_logged', (string) $action, (string) $target, (string) $details, (array) $extra );

        $backup_dir = $this->get_backup_dir( true );
        if ( ! is_dir( $backup_dir ) || ! is_writable( $backup_dir ) ) {
            return;
        }
        $log_file = $backup_dir . DIRECTORY_SEPARATOR . 'audit.log.php';
        $header   = "<?php exit; __halt_compiler(); ?>\n";

        if ( file_exists( $log_file ) && @filesize( $log_file ) > self::AUDIT_LOG_MAX_BYTES ) {
            $this->rotate_audit_logs( $backup_dir );
        }
        if ( ! file_exists( $log_file ) ) {
            @file_put_contents( $log_file, $header, LOCK_EX );
        }

        $user   = wp_get_current_user();
        $login  = $user && $user->exists() ? $user->user_login : 'guest';
        $ip     = isset( $_SERVER['REMOTE_ADDR'] ) ? preg_replace( '/[^0-9a-fA-F:., ]/', '', (string) $_SERVER['REMOTE_ADDR'] ) : '';
        $forwarded_ip = '';
        foreach ( array( 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR' ) as $proxy_header ) {
            if ( empty( $_SERVER[ $proxy_header ] ) ) {
                continue;
            }
            $candidate = trim( substr( explode( ',', (string) $_SERVER[ $proxy_header ] )[0], 0, 64 ) );
            if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
                $forwarded_ip = $candidate;
                break;
            }
        }
        $entry  = wp_json_encode( array(
            'ts'      => gmdate( 'c' ),
            'user'    => $login,
            'uid'     => get_current_user_id(),
            'ip'      => $ip,
            'forwarded_ip_untrusted' => $forwarded_ip,
            'action'  => (string) $action,
            'target'  => (string) $target,
            'details' => (string) $details,
        ) );
        if ( $entry ) {
            @file_put_contents( $log_file, $entry . "\n", FILE_APPEND | LOCK_EX );
        }
    }

    /**
     * Generates a clean Latin slug from the WordPress site name.
     */
    public function get_site_slug() {
        $site_name = (string) get_bloginfo( 'name' );
        $translit = array(
            'а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'yo','ж'=>'zh','з'=>'z','и'=>'i','й'=>'y',
            'к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f',
            'х'=>'kh','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'shch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya',
            'А'=>'a','Б'=>'b','В'=>'v','Г'=>'g','Д'=>'d','Е'=>'e','Ё'=>'yo','Ж'=>'zh','З'=>'z','И'=>'i','Й'=>'y',
            'К'=>'k','Л'=>'l','М'=>'m','Н'=>'n','О'=>'o','П'=>'p','Р'=>'r','С'=>'s','Т'=>'t','У'=>'u','Ф'=>'f',
            'Х'=>'kh','Ц'=>'ts','Ч'=>'ch','Ш'=>'sh','Щ'=>'shch','Ъ'=>'','Ы'=>'y','Ь'=>'','Э'=>'e','Ю'=>'yu','Я'=>'ya',
            'і'=>'i','І'=>'i','ї'=>'yi','Ї'=>'yi','є'=>'ye','Є'=>'ye','ґ'=>'g','Ґ'=>'g','ў'=>'u','Ў'=>'u',
        );
        $latin = strtr( $site_name, $translit );
        $slug  = strtolower( preg_replace( '/[^a-zA-Z0-9]+/', '-', $latin ) );
        $slug  = trim( (string) $slug, '-' );
        return '' !== $slug ? $slug : 'wordpress-site';
    }

    /**
     * Builds archive filename: folder name when archiving 1 folder, otherwise site-slug + current time.
     */
    public function build_archive_filename( $resolved_paths ) {
        if ( is_array( $resolved_paths ) && 1 === count( $resolved_paths ) && is_dir( $resolved_paths[0] ) ) {
            $folder_name = sanitize_file_name( basename( $resolved_paths[0] ) );
            if ( '' !== $folder_name ) {
                return $folder_name . '.zip';
            }
        }
        $stamp = function_exists( 'current_time' ) ? current_time( 'Y-m-d_H-i-s' ) : gmdate( 'Y-m-d_H-i-s' );
        return $this->get_site_slug() . '-' . $stamp . '.zip';
    }
}
}
