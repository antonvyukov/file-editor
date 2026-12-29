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
            if ( preg_match( '/^[A-Za-z0-9]{20}$/', $token ) ) {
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
            if ( preg_match( '/^[A-Za-z0-9]{20}$/', $token ) ) {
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
            'writable'  => ! $is_readonly && is_writable( $resolved ) && $can_write,
            'readonly'  => $is_readonly,
            'protected' => $is_readonly || $this->security->is_protected_system_path( $resolved ),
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
        if ( in_array( $ext, array( 'php', 'phtml' ), true ) && false !== $previous_content ) {
            $loopback_err = $this->run_loopback_healthcheck();
            if ( $loopback_err ) {
                @file_put_contents( $resolved, $previous_content, LOCK_EX );
                $this->security->log_action( 'edit_rollback', $rel, $loopback_err );
                wp_send_json_error( array(
                    'message' => __( 'The change caused a critical PHP error and was automatically rolled back: ', 'file-editor' ) . $loopback_err,
                    'rolled_back' => true,
                ), 422 );
            }
        }

        $this->security->log_action( 'edit_save', $rel, $written . ' bytes' . ( $backup_ok ? ', backup ok' : '' ) );

        wp_send_json_success( array(
            'saved'  => true,
            'bytes'  => $written,
            'backup' => $backup_ok,
        ) );
    }

    public function ajax_healthcheck() {
        $token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
        if ( ! preg_match( '/^[A-Za-z0-9]{20}$/', $token ) ) {
            wp_send_json_error( array( 'message' => 'Invalid healthcheck token.' ), 400 );
        }
        nocache_headers();
        wp_send_json_success( array( 'healthcheck' => 'ok', 'token' => $token ) );
    }

    /** Checks front-end and admin bootstrap; only explicit PHP fatal output triggers a rollback. */
    private function run_loopback_healthcheck() {
        $token = wp_generate_password( 20, false );
        $checks = array(
            add_query_arg( 'flmngr_hc', $token, home_url( '/' ) ),
            add_query_arg( array( 'action' => 'file_editor_healthcheck', 'token' => $token ), admin_url( 'admin-ajax.php' ) ),
        );
        foreach ( $checks as $url ) {
            $resp = wp_remote_get( $url, array(
                'timeout'     => 5,
                'redirection' => 0,
                'sslverify'   => true,
                'blocking'    => true,
                'headers'     => array( 'Cache-Control' => 'no-cache, no-store', 'Pragma' => 'no-cache' ),
            ) );
            if ( is_wp_error( $resp ) ) {
                continue;
            }
            $code = (int) wp_remote_retrieve_response_code( $resp );
            $body = (string) wp_remote_retrieve_body( $resp );
            $front_marker = '<!-- flmngr-healthcheck:' . $token . ':';
            if ( false !== strpos( $body, $front_marker . 'fatal -->' ) ) {
                return __( 'A fatal PHP error occurred during the front-end request.', 'file-editor' );
            }
            if ( false !== strpos( $body, $front_marker . 'ok -->' ) && preg_match( '/<b>\s*(Fatal error|Parse error)<\/b>|Uncaught (?:ParseError|Error):|На сайте возникла критическая ошибка|There has been a critical error on this website|The site is experiencing technical difficulties/i', $body, $m ) ) {
                return trim( wp_strip_all_tags( $m[0] ) );
            }
            if ( false !== strpos( $body, '<!-- flmngr-admin-healthcheck:' . $token . ':fatal -->' ) ) {
                return __( 'A fatal PHP error occurred during the admin request.', 'file-editor' );
            }
            if ( 503 !== $code && preg_match( '/<b>\s*(Fatal error|Parse error)<\/b>|Uncaught (?:ParseError|Error):|На сайте возникла критическая ошибка|There has been a critical error on this website|The site is experiencing technical difficulties/i', $body, $m ) ) {
                return trim( wp_strip_all_tags( $m[0] ) );
            }
            if ( false !== strpos( $url, 'file_editor_healthcheck' ) ) {
                $decoded = json_decode( $body, true );
                if ( 200 === $code && isset( $decoded['success'], $decoded['data']['healthcheck'], $decoded['data']['token'] ) && true === $decoded['success'] && 'ok' === $decoded['data']['healthcheck'] && hash_equals( $token, (string) $decoded['data']['token'] ) ) {
                    continue;
                }
            }
            if ( 503 === $code ) {
                continue;
            }
        }
        return null;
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
