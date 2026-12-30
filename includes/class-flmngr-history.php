<?php
/**
 * File history (backups, audit entries) and search in file contents.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_History' ) ) {
class FILE_EDITOR_History {

    /** Search limits: keep one request well under PHP and proxy timeouts. */
    const SEARCH_MAX_FILES       = 20000;
    const SEARCH_MAX_FILE_BYTES  = 2097152; // 2 MB
    const SEARCH_MAX_RESULTS     = 300;
    const SEARCH_MAX_SECONDS     = 15;
    const SEARCH_SKIP_DIRS       = array( '.git', '.svn', '.hg', 'node_modules', 'file-editor-backups' );
    const RECENT_MAX_FILES       = 100000; // Only mtime is read, so more files fit in the time limit.
    const RECENT_MAX_COLLECT     = 20000;
    const RECENT_MAX_RESULTS     = 500;
    const INDEX_MAX_FILES        = 30000;

    /** Audit actions that change a file's contents. */
    const CONTENT_ACTIONS = array( 'edit_save', 'edit_rollback', 'upload', 'create_file' );

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_action( 'wp_ajax_file_editor_history_list', array( $this, 'ajax_history_list' ) );
        add_action( 'wp_ajax_file_editor_backup_read', array( $this, 'ajax_backup_read' ) );
        add_action( 'wp_ajax_file_editor_search_content', array( $this, 'ajax_search_content' ) );
        add_action( 'wp_ajax_file_editor_recent_files', array( $this, 'ajax_recent_files' ) );
        add_action( 'wp_ajax_file_editor_file_index', array( $this, 'ajax_file_index' ) );
    }

    /**
     * Last content change of a file from the audit log, or null.
     *
     * @param string $rel Relative path.
     * @return array|null
     */
    public function get_last_edit( $rel ) {
        if ( ! $this->security->user_can_view_history() ) { return null; }
        $entries = $this->security->get_audit_entries( $rel, 1, self::CONTENT_ACTIONS );
        return $entries ? $entries[0] : null;
    }

    /**
     * Resolves the file of a history request, or stops with a JSON error.
     *
     * @return string Absolute path.
     */
    private function resolve_requested_file() {
        $path     = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'The file could not be found.', 'file-editor' ) ), 404 );
        }
        return $resolved;
    }

    public function ajax_history_list() {
        $this->security->verify_ajax_request();
        if ( ! $this->security->user_can_view_history() ) {
            wp_send_json_error( array( 'message' => __( 'Access denied for your account or role.', 'file-editor' ) ), 403 );
        }
        $resolved = $this->resolve_requested_file();
        $rel      = $this->security->to_relative_path( $resolved );

        wp_send_json_success( array(
            'path'    => $rel,
            'backups' => $this->security->list_backups( $resolved ),
            'entries' => $this->security->get_audit_entries( $rel, 30 ),
        ) );
    }

    public function ajax_backup_read() {
        $this->security->verify_ajax_request();
        if ( ! $this->security->user_can_view_history() ) {
            wp_send_json_error( array( 'message' => __( 'Access denied for your account or role.', 'file-editor' ) ), 403 );
        }
        $resolved = $this->resolve_requested_file();
        $id       = isset( $_POST['id'] ) ? sanitize_file_name( wp_unslash( $_POST['id'] ) ) : '';

        $content = $this->security->read_backup( $resolved, $id );
        if ( is_wp_error( $content ) ) {
            wp_send_json_error( array( 'message' => $content->get_error_message() ), 404 );
        }
        if ( strlen( $content ) > 32 * 1024 * 1024 ) {
            wp_send_json_error( array( 'message' => __( 'The file exceeds the editor limit (32 MB).', 'file-editor' ) ), 400 );
        }

        wp_send_json_success( array(
            'id'      => $id,
            'content' => $content,
        ) );
    }

    /**
     * Walks the files of a folder and its subfolders, depth-first in name order.
     *
     * Symlinks are never followed and SEARCH_SKIP_DIRS are skipped.
     *
     * @param string   $dir       Absolute folder.
     * @param callable $callback  function( string $abs, string $name ): bool, return false to stop.
     * @param int      $max_files Stop after this many files.
     * @param int      $max_secs  Stop after this many seconds.
     * @return array{scanned: int, stopped: string} stopped: '', 'files', 'time' or 'callback'.
     */
    private function walk_files( $dir, $callback, $max_files, $max_secs ) {
        $started = microtime( true );
        $scanned = 0;
        $stack   = array( $dir );

        while ( $stack ) {
            $current = array_pop( $stack );
            $items   = @scandir( $current );
            if ( ! is_array( $items ) ) {
                continue;
            }
            sort( $items, SORT_STRING );
            $subdirs = array();

            foreach ( $items as $item ) {
                if ( '.' === $item || '..' === $item ) {
                    continue;
                }
                $abs = $current . DIRECTORY_SEPARATOR . $item;
                if ( is_link( $abs ) ) {
                    continue; // Never follow symlinks out of the root.
                }
                if ( is_dir( $abs ) ) {
                    if ( ! in_array( $item, self::SEARCH_SKIP_DIRS, true ) ) {
                        $subdirs[] = $abs;
                    }
                    continue;
                }
                if ( ! is_file( $abs ) ) {
                    continue;
                }
                if ( ++$scanned > $max_files ) {
                    return array( 'scanned' => $max_files, 'stopped' => 'files' );
                }
                if ( 0 === $scanned % 200 && microtime( true ) - $started > $max_secs ) {
                    return array( 'scanned' => $scanned, 'stopped' => 'time' );
                }
                if ( false === call_user_func( $callback, $abs, $item ) ) {
                    return array( 'scanned' => $scanned, 'stopped' => 'callback' );
                }
            }

            for ( $i = count( $subdirs ) - 1; $i >= 0; $i-- ) {
                $stack[] = $subdirs[ $i ];
            }
        }
        return array( 'scanned' => $scanned, 'stopped' => '' );
    }

    /**
     * Resolves the folder of a request, or stops with a JSON error.
     *
     * @return string Absolute folder.
     */
    private function resolve_requested_dir() {
        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '/';
        $dir  = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $dir ) || ! is_dir( $dir ) ) {
            wp_send_json_error( array( 'message' => __( 'Directory not found.', 'file-editor' ) ), 400 );
        }
        return $dir;
    }

    /**
     * Plain-text (not regex) search in the files of a folder and its subfolders.
     */
    public function ajax_search_content() {
        $this->security->verify_ajax_request();

        $query = isset( $_POST['query'] ) ? (string) wp_unslash( $_POST['query'] ) : '';
        $case  = ! empty( $_POST['case'] );

        $query = str_replace( array( "\r", "\n", "\0" ), '', $query );
        if ( strlen( $query ) < 2 || strlen( $query ) > 200 ) {
            wp_send_json_error( array( 'message' => __( 'Enter from 2 to 200 characters to search.', 'file-editor' ) ), 400 );
        }
        $dir = $this->resolve_requested_dir();

        $results = array();
        $walk    = $this->walk_files(
            $dir,
            function( $abs, $name ) use ( $query, $case, &$results ) {
                if ( $this->security->is_binary_extension( $name ) ) {
                    return true;
                }
                $size = @filesize( $abs );
                if ( ! $size || $size > self::SEARCH_MAX_FILE_BYTES ) {
                    return true;
                }
                $this->search_file( $abs, $query, $case, $results );
                return count( $results ) < self::SEARCH_MAX_RESULTS;
            },
            self::SEARCH_MAX_FILES,
            self::SEARCH_MAX_SECONDS
        );

        wp_send_json_success( array(
            'results' => array_slice( $results, 0, self::SEARCH_MAX_RESULTS ),
            'scanned' => $walk['scanned'],
            'stopped' => 'callback' === $walk['stopped'] ? 'results' : $walk['stopped'],
        ) );
    }

    /**
     * Files of a folder and its subfolders changed during the last N days, newest first.
     *
     * All files are included, binary ones too: injected code is often hidden in
     * .ico, .png or .txt files that a PHP file then includes.
     */
    public function ajax_recent_files() {
        $this->security->verify_ajax_request();

        $days = isset( $_POST['days'] ) ? (int) $_POST['days'] : 7;
        $days = max( 1, min( 365, $days ) );
        $dir  = $this->resolve_requested_dir();

        $since       = time() - $days * DAY_IN_SECONDS;
        $uploads     = wp_upload_dir( null, false );
        $uploads_dir = ! empty( $uploads['basedir'] ) ? rtrim( str_replace( '\\', '/', (string) realpath( $uploads['basedir'] ) ), '/' ) : '';
        $found       = array();

        $walk = $this->walk_files(
            $dir,
            function( $abs, $name ) use ( $since, &$found ) {
                $mtime = @filemtime( $abs );
                if ( false !== $mtime && $mtime >= $since ) {
                    $found[] = array( $abs, $name, $mtime );
                }
                return count( $found ) < self::RECENT_MAX_COLLECT;
            },
            self::RECENT_MAX_FILES,
            self::SEARCH_MAX_SECONDS
        );

        usort( $found, function( $a, $b ) {
            return $b[2] <=> $a[2];
        } );

        $results = array();
        foreach ( array_slice( $found, 0, self::RECENT_MAX_RESULTS ) as $f ) {
            $norm    = str_replace( '\\', '/', $f[0] );
            $is_exec = $this->security->is_executable_filename( $f[1] );
            $results[] = array(
                'path'       => $this->security->to_relative_path( $f[0] ),
                'mtime'      => gmdate( 'c', $f[2] ),
                'size'       => (int) @filesize( $f[0] ),
                'exec'       => $is_exec,
                // Executable code inside uploads is a classic sign of a hacked site.
                'suspicious' => $is_exec && '' !== $uploads_dir && 0 === strpos( $norm, $uploads_dir . '/' ),
            );
        }

        wp_send_json_success( array(
            'results' => $results,
            'total'   => count( $found ),
            'scanned' => $walk['scanned'],
            'stopped' => 'callback' === $walk['stopped'] ? 'results' : $walk['stopped'],
        ) );
    }

    /**
     * Paths of the text files under the root, for quick open (Ctrl+P).
     */
    public function ajax_file_index() {
        $this->security->verify_ajax_request();

        $root  = $this->security->get_root_dir();
        $paths = array();
        $walk  = $this->walk_files(
            $root,
            function( $abs, $name ) use ( &$paths ) {
                if ( ! $this->security->is_binary_extension( $name ) ) {
                    $paths[] = $this->security->to_relative_path( $abs );
                }
                return true;
            },
            self::INDEX_MAX_FILES,
            self::SEARCH_MAX_SECONDS
        );

        wp_send_json_success( array(
            'paths'   => $paths,
            'stopped' => $walk['stopped'],
        ) );
    }

    /**
     * Appends matches of one file to $results.
     *
     * @param string $abs     Absolute path.
     * @param string $query   Search text.
     * @param bool   $case    Case-sensitive.
     * @param array  $results Results, by reference.
     */
    private function search_file( $abs, $query, $case, array &$results ) {
        $handle = @fopen( $abs, 'rb' );
        if ( ! $handle ) {
            return;
        }
        $first = fread( $handle, 8192 );
        if ( false === $first || false !== strpos( $first, "\0" ) ) {
            fclose( $handle ); // Binary content.
            return;
        }
        rewind( $handle );

        $rel  = $this->security->to_relative_path( $abs );
        $line = 0;
        while ( false !== ( $text = fgets( $handle ) ) ) {
            $line++;
            $pos = $case ? strpos( $text, $query ) : stripos( $text, $query );
            if ( false === $pos ) {
                continue;
            }
            $text  = rtrim( $text, "\r\n" );
            $start = max( 0, $pos - 80 );
            $results[] = array(
                'path'    => $rel,
                'line'    => $line,
                'preview' => ( $start > 0 ? '…' : '' ) . $this->safe_substr( $text, $start, 220 ),
            );
            if ( count( $results ) >= self::SEARCH_MAX_RESULTS ) {
                break;
            }
        }
        fclose( $handle );
    }

    /**
     * Byte substring that does not end in the middle of a UTF-8 character.
     */
    private function safe_substr( $text, $start, $length ) {
        $part = substr( $text, $start, $length );
        if ( function_exists( 'mb_convert_encoding' ) ) {
            $part = mb_convert_encoding( $part, 'UTF-8', 'UTF-8' );
        }
        return $part;
    }
}
}
