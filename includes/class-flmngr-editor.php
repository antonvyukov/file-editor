<?php
defined( 'ABSPATH' ) || exit;

/**
 * Code Editor backend: reads & saves source files with WordPress CodeMirror syntax highlighting,
 * protected .bak.php backups, PHP token lint check, and loopback fatal-error auto-rollback.
 */
if ( ! class_exists( 'FILE_EDITOR_Editor' ) ) {
class FILE_EDITOR_Editor {

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_action( 'wp_ajax_file_editor_editor_read', array( $this, 'ajax_read_file' ) );
        add_action( 'wp_ajax_file_editor_editor_save', array( $this, 'ajax_save_file' ) );
        add_action( 'wp_ajax_file_editor_healthcheck', array( $this, 'ajax_healthcheck' ) );
        add_action( 'wp_ajax_nopriv_file_editor_healthcheck', array( $this, 'ajax_healthcheck' ) );
        if ( isset( $_GET['action'], $_GET['token'] ) && 'file_editor_healthcheck' === $_GET['action'] ) {
            $token = sanitize_text_field( wp_unslash( $_GET['token'] ) );
            if ( self::is_issued_healthcheck_token( $token ) ) {
                add_action( 'shutdown', function() use ( $token ) {
                    $error = error_get_last();
                    $fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
                    if ( $error && in_array( $error['type'], $fatal_types, true ) ) {
                        echo "\n<!-- flmngr-admin-healthcheck:{$token}:fatal -->";
                    }
                }, PHP_INT_MAX );
            }
        }
        if ( isset( $_GET['flmngr_hc'] ) ) {
            $token = sanitize_text_field( wp_unslash( $_GET['flmngr_hc'] ) );
            if ( self::is_issued_healthcheck_token( $token ) ) {
                nocache_headers();
                add_action( 'shutdown', function() use ( $token ) {
                    $error = error_get_last();
                    $fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
                    echo "\n<!-- flmngr-healthcheck:{$token}:" . ( $error && in_array( $error['type'], $fatal_types, true ) ? 'fatal' : 'ok' ) . ' -->';
                }, PHP_INT_MAX );
            }
        }
    }

    public function ajax_read_file() {
        $this->security->verify_ajax_request();
        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );

        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'The file to edit could not be found.', 'file-editor' ) ), 404 );
        }

        if ( $this->security->is_binary_file( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'Binary files cannot be edited in the text editor.', 'file-editor' ), 'binary' => true ), 415 );
        }

        if ( filesize( $resolved ) > 32 * 1024 * 1024 ) {
            wp_send_json_error( array( 'message' => __( 'The file exceeds the editor limit (32 MB).', 'file-editor' ) ), 400 );
        }

        $content     = file_get_contents( $resolved );
        $ext         = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
        $can_write   = ! is_wp_error( $this->security->assert_can_write_file( basename( $resolved ), true ) );
        $is_readonly = $this->security->is_read_only_path( $resolved );

        wp_send_json_success( array(
            'path'      => $this->security->to_relative_path( $resolved ),
            'name'      => basename( $resolved ),
            'ext'       => $ext,
            'mime'      => $this->detect_codemirror_mime( $ext ),
            'content'   => $content,
            // Hash of the content as opened; sent back on save to detect changes made in the meantime.
            'hash'      => false !== $content ? sha1( $content ) : '',
            'writable'  => ! $is_readonly && is_writable( $resolved ) && $can_write,
            'readonly'  => $is_readonly,
            'protected' => $is_readonly || $this->security->is_protected_system_path( $resolved ),
            'last_edit' => ( new FILE_EDITOR_History( $this->security ) )->get_last_edit( $this->security->to_relative_path( $resolved ) ),
            'lock'      => ( new FILE_EDITOR_Locks( $this->security ) )->get_foreign_lock( $this->security->to_relative_path( $resolved ) ),
        ) );
    }

    public function ajax_save_file() {
        $this->security->verify_ajax_request();
        $path    = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $content = isset( $_POST['content'] ) ? wp_unslash( $_POST['content'] ) : '';

        $resolved = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'The target file could not be found.', 'file-editor' ) ), 404 );
        }

        if ( $this->security->is_binary_extension( $resolved ) || false !== strpos( $content, "\0" ) ) {
            wp_send_json_error( array( 'message' => __( 'Binary files cannot be saved from the text editor.', 'file-editor' ) ), 415 );
        }

        if ( $this->security->is_read_only_path( $resolved ) ) {
            $this->security->log_action( 'blocked_edit', $this->security->to_relative_path( $resolved ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'Files in wp-admin and wp-includes are read-only and cannot be edited.', 'file-editor' ) ), 403 );
        }

        $can_write = $this->security->assert_can_write_file( basename( $resolved ), true );
        if ( is_wp_error( $can_write ) ) {
            wp_send_json_error( array( 'message' => $can_write->get_error_message() ), 403 );
        }

        if ( ! is_writable( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'The file is write-protected on the server.', 'file-editor' ) ), 403 );
        }

        $options = $this->security->get_options();
        $ext     = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );

        if ( ! empty( $options['php_lint_check'] ) && in_array( $ext, array( 'php', 'phtml', 'inc' ), true ) ) {
            $lint_error = $this->quick_php_token_check( $content );
            if ( $lint_error ) {
                wp_send_json_error( array( 'message' => $lint_error ), 422 );
            }
        }

        $previous_content = @file_get_contents( $resolved );

        // Refuse to overwrite changes made on the server after the file was opened
        // (FTP, deploy, another tab or user), unless the user confirmed overwriting.
        $base_hash = isset( $_POST['base_hash'] ) ? strtolower( sanitize_text_field( wp_unslash( $_POST['base_hash'] ) ) ) : '';
        $force     = ! empty( $_POST['force'] );
        if (
            ! $force &&
            false !== $previous_content &&
            preg_match( '/^[a-f0-9]{40}$/', $base_hash ) &&
            ! hash_equals( $base_hash, sha1( $previous_content ) )
        ) {
            wp_send_json_error( array(
                'message'        => __( 'The file was changed on the server after you opened it.', 'file-editor' ),
                'conflict'       => true,
                // Sent so the editor can show what changed on the server (skipped for very large files).
                'server_content' => strlen( $previous_content ) <= 2 * 1024 * 1024 ? $previous_content : null,
                'server_hash'    => sha1( $previous_content ),
            ), 409 );
        }

        $backup_ok        = false;
        if ( ! empty( $options['backup_on_save'] ) ) {
            $backup_ok = $this->security->create_protected_backup( $resolved );
        }

        $written = @file_put_contents( $resolved, $content, LOCK_EX );
        if ( false === $written ) {
            wp_send_json_error( array( 'message' => __( 'Could not save the file.', 'file-editor' ) ), 500 );
        }

        $rel = $this->security->to_relative_path( $resolved );

        // For PHP files, verify site stays healthy via loopback HTTP request and auto-rollback if fatal occurs.
        // 'skipped': not a PHP file; 'ok': all checks passed; 'unverified': a check could not be completed.
        $healthcheck        = 'skipped';
        $healthcheck_detail = '';
        if ( in_array( $ext, array( 'php', 'phtml' ), true ) && false !== $previous_content ) {
            $check        = $this->run_loopback_healthcheck();
            $loopback_err = $check['error'];
            if ( ! $loopback_err ) {
                $healthcheck        = empty( $check['unverified'] ) ? 'ok' : 'unverified';
                $healthcheck_detail = implode( '; ', $check['unverified'] );
            }
            if ( $loopback_err ) {
                @file_put_contents( $resolved, $previous_content, LOCK_EX );
                $this->security->log_action( 'edit_rollback', $rel, $loopback_err, array(
                    'old_content' => $previous_content,
                    'new_content' => $content,
                ) );
                wp_send_json_error( array(
                    'message' => __( 'The change caused a critical PHP error and was automatically rolled back: ', 'file-editor' ) . $loopback_err,
                    'rolled_back' => true,
                ), 422 );
            }
        }

        $details = $written . ' bytes' . ( $backup_ok ? ', backup ok' : '' );
        if ( 'unverified' === $healthcheck ) {
            $details .= ', health check unverified: ' . $healthcheck_detail;
        }
        if ( $force ) {
            $details .= ', overwrote server changes';
        }

        $this->security->log_action( 'edit_save', $rel, $details, array(
            'old_content' => $previous_content,
            'new_content' => $content,
        ) );

        wp_send_json_success( array(
            'saved'              => true,
            'bytes'              => $written,
            'backup'             => $backup_ok,
            'hash'               => sha1( $content ),
            'healthcheck'        => $healthcheck,
            'healthcheck_detail' => $healthcheck_detail,
        ) );
    }

    public function ajax_healthcheck() {
        $token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
        if ( ! self::is_issued_healthcheck_token( $token ) ) {
            // Same answer as admin-ajax.php gives for an unknown action: reveals nothing.
            wp_die( '0', 400 );
        }
        nocache_headers();
        wp_send_json_success( array( 'healthcheck' => 'ok', 'token' => $token ) );
    }

    /**
     * Checks front-end and admin bootstrap; only explicit PHP fatal output triggers a rollback.
     *
     * @return array{error: string|null, unverified: string[]} error: fatal error message (rollback needed);
     *         unverified: checks that could not be completed (no rollback, but the user is warned).
     */
    /**
     * A health check token is honoured only while the save request that issued it is running.
     *
     * Without this, anyone could add ?flmngr_hc=<20 chars> to any URL to get a marker
     * revealing the plugin and to bypass page caches.
     *
     * @param string $token Token from the request.
     */
    private static function is_issued_healthcheck_token( $token ) {
        return is_string( $token )
            && preg_match( '/^[A-Za-z0-9]{20}$/', $token )
            && false !== get_transient( 'file_editor_hc_' . $token );
    }

    private function run_loopback_healthcheck() {
        $token  = wp_generate_password( 20, false );
        set_transient( 'file_editor_hc_' . $token, 1, 60 );
        try {
            return $this->run_loopback_checks( $token );
        } finally {
            delete_transient( 'file_editor_hc_' . $token );
        }
    }
    /**
     * URLs checked after saving a PHP file: several kinds of front-end pages
     * (a fatal error in single.php or 404.php does not show on the home page),
     * an admin page loaded as the current user, and admin-ajax.
     *
     * @param string $token Issued health check token.
     * @return array<int, array{kind: string, label: string, url: string, auth: bool}>
     */
    private function get_loopback_checks( $token ) {
        $pages = array( 'home page' => home_url( '/' ) );

        $post = get_posts( array( 'numberposts' => 1, 'post_type' => 'post', 'post_status' => 'publish', 'fields' => 'ids', 'suppress_filters' => false ) );
        if ( $post ) {
            $pages['latest post'] = get_permalink( $post[0] );
        }
        $page = get_posts( array( 'numberposts' => 1, 'post_type' => 'page', 'post_status' => 'publish', 'fields' => 'ids', 'suppress_filters' => false ) );
        if ( $page ) {
            $pages['latest page'] = get_permalink( $page[0] );
        }
        // A post ID that does not exist: renders the theme's 404 template.
        $pages['404 page'] = add_query_arg( 'p', 2147483647, home_url( '/' ) );

        $checks = array();
        foreach ( array_unique( array_filter( $pages ) ) as $label => $url ) {
            $checks[] = array( 'kind' => 'page', 'label' => $label, 'url' => add_query_arg( 'flmngr_hc', $token, $url ), 'auth' => false );
        }
        // Loaded with the current admin's cookies, so errors in admin-only code show too.
        $checks[] = array( 'kind' => 'page', 'label' => 'admin page', 'url' => add_query_arg( 'flmngr_hc', $token, admin_url( 'profile.php' ) ), 'auth' => true );
        $checks[] = array( 'kind' => 'ajax', 'label' => 'admin-ajax', 'url' => add_query_arg( array( 'action' => 'file_editor_healthcheck', 'token' => $token ), admin_url( 'admin-ajax.php' ) ), 'auth' => false );

        /**
         * Filters the loopback checks run after a PHP file is saved.
         *
         * @param array  $checks Checks: kind ('page' or 'ajax'), label, url, auth.
         * @param string $token  Health check token; page URLs must carry it as flmngr_hc.
         */
        return (array) apply_filters( 'file_editor/healthcheck_checks', $checks, $token );
    }

    /**
     * @param string $token Issued health check token.
     * @return array{error: string|null, unverified: string[]}
     */
    private function run_loopback_checks( $token ) {
        $fatal_re = '/<b>\s*(Fatal error|Parse error)<\/b>|Uncaught (?:ParseError|Error):|На сайте возникла критическая ошибка|There has been a critical error on this website|The site is experiencing technical difficulties/i';
        $unverified = array();
        $started    = microtime( true );

        // Same request settings as WordPress Site Health loopback checks.
        $headers = array( 'Cache-Control' => 'no-cache, no-store', 'Pragma' => 'no-cache' );
        if ( isset( $_SERVER['PHP_AUTH_USER'], $_SERVER['PHP_AUTH_PW'] ) ) {
            $headers['Authorization'] = 'Basic ' . base64_encode( wp_unslash( $_SERVER['PHP_AUTH_USER'] ) . ':' . wp_unslash( $_SERVER['PHP_AUTH_PW'] ) );
        }
        $sslverify = apply_filters( 'https_local_ssl_verify', false );

        foreach ( $this->get_loopback_checks( $token ) as $check ) {
            $label = $check['label'];
            if ( microtime( true ) - $started > 20 ) {
                $unverified[] = $label . ': skipped, time limit';
                continue;
            }
            $resp = wp_remote_get( $check['url'], array(
                'timeout'     => 5,
                'redirection' => 0,
                'sslverify'   => $sslverify,
                'blocking'    => true,
                'headers'     => $headers,
                'cookies'     => ! empty( $check['auth'] ) ? wp_unslash( $_COOKIE ) : array(),
            ) );
            if ( is_wp_error( $resp ) ) {
                $unverified[] = $label . ': ' . $resp->get_error_message();
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code( $resp );
            $body = (string) wp_remote_retrieve_body( $resp );

            $front_marker = '<!-- flmngr-healthcheck:' . $token . ':';
            if ( false !== strpos( $body, $front_marker . 'fatal -->' ) ) {
                return array(
                    /* translators: %s: checked page, e.g. "latest post". */
                    'error'      => sprintf( __( 'A fatal PHP error occurred while loading: %s.', 'file-editor' ), $label ),
                    'unverified' => $unverified,
                );
            }
            if ( false !== strpos( $body, '<!-- flmngr-admin-healthcheck:' . $token . ':fatal -->' ) ) {
                return array( 'error' => __( 'A fatal PHP error occurred during the admin request.', 'file-editor' ), 'unverified' => $unverified );
            }
            if ( 503 !== $code && preg_match( $fatal_re, $body, $m ) ) {
                return array( 'error' => trim( wp_strip_all_tags( $m[0] ) ) . ' (' . $label . ')', 'unverified' => $unverified );
            }

            if ( 'page' === $check['kind'] ) {
                // Verified only when our own "ok" marker came back from a full page load.
                if ( false === strpos( $body, $front_marker . 'ok -->' ) ) {
                    $unverified[] = $label . ': HTTP ' . $code . ( $code >= 300 && $code < 400 ? ', redirect' : ', no health marker in the response' );
                }
                continue;
            }

            $decoded = json_decode( $body, true );
            $ok = 200 === $code
                && isset( $decoded['success'], $decoded['data']['healthcheck'], $decoded['data']['token'] )
                && true === $decoded['success']
                && 'ok' === $decoded['data']['healthcheck']
                && hash_equals( $token, (string) $decoded['data']['token'] );
            if ( ! $ok ) {
                $unverified[] = $label . ': HTTP ' . $code . ', unexpected response';
            }
        }

        return array( 'error' => null, 'unverified' => $unverified );
    }

    private function detect_codemirror_mime( $ext ) {
        $map = array(
            'php'  => 'application/x-httpd-php',
            'js'   => 'text/javascript',
            'mjs'  => 'text/javascript',
            'jsx'  => 'text/javascript',
            'ts'   => 'text/javascript',
            'json' => 'application/json',
            'css'  => 'text/css',
            'scss' => 'text/x-scss',
            'html' => 'text/html',
            'htm'  => 'text/html',
            'twig' => 'text/x-twig',
            'xml'  => 'application/xml',
            'svg'  => 'application/xml',
            'sql'  => 'text/x-sql',
            'md'   => 'text/x-markdown',
        );
        return isset( $map[ $ext ] ) ? $map[ $ext ] : 'text/plain';
    }

    private function quick_php_token_check( $code ) {
        if ( ! function_exists( 'token_get_all' ) ) {
            return null;
        }
        try {
            @token_get_all( $code, TOKEN_PARSE );
        } catch ( \ParseError $e ) {
            return sprintf( __( 'PHP syntax error on line %d: %s', 'file-editor' ), $e->getLine(), $e->getMessage() );
        }
        return null;
    }
}
}
