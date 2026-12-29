<?php
defined( 'ABSPATH' ) || exit;

/**
 * Archive Manager: Create, Inspect, and Extract ZIP archives safely (Zip-Slip & Zip-Bomb protected).
 */
if ( ! class_exists( 'FILE_EDITOR_Archives' ) ) {
class FILE_EDITOR_Archives {

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_action( 'wp_ajax_file_editor_archive_create', array( $this, 'ajax_create_archive' ) );
        add_action( 'wp_ajax_file_editor_archive_list', array( $this, 'ajax_list_archive' ) );
        add_action( 'wp_ajax_file_editor_archive_extract', array( $this, 'ajax_extract_archive' ) );
    }

    public function ajax_create_archive() {
        $this->security->verify_ajax_request();

        $can_mod = $this->security->assert_can_write_file( '', false );
        if ( is_wp_error( $can_mod ) ) {
            wp_send_json_error( array( 'message' => $can_mod->get_error_message() ), 403 );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( array( 'message' => __( 'The PHP ZipArchive extension is not installed.', 'file-editor' ) ), 500 );
        }

        $parent   = isset( $_POST['parent'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['parent'] ) ) : '/';
        $raw_name = isset( $_POST['archive_name'] ) ? trim( (string) wp_unslash( $_POST['archive_name'] ) ) : '';
        $paths    = isset( $_POST['paths'] ) ? (array) wp_unslash( $_POST['paths'] ) : array();

        $resolved_list = array();
        foreach ( $paths as $raw_path ) {
            $resolved = $this->security->resolve_safe_path( $this->security->sanitize_relative_path( $raw_path ), true );
            if ( ! is_wp_error( $resolved ) && ! is_link( $resolved ) ) {
                $resolved_list[] = $resolved;
            }
        }

        if ( empty( $resolved_list ) ) {
            wp_send_json_error( array( 'message' => __( 'No items were selected to archive.', 'file-editor' ) ), 400 );
        }

        $archive_name = '' !== $raw_name ? sanitize_file_name( $raw_name ) : $this->security->build_archive_filename( $resolved_list );
        if ( '' === $archive_name ) {
            $archive_name = $this->security->build_archive_filename( $resolved_list );
        }
        if ( '.zip' !== strtolower( substr( $archive_name, -4 ) ) ) {
            $archive_name .= '.zip';
        }

        $parent_abs = $this->security->resolve_safe_path( $parent, true );
        if ( ! is_wp_error( $parent_abs ) && $this->security->is_read_only_path( $parent_abs ) ) {
            $this->security->log_action( 'blocked_archive_create', $this->security->to_relative_path( $parent_abs ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: archives cannot be created there.', 'file-editor' ) ), 403 );
        }

        $dest_zip = $this->security->resolve_safe_path( rtrim( $parent, '/' ) . '/' . $archive_name, false );
        if ( is_wp_error( $dest_zip ) ) {
            wp_send_json_error( array( 'message' => $dest_zip->get_error_message() ), 400 );
        }

        if ( $this->security->is_read_only_path( $dest_zip ) ) {
            $this->security->log_action( 'blocked_archive_create', $this->security->to_relative_path( $dest_zip ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: archives cannot be created there.', 'file-editor' ) ), 403 );
        }

        $zip = new ZipArchive();
        if ( true !== $zip->open( $dest_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not open the archive for writing.', 'file-editor' ) ), 500 );
        }

        $added = 0;
        foreach ( $resolved_list as $resolved ) {
            $this->pack_recursive( $zip, $resolved, basename( $resolved ) );
            $added++;
        }

        $zip->close();

        $rel_zip = $this->security->to_relative_path( $dest_zip );
        $this->security->log_action( 'archive_create', $rel_zip, $added . ' items' );

        wp_send_json_success( array(
            'archive' => $rel_zip,
            'added'   => $added,
            'size'    => file_exists( $dest_zip ) ? filesize( $dest_zip ) : 0,
        ) );
    }

    private function pack_recursive( ZipArchive $zip, $source, $local_name ) {
        if ( is_link( $source ) ) {
            return;
        }
        $real_source = realpath( $source );
        if ( false === $real_source || ! $this->security->is_within_root( $real_source ) ) {
            return;
        }
        if ( is_dir( $real_source ) ) {
            $zip->addEmptyDir( $local_name );
            $entries = @scandir( $real_source );
            if ( ! is_array( $entries ) ) {
                return;
            }
            foreach ( $entries as $entry ) {
                if ( '.' === $entry || '..' === $entry ) {
                    continue;
                }
                $this->pack_recursive( $zip, $real_source . DIRECTORY_SEPARATOR . $entry, $local_name . '/' . $entry );
            }
        } elseif ( is_file( $real_source ) ) {
            $zip->addFile( $real_source, $local_name );
        }
    }

    public function ajax_list_archive() {
        $this->security->verify_ajax_request();

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( array( 'message' => __( 'The PHP ZipArchive extension is not installed.', 'file-editor' ) ), 500 );
        }

        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'ZIP archive not found.', 'file-editor' ) ), 404 );
        }

        $zip = new ZipArchive();
        if ( true !== $zip->open( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not read the ZIP archive.', 'file-editor' ) ), 400 );
        }

        $entries = array();
        $limit = min( $zip->numFiles, FILE_EDITOR_Security::MAX_ARCHIVE_FILES );
        for ( $i = 0; $i < $limit; $i++ ) {
            $stat = $zip->statIndex( $i );
            $entries[] = array(
                'name'            => $stat['name'],
                'size'            => (int) $stat['size'],
                'compressed_size' => (int) $stat['comp_size'],
                'is_dir'          => '/' === substr( $stat['name'], -1 ),
            );
        }
        $total_entries = $zip->numFiles;
        $zip->close();

        wp_send_json_success( array( 'entries' => $entries, 'total_entries' => $total_entries ) );
    }

    /**
     * Validates a single ZIP entry path against traversal, null bytes, and drive prefixes.
     */
    private function normalize_zip_entry( $raw_name ) {
        $clean = str_replace( array( '\\', "\0" ), array( '/', '' ), (string) $raw_name );
        $clean = preg_replace( '/[\x00-\x1F\x7F]/', '', $clean );
        $is_dir = '/' === substr( $clean, -1 );
        $trimmed = trim( $clean, '/' );
        if ( '' === $trimmed ) {
            return null;
        }
        if ( preg_match( '/^[A-Za-z]:/', $trimmed ) ) {
            return null;
        }
        $segments = explode( '/', $trimmed );
        foreach ( $segments as $seg ) {
            if ( '' === $seg || '.' === $seg || '..' === $seg ) {
                return null;
            }
        }
        return array(
            'path'   => implode( '/', $segments ),
            'name'   => end( $segments ),
            'is_dir' => $is_dir,
        );
    }

    /**
     * Extracts ZIP safely by validating every entry against Zip-Slip, symlink escapes,
     * zip-bombs (file count + streaming byte quotas), protected paths, and silent overwrites.
     */
    public function ajax_extract_archive() {
        $this->security->verify_ajax_request();

        $can_mod = $this->security->assert_can_write_file( '', false );
        if ( is_wp_error( $can_mod ) ) {
            wp_send_json_error( array( 'message' => $can_mod->get_error_message() ), 403 );
        }

        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_send_json_error( array( 'message' => __( 'The PHP ZipArchive extension is not installed.', 'file-editor' ) ), 500 );
        }

        $path       = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $target_rel = isset( $_POST['target'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['target'] ) ) : '';
        $subfolder  = ! empty( $_POST['subfolder'] );
        $policy     = isset( $_POST['policy'] ) ? sanitize_key( wp_unslash( $_POST['policy'] ) ) : ( ! empty( $_POST['overwrite'] ) ? 'overwrite' : 'prompt' );
        if ( ! in_array( $policy, array( 'prompt', 'overwrite', 'skip', 'update' ), true ) ) {
            $policy = 'prompt';
        }

        $zip_file = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $zip_file ) || ! is_file( $zip_file ) ) {
            wp_send_json_error( array( 'message' => __( 'Archive not found.', 'file-editor' ) ), 404 );
        }

        $base_dir = '' !== trim( $target_rel, '/' )
            ? $this->security->resolve_safe_path( $target_rel, false )
            : dirname( $zip_file );

        if ( is_wp_error( $base_dir ) ) {
            wp_send_json_error( array( 'message' => $base_dir->get_error_message() ), 400 );
        }

        $sub_name = $subfolder ? sanitize_file_name( preg_replace( '/\.zip$/i', '', basename( $zip_file ) ) ) : '';
        $dest_dir = $subfolder && '' !== $sub_name
            ? $base_dir . DIRECTORY_SEPARATOR . $sub_name
            : $base_dir;

        if ( $this->security->is_read_only_path( $base_dir ) || $this->security->is_read_only_path( $dest_dir ) ) {
            $this->security->log_action( 'blocked_archive_extract', $this->security->to_relative_path( $zip_file ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: archives cannot be extracted there.', 'file-editor' ) ), 403 );
        }

        if ( ! file_exists( $dest_dir ) ) {
            wp_mkdir_p( $dest_dir );
        }

        $real_dest = realpath( $dest_dir );
        if ( false === $real_dest || ! is_dir( $real_dest ) || ! $this->security->is_within_root( $real_dest ) ) {
            wp_send_json_error( array( 'message' => __( 'The extraction target directory is unavailable.', 'file-editor' ) ), 400 );
        }
        if ( $this->security->is_read_only_path( $real_dest ) ) {
            $this->security->log_action( 'blocked_archive_extract', $this->security->to_relative_path( $zip_file ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: archives cannot be extracted there.', 'file-editor' ) ), 403 );
        }

        $zip = new ZipArchive();
        if ( true !== $zip->open( $zip_file ) ) {
            wp_send_json_error( array( 'message' => __( 'The ZIP archive is invalid or corrupted.', 'file-editor' ) ), 400 );
        }

        if ( $zip->numFiles > FILE_EDITOR_Security::MAX_ARCHIVE_FILES ) {
            $zip->close();
            wp_send_json_error( array(
                'message' => sprintf( __( 'The archive contains too many items (maximum: %d).', 'file-editor' ), FILE_EDITOR_Security::MAX_ARCHIVE_FILES ),
            ), 400 );
        }

        // First pass: check declared sizes, invalid entries, and overwrite conflicts before touching disk.
        $planned_total = 0;
        $conflicts     = array();
        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $raw_name = $zip->getNameIndex( $i );
            $parsed   = $this->normalize_zip_entry( $raw_name );
            if ( ! $parsed || $parsed['is_dir'] ) {
                continue;
            }
            $stat = $zip->statIndex( $i );
            $entry_size = isset( $stat['size'] ) ? (int) $stat['size'] : 0;
            if ( $entry_size > FILE_EDITOR_Security::MAX_ARCHIVE_FILE_BYTES ) {
                $zip->close();
                wp_send_json_error( array( 'message' => __( 'A file in the archive exceeds the 50 MB limit.', 'file-editor' ) ), 400 );
            }
            $planned_total += $entry_size;
            if ( $planned_total > FILE_EDITOR_Security::MAX_ARCHIVE_TOTAL_BYTES ) {
                $zip->close();
                wp_send_json_error( array( 'message' => __( 'The total extracted size exceeds the 200 MB limit.', 'file-editor' ) ), 400 );
            }

            $out_check = $real_dest . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $parsed['path'] );
            if ( file_exists( $out_check ) ) {
                if ( 'prompt' === $policy || ( 'update' === $policy && ! $this->security->is_existing_file_older_than( $out_check, isset( $stat['mtime'] ) ? $stat['mtime'] : 0 ) ) ) {
                    $conflicts[] = $parsed['path'];
                }
            }
        }

        if ( 'prompt' === $policy && ! empty( $conflicts ) ) {
            $zip->close();
            wp_send_json_success( array(
                'extracted' => 0,
                'conflicts' => array_slice( $conflicts, 0, 20 ),
                'conflict_count' => count( $conflicts ),
                'target'    => $this->security->to_relative_path( $real_dest ),
            ) );
        }

        $extracted   = 0;
        $skipped     = 0;
        $total_bytes = 0;

        for ( $i = 0; $i < $zip->numFiles; $i++ ) {
            $raw_name = $zip->getNameIndex( $i );
            $parsed   = $this->normalize_zip_entry( $raw_name );
            if ( ! $parsed ) {
                $skipped++;
                continue;
            }

            $out_path = $real_dest . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $parsed['path'] );
            if ( $this->security->is_read_only_path( $out_path ) ) {
                $skipped++;
                continue;
            }
            if ( $parsed['is_dir'] ) {
                if ( ! file_exists( $out_path ) ) {
                    wp_mkdir_p( $out_path );
                }
                continue;
            }

            $entry_stat = $zip->statIndex( $i );
            $entry_mtime = isset( $entry_stat['mtime'] ) ? (int) $entry_stat['mtime'] : 0;
            if ( file_exists( $out_path ) && ( 'skip' === $policy || ( 'update' === $policy && ! $this->security->is_existing_file_older_than( $out_path, $entry_mtime ) ) ) ) {
                $skipped++;
                continue;
            }

            $can_file = $this->security->assert_can_write_file( $parsed['name'], false );
            if ( is_wp_error( $can_file ) || $this->security->is_protected_system_path( $out_path ) ) {
                $skipped++;
                continue;
            }

            $out_parent = dirname( $out_path );
            if ( ! file_exists( $out_parent ) ) {
                wp_mkdir_p( $out_parent );
            }
            $real_parent = realpath( $out_parent );
            if ( false === $real_parent || ! $this->security->is_within_root( $real_parent, $real_dest ) || is_link( $out_path ) ) {
                $skipped++;
                continue;
            }

            $stream = $zip->getStream( $raw_name );
            if ( ! $stream ) {
                $skipped++;
                continue;
            }

            $safe_out = $real_parent . DIRECTORY_SEPARATOR . basename( $out_path );
            $temp_out = @tempnam( $real_parent, '.flmngr-' );
            $out_fp   = false !== $temp_out ? @fopen( $temp_out, 'wb' ) : false;
            if ( ! $out_fp ) {
                fclose( $stream );
                if ( false !== $temp_out ) {
                    @unlink( $temp_out );
                }
                $skipped++;
                continue;
            }

            $file_bytes = 0;
            $aborted    = false;
            while ( ! feof( $stream ) ) {
                $chunk = fread( $stream, 65536 );
                if ( false === $chunk ) {
                    $aborted = true;
                    break;
                }
                $len = strlen( $chunk );
                $file_bytes  += $len;
                $total_bytes += $len;
                if ( $file_bytes > FILE_EDITOR_Security::MAX_ARCHIVE_FILE_BYTES || $total_bytes > FILE_EDITOR_Security::MAX_ARCHIVE_TOTAL_BYTES ) {
                    $aborted = true;
                    break;
                }
                if ( false === fwrite( $out_fp, $chunk ) ) {
                    $aborted = true;
                    break;
                }
            }

            fclose( $stream );
            fclose( $out_fp );

            if ( $aborted ) {
                @unlink( $temp_out );
                $zip->close();
                wp_send_json_error( array( 'message' => __( 'The archive extraction data limit was exceeded.', 'file-editor' ) ), 400 );
            }

            $mode = file_exists( $safe_out ) ? ( fileperms( $safe_out ) & 0777 ) : 0644;
            @chmod( $temp_out, $mode );
            if ( ! @rename( $temp_out, $safe_out ) ) {
                @unlink( $temp_out );
                $skipped++;
                continue;
            }

            if ( $entry_mtime > 0 ) {
                @touch( $safe_out, $entry_mtime );
            }

            $extracted++;
        }
        $zip->close();

        $rel_dest = $this->security->to_relative_path( $real_dest );
        $this->security->log_action( 'archive_extract', $this->security->to_relative_path( $zip_file ), '-> ' . $rel_dest . ' (' . $extracted . ' extracted, ' . $skipped . ' skipped)' );

        wp_send_json_success( array(
            'extracted' => $extracted,
            'skipped'   => $skipped,
            'target'    => $rel_dest,
        ) );
    }
}
}
