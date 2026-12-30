<?php
defined( 'ABSPATH' ) || exit;

/**
 * Autonomous WordPress File Manager backend: directory tree, CRUD, upload/download, and media streaming.
 */
if ( ! class_exists( 'FILE_EDITOR_Backend' ) ) {
class FILE_EDITOR_Backend {

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_action( 'wp_ajax_file_editor_dir_tree', array( $this, 'ajax_dir_tree' ) );
        add_action( 'wp_ajax_file_editor_list_dir', array( $this, 'ajax_list_dir' ) );
        add_action( 'wp_ajax_file_editor_folder_size', array( $this, 'ajax_folder_size' ) );
        add_action( 'wp_ajax_file_editor_create_item', array( $this, 'ajax_create_item' ) );
        add_action( 'wp_ajax_file_editor_duplicate_item', array( $this, 'ajax_duplicate_item' ) );
        add_action( 'wp_ajax_file_editor_rename_item', array( $this, 'ajax_rename_item' ) );
        add_action( 'wp_ajax_file_editor_delete_items', array( $this, 'ajax_delete_items' ) );
        add_action( 'wp_ajax_file_editor_upload_files', array( $this, 'ajax_upload_files' ) );
        add_action( 'wp_ajax_file_editor_download_file', array( $this, 'ajax_download_file' ) );
        add_action( 'wp_ajax_file_editor_download_batch_zip', array( $this, 'ajax_download_batch_zip' ) );
        add_action( 'wp_ajax_file_editor_media_stream', array( $this, 'ajax_media_stream' ) );
    }

    /**
     * Returns subdirectories of a given path for the sidebar folder tree.
     */
    public function ajax_dir_tree() {
        $this->security->verify_ajax_request();
        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '/';
        $depth = isset( $_POST['depth'] ) ? min( 3, max( 1, (int) $_POST['depth'] ) ) : 2;
        $resolved = $this->security->resolve_safe_path( $path, true );

        if ( is_wp_error( $resolved ) || ! is_dir( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'Directory not found.', 'file-editor' ) ), 400 );
        }

        wp_send_json_success( array(
            'path'    => $this->security->to_relative_path( $resolved ),
            'folders' => $this->scan_folders_tree( $resolved, $depth ),
        ) );
    }

    private function scan_folders_tree( $dir, $max_depth, $current_depth = 1, &$remaining = null ) {
        if ( null === $remaining ) {
            $remaining = FILE_EDITOR_Security::MAX_DIRECTORY_SCAN_ITEMS;
        }
        $folders = array();
        if ( ! is_dir( $dir ) || ! is_readable( $dir ) || is_link( $dir ) ) {
            return $folders;
        }
        try {
            $entries = new DirectoryIterator( $dir );
        } catch ( UnexpectedValueException $e ) {
            return $folders;
        }

        foreach ( $entries as $entry ) {
            if ( $entry->isDot() ) {
                continue;
            }
            if ( $remaining <= 0 ) {
                break;
            }
            $remaining--;
            $full = $entry->getPathname();
            $name = $entry->getFilename();
            if ( $entry->isLink() || ! $entry->isDir() ) {
                continue;
            }
            $real_full = realpath( $full );
            if ( false === $real_full || ! $this->security->is_within_root( $real_full ) ) {
                continue;
            }
            $has_sub = false;
            try {
                $sub_entries = new DirectoryIterator( $real_full );
                foreach ( $sub_entries as $sub ) {
                    if ( $remaining <= 0 ) {
                        break;
                    }
                    if ( $sub->isDot() ) {
                        continue;
                    }
                    $remaining--;
                    if ( ! $sub->isLink() && $sub->isDir() ) {
                        $has_sub = true;
                        break;
                    }
                }
            } catch ( UnexpectedValueException $e ) {
                // An unreadable child is represented without expandable children.
            }
            $node = array(
                'name'        => $name,
                'path'        => $this->security->to_relative_path( $real_full ),
                'protected'   => $this->security->is_protected_system_path( $real_full ) || $this->security->contains_protected_path( $real_full ),
                'readOnly'    => $this->security->is_read_only_path( $real_full ),
                'hasChildren' => $has_sub,
                'children'    => ( $current_depth < $max_depth && $has_sub )
                    ? $this->scan_folders_tree( $real_full, $max_depth, $current_depth + 1, $remaining )
                    : array(),
            );
            $folders[] = $node;
        }

        usort( $folders, function( $a, $b ) {
            return strcasecmp( $a['name'], $b['name'] );
        } );

        return $folders;
    }

    private function scan_directory_items( $dir ) {
        $items = array();
        $truncated = false;
        if ( ! is_dir( $dir ) || ! is_readable( $dir ) || is_link( $dir ) ) {
            return array( 'items' => $items, 'truncated' => false );
        }
        try {
            $entries = new DirectoryIterator( $dir );
        } catch ( UnexpectedValueException $e ) {
            return array( 'items' => $items, 'truncated' => false );
        }
        $remaining = FILE_EDITOR_Security::MAX_DIRECTORY_SCAN_ITEMS;
        foreach ( $entries as $entry ) {
            if ( $entry->isDot() ) {
                continue;
            }
            if ( $remaining-- <= 0 ) {
                $truncated = true;
                break;
            }
            $full = $entry->getPathname();
            $entry = $entry->getFilename();
            if ( is_link( $full ) ) {
                $link_real = realpath( $full );
                if ( false === $link_real || ! $this->security->is_within_root( $link_real ) ) {
                    continue;
                }
            }
            $is_dir = is_dir( $full );
            $is_read_only = $this->security->is_read_only_path( $full );
            $is_protected = $is_read_only || $this->security->is_protected_system_path( $full ) || ( $is_dir && $this->security->contains_protected_path( $full ) );
            $items[] = array(
                'name'       => $entry,
                'path'       => $this->security->to_relative_path( $full ),
                'type'       => $is_dir ? 'folder' : 'file',
                'size'       => $is_dir ? 0 : (int) @filesize( $full ),
                'modifiedAt' => gmdate( 'Y-m-d H:i:s', (int) @filemtime( $full ) ),
                'ext'        => $is_dir ? '' : strtolower( pathinfo( $entry, PATHINFO_EXTENSION ) ),
                'protected'  => $is_protected,
                'readOnly'   => $is_read_only,
                'isBinary'   => ! $is_dir && $this->security->is_binary_file( $full ),
                'writable'   => ! $is_read_only && is_writable( $full ),
                'url'        => $this->security->get_root_url() . $this->security->to_relative_path( $full ),
            );
        }

        usort( $items, function( $a, $b ) {
            if ( $a['type'] !== $b['type'] ) {
                return 'folder' === $a['type'] ? -1 : 1;
            }
            return strcasecmp( $a['name'], $b['name'] );
        } );

        return array( 'items' => $items, 'truncated' => $truncated );
    }

    public function ajax_list_dir() {
        $this->security->verify_ajax_request();
        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '/';
        $resolved = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $resolved ) ) {
            wp_send_json_error( array( 'message' => $resolved->get_error_message() ), 400 );
        }
        $scan = $this->scan_directory_items( $resolved );
        wp_send_json_success( array(
            'path'     => $this->security->to_relative_path( $resolved ),
            'readOnly' => $this->security->is_read_only_path( $resolved ),
            'items'    => $scan['items'],
            'truncated' => $scan['truncated'],
        ) );
    }

    /**
     * Recursively calculates total folder size in bytes, file count, and subfolder count.
     */
    public function ajax_folder_size() {
        $this->security->verify_ajax_request();
        $path = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );

        if ( is_wp_error( $resolved ) || ! is_dir( $resolved ) ) {
            wp_send_json_error( array( 'message' => __( 'Folder not found.', 'file-editor' ) ), 404 );
        }

        $stats = $this->calculate_dir_stats( $resolved );

        wp_send_json_success( array(
            'path'    => $this->security->to_relative_path( $resolved ),
            'name'    => basename( $resolved ),
            'bytes'   => $stats['bytes'],
            'files'   => $stats['files'],
            'folders' => $stats['folders'],
            'truncated' => $stats['truncated'],
        ) );
    }

    private function calculate_dir_stats( $dir, &$remaining = null, $depth = 0 ) {
        if ( null === $remaining ) {
            $remaining = FILE_EDITOR_Security::MAX_DIRECTORY_SCAN_ITEMS;
        }
        $bytes   = 0;
        $files   = 0;
        $folders = 0;
        $truncated = $depth > 128;

        if ( $truncated ) {
            return array( 'bytes' => 0, 'files' => 0, 'folders' => 0, 'truncated' => true );
        }

        if ( ! is_dir( $dir ) || ! is_readable( $dir ) || is_link( $dir ) ) {
            return array( 'bytes' => 0, 'files' => 0, 'folders' => 0, 'truncated' => false );
        }

        try {
            $entries = new DirectoryIterator( $dir );
        } catch ( UnexpectedValueException $e ) {
            return array( 'bytes' => 0, 'files' => 0, 'folders' => 0, 'truncated' => false );
        }

        foreach ( $entries as $entry ) {
            if ( $entry->isDot() ) {
                continue;
            }
            if ( $remaining <= 0 ) {
                $truncated = true;
                break;
            }
            $remaining--;
            $full = $entry->getPathname();
            if ( $entry->isLink() ) {
                continue;
            }
            if ( $entry->isDir() ) {
                $folders++;
                $sub = $this->calculate_dir_stats( $full, $remaining, $depth + 1 );
                $bytes   += $sub['bytes'];
                $files   += $sub['files'];
                $folders += $sub['folders'];
                $truncated = $truncated || $sub['truncated'];
            } elseif ( $entry->isFile() ) {
                $files++;
                $bytes += (int) @filesize( $full );
            }
        }

        return array(
            'bytes'   => $bytes,
            'files'   => $files,
            'folders' => $folders,
            'truncated' => $truncated,
        );
    }

    public function ajax_create_item() {
        $this->security->verify_ajax_request();
        $parent = isset( $_POST['parent'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['parent'] ) ) : '/';
        $raw_name = isset( $_POST['name'] ) ? wp_unslash( $_POST['name'] ) : '';
        $name   = sanitize_file_name( $raw_name );
        $type   = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : 'file';

        if ( empty( $name ) ) {
            wp_send_json_error( array( 'message' => __( 'The file or folder name cannot be empty.', 'file-editor' ) ), 400 );
        }

        $can_write = $this->security->assert_can_write_file( 'folder' === $type ? '' : $name, false );
        if ( is_wp_error( $can_write ) ) {
            wp_send_json_error( array( 'message' => $can_write->get_error_message() ), 403 );
        }

        $parent_abs = $this->security->resolve_safe_path( $parent, true );
        if ( is_wp_error( $parent_abs ) || ! is_dir( $parent_abs ) ) {
            wp_send_json_error( array( 'message' => __( 'Parent directory not found.', 'file-editor' ) ), 400 );
        }

        if ( $this->security->is_read_only_path( $parent_abs ) ) {
            $this->security->log_action( 'blocked_create', $this->security->to_relative_path( $parent_abs ) . '/' . $name, 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: creating files and folders is not allowed.', 'file-editor' ) ), 403 );
        }

        $target = $this->security->resolve_safe_path( rtrim( $parent, '/' ) . '/' . $name, false );
        if ( is_wp_error( $target ) ) {
            wp_send_json_error( array( 'message' => $target->get_error_message() ), 400 );
        }

        if ( $this->security->is_read_only_path( $target ) ) {
            $this->security->log_action( 'blocked_create', $this->security->to_relative_path( $target ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: creating files and folders is not allowed.', 'file-editor' ) ), 403 );
        }

        if ( file_exists( $target ) ) {
            wp_send_json_error( array( 'message' => __( 'An item with this name already exists.', 'file-editor' ) ), 409 );
        }

        if ( 'folder' === $type ) {
            $ok = wp_mkdir_p( $target );
        } else {
            $initial = '.php' === strtolower( substr( $name, -4 ) ) ? "<?php\ndefined( 'ABSPATH' ) || exit;\n\n" : '';
            $ok = false !== @file_put_contents( $target, $initial );
        }

        if ( ! $ok ) {
            wp_send_json_error( array( 'message' => __( 'Could not create the item. Check write permissions.', 'file-editor' ) ), 500 );
        }

        $rel = $this->security->to_relative_path( $target );
        $this->security->log_action( 'create_' . $type, $rel );

        wp_send_json_success( array(
            'path' => $rel,
            'type' => $type,
        ) );
    }

    /** Creates a safe copy of one file or folder next to the original. */
    public function ajax_duplicate_item() {
        $this->security->verify_ajax_request();

        $path   = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $source = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $source ) || '/' === $this->security->to_relative_path( $source ) ) {
            wp_send_json_error( array( 'message' => __( 'File or directory not found.', 'file-editor' ) ), 400 );
        }

        if ( is_link( $source ) || $this->security->is_read_only_path( $source ) ) {
            wp_send_json_error( array( 'message' => __( 'This item cannot be duplicated.', 'file-editor' ) ), 403 );
        }
        if ( $this->security->is_protected_system_path( $source ) || $this->security->contains_protected_path( $source ) ) {
            wp_send_json_error( array( 'message' => __( 'This system file or directory is protected from duplication.', 'file-editor' ) ), 403 );
        }

        $can_modify = $this->security->assert_can_modify_existing_path( $source );
        if ( is_wp_error( $can_modify ) ) {
            wp_send_json_error( array( 'message' => $can_modify->get_error_message() ), 403 );
        }

        $name = basename( $source );
        $duplicate_name = $this->build_duplicate_name( $name, is_dir( $source ) );
        // A folder copy only duplicates files that already exist; only file names are checked.
        $can_write = $this->security->assert_can_write_file( is_dir( $source ) ? '' : $duplicate_name, false );
        if ( is_wp_error( $can_write ) ) {
            wp_send_json_error( array( 'message' => $can_write->get_error_message() ), 403 );
        }

        $parent = dirname( $source );
        if ( $this->security->is_read_only_path( $parent ) || ! is_writable( $parent ) ) {
            wp_send_json_error( array( 'message' => __( 'The destination directory is not writable.', 'file-editor' ) ), 403 );
        }

        $destination = $parent . DIRECTORY_SEPARATOR . $duplicate_name;
        if ( file_exists( $destination ) || is_link( $destination ) ) {
            wp_send_json_error( array( 'message' => __( 'An item with the duplicate name already exists.', 'file-editor' ) ), 409 );
        }

        $remaining = FILE_EDITOR_Security::MAX_DIRECTORY_SCAN_ITEMS;
        if ( ! $this->copy_item_recursive( $source, $destination, $remaining ) ) {
            $this->recursive_delete( $destination );
            wp_send_json_error( array( 'message' => __( 'Could not duplicate the item. It may contain unsupported files or exceed the safe copy limit.', 'file-editor' ) ), 500 );
        }

        $relative_destination = $this->security->to_relative_path( $destination );
        $this->security->log_action( 'duplicate', $this->security->to_relative_path( $source ), '-> ' . $relative_destination );
        wp_send_json_success( array(
            'path' => $relative_destination,
            'name' => $duplicate_name,
            'type' => is_dir( $source ) ? 'folder' : 'file',
        ) );
    }

    /** Adds -copy before a file extension, or at the end of a directory name. */
    private function build_duplicate_name( $name, $is_directory ) {
        if ( $is_directory ) {
            return $name . '-copy';
        }
        $extension = pathinfo( $name, PATHINFO_EXTENSION );
        if ( '' === $extension || ( '.' === substr( $name, 0, 1 ) && false === strpos( substr( $name, 1 ), '.' ) ) ) {
            return $name . '-copy';
        }
        $base = substr( $name, 0, -strlen( $extension ) - 1 );
        return $base . '-copy.' . $extension;
    }

    /** Copies files and directories without following symlinks or special filesystem entries. */
    private function copy_item_recursive( $source, $destination, &$remaining, $depth = 0 ) {
        if ( $depth > 128 || $remaining-- <= 0 || is_link( $source ) || ! is_readable( $source ) ) {
            return false;
        }
        if ( is_dir( $source ) ) {
            if ( ! @mkdir( $destination, 0755 ) ) {
                return false;
            }
            $entries = @scandir( $source );
            if ( ! is_array( $entries ) ) {
                return false;
            }
            foreach ( $entries as $entry ) {
                if ( '.' === $entry || '..' === $entry ) {
                    continue;
                }
                if ( ! $this->copy_item_recursive( $source . DIRECTORY_SEPARATOR . $entry, $destination . DIRECTORY_SEPARATOR . $entry, $remaining, $depth + 1 ) ) {
                    return false;
                }
            }
            @chmod( $destination, fileperms( $source ) & 0777 );
            return true;
        }
        if ( ! is_file( $source ) ) {
            return false;
        }
        $source_handle = @fopen( $source, 'rb' );
        $destination_handle = @fopen( $destination, 'xb' );
        if ( false === $source_handle || false === $destination_handle ) {
            if ( is_resource( $source_handle ) ) {
                fclose( $source_handle );
            }
            if ( is_resource( $destination_handle ) ) {
                fclose( $destination_handle );
            }
            return false;
        }
        $copied = false !== stream_copy_to_stream( $source_handle, $destination_handle );
        fclose( $source_handle );
        fclose( $destination_handle );
        if ( ! $copied ) {
            return false;
        }
        @chmod( $destination, fileperms( $source ) & 0777 );
        @touch( $destination, (int) @filemtime( $source ) );
        return true;
    }

    public function ajax_rename_item() {
        $this->security->verify_ajax_request();
        $path     = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '';
        $new_name = isset( $_POST['new_name'] ) ? sanitize_file_name( wp_unslash( $_POST['new_name'] ) ) : '';

        if ( empty( $new_name ) ) {
            wp_send_json_error( array( 'message' => __( 'The name cannot be empty.', 'file-editor' ) ), 400 );
        }

        $source = $this->security->resolve_safe_path( $path, true );
        if ( is_wp_error( $source ) ) {
            wp_send_json_error( array( 'message' => $source->get_error_message() ), 400 );
        }

        if ( $this->security->is_read_only_path( $source ) ) {
            $this->security->log_action( 'blocked_rename', $this->security->to_relative_path( $source ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: renaming is not allowed.', 'file-editor' ) ), 403 );
        }

        if ( $this->security->is_protected_system_path( $source ) || $this->security->contains_protected_path( $source ) ) {
            $this->security->log_action( 'blocked_rename', $this->security->to_relative_path( $source ), 'protected_system_path' );
            wp_send_json_error( array( 'message' => __( 'This system file or directory is protected from renaming. Code editing is still available.', 'file-editor' ) ), 403 );
        }

        $can_modify = $this->security->assert_can_modify_existing_path( $source );
        if ( is_wp_error( $can_modify ) ) {
            wp_send_json_error( array( 'message' => $can_modify->get_error_message() ), 403 );
        }

        // Folder names have no file type; only file names are checked.
        $can_write = $this->security->assert_can_write_file( is_dir( $source ) ? '' : $new_name, false );
        if ( is_wp_error( $can_write ) ) {
            wp_send_json_error( array( 'message' => $can_write->get_error_message() ), 403 );
        }

        $dest = dirname( $source ) . DIRECTORY_SEPARATOR . $new_name;
        if ( file_exists( $dest ) ) {
            wp_send_json_error( array( 'message' => __( 'An item with the target name already exists.', 'file-editor' ) ), 409 );
        }

        if ( ! @rename( $source, $dest ) ) {
            wp_send_json_error( array( 'message' => __( 'Could not rename the item.', 'file-editor' ) ), 500 );
        }

        $old_rel = $this->security->to_relative_path( $source );
        $new_rel = $this->security->to_relative_path( $dest );
        $this->security->log_action( 'rename', $old_rel, '-> ' . $new_rel );

        wp_send_json_success( array( 'path' => $new_rel ) );
    }

    public function ajax_delete_items() {
        $this->security->verify_ajax_request();

        $can_write = $this->security->assert_can_write_file( '', false );
        if ( is_wp_error( $can_write ) ) {
            wp_send_json_error( array( 'message' => $can_write->get_error_message() ), 403 );
        }

        $paths   = isset( $_POST['paths'] ) ? (array) wp_unslash( $_POST['paths'] ) : array();
        $deleted = 0;
        $blocked = array();

        foreach ( $paths as $raw_path ) {
            $resolved = $this->security->resolve_safe_path( $this->security->sanitize_relative_path( $raw_path ), true );
            if ( is_wp_error( $resolved ) ) {
                continue;
            }
            $rel = $this->security->to_relative_path( $resolved );
            if ( $this->security->is_read_only_path( $resolved ) ) {
                $blocked[] = $rel;
                $this->security->log_action( 'blocked_delete', $rel, 'read_only_core_path' );
                continue;
            }
            if ( $this->security->is_protected_system_path( $resolved ) || $this->security->contains_protected_path( $resolved ) ) {
                $blocked[] = $rel;
                $this->security->log_action( 'blocked_delete', $rel, 'protected_system_path' );
                continue;
            }
            $can_modify = $this->security->assert_can_modify_existing_path( $resolved );
            if ( is_wp_error( $can_modify ) ) {
                $blocked[] = $rel;
                $this->security->log_action( 'blocked_delete', $rel, $can_modify->get_error_code() );
                continue;
            }
            if ( $this->recursive_delete( $resolved ) ) {
                $deleted++;
                $this->security->log_action( 'delete', $rel );
            }
        }

        if ( 0 === $deleted && ! empty( $blocked ) ) {
            wp_send_json_error( array(
                'message' => __( 'Deletion blocked: selected WordPress system files or directories are protected (wp-admin and wp-includes are read-only).', 'file-editor' ),
                'blocked' => $blocked,
            ), 403 );
        }

        wp_send_json_success( array(
            'deleted' => $deleted,
            'blocked' => $blocked,
        ) );
    }

    private function recursive_delete( $target ) {
        if ( $this->security->is_read_only_path( $target ) || $this->security->is_protected_system_path( $target ) || $this->security->contains_protected_path( $target ) ) {
            return false;
        }
        // Unlink symlinks without descending into symlinked external directories.
        if ( is_link( $target ) ) {
            return @unlink( $target );
        }
        if ( is_dir( $target ) ) {
            $entries = @scandir( $target );
            if ( ! is_array( $entries ) ) {
                return false;
            }
            foreach ( $entries as $entry ) {
                if ( '.' === $entry || '..' === $entry ) {
                    continue;
                }
                $this->recursive_delete( $target . DIRECTORY_SEPARATOR . $entry );
            }
            return @rmdir( $target );
        }
        return @unlink( $target );
    }

    /**
     * Multi-file upload handler with size limits, executable guards, and overwrite confirmation.
     */
    public function ajax_upload_files() {
        $this->security->verify_ajax_request();

        $can_mod = $this->security->assert_can_write_file( '', false );
        if ( is_wp_error( $can_mod ) ) {
            wp_send_json_error( array( 'message' => $can_mod->get_error_message() ), 403 );
        }

        $target_dir_rel = isset( $_POST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_POST['path'] ) ) : '/';
        $policy         = isset( $_POST['policy'] ) ? sanitize_key( wp_unslash( $_POST['policy'] ) ) : ( ! empty( $_POST['overwrite'] ) ? 'overwrite' : 'prompt' );
        if ( ! in_array( $policy, array( 'prompt', 'overwrite', 'skip', 'update' ), true ) ) {
            $policy = 'prompt';
        }
        $target_dir     = $this->security->resolve_safe_path( $target_dir_rel, true );

        if ( is_wp_error( $target_dir ) || ! is_dir( $target_dir ) ) {
            wp_send_json_error( array( 'message' => __( 'Target directory not found.', 'file-editor' ) ), 400 );
        }

        if ( $this->security->is_read_only_path( $target_dir ) ) {
            $this->security->log_action( 'blocked_upload', $this->security->to_relative_path( $target_dir ), 'read_only_core_path' );
            wp_send_json_error( array( 'message' => __( 'wp-admin and wp-includes are read-only: file uploads are not allowed.', 'file-editor' ) ), 403 );
        }

        if ( empty( $_FILES['files'] ) ) {
            wp_send_json_error( array( 'message' => __( 'No files were received for upload.', 'file-editor' ) ), 400 );
        }

        $options   = $this->security->get_options();
        $max_bytes = max( 1, (int) $options['max_upload_mb'] ) * 1024 * 1024;
        $uploaded  = array();
        $conflicts = array();
        $errors    = array();
        $skipped   = 0;

        $files = $_FILES['files'];
        $count = is_array( $files['name'] ) ? count( $files['name'] ) : 1;
        $file_mtimes = isset( $_POST['file_mtimes'] ) ? (array) wp_unslash( $_POST['file_mtimes'] ) : array();

        // Ask before moving any files, so a mixed batch is never partially uploaded before confirmation.
        if ( 'prompt' === $policy ) {
            for ( $i = 0; $i < $count; $i++ ) {
                $name = is_array( $files['name'] ) ? $files['name'][ $i ] : $files['name'];
                $safe_name = sanitize_file_name( $name );
                if ( '' !== $safe_name && file_exists( $target_dir . DIRECTORY_SEPARATOR . $safe_name ) ) {
                    $conflicts[] = $safe_name;
                }
            }
            if ( $conflicts ) {
                wp_send_json_success( array( 'uploaded' => array(), 'conflicts' => array_values( array_unique( $conflicts ) ), 'errors' => array(), 'skipped' => 0 ) );
            }
        }

        for ( $i = 0; $i < $count; $i++ ) {
            $name = is_array( $files['name'] ) ? $files['name'][ $i ] : $files['name'];
            $tmp  = is_array( $files['tmp_name'] ) ? $files['tmp_name'][ $i ] : $files['tmp_name'];
            $size = is_array( $files['size'] ) ? (int) $files['size'][ $i ] : (int) $files['size'];
            $err  = is_array( $files['error'] ) ? (int) $files['error'][ $i ] : (int) $files['error'];

            if ( UPLOAD_ERR_OK !== $err ) {
                $errors[] = $name . ': ' . __( 'upload error #', 'file-editor' ) . $err;
                continue;
            }
            if ( $size > $max_bytes ) {
                $errors[] = $name . __( ' exceeds the ', 'file-editor' ) . $options['max_upload_mb'] . __( ' MB limit', 'file-editor' );
                continue;
            }

            $safe_name = sanitize_file_name( $name );
            if ( '' === $safe_name ) {
                $errors[] = $name . ': ' . __( 'invalid file name', 'file-editor' );
                continue;
            }

            $can_file = $this->security->assert_can_write_file( $safe_name, false );
            if ( is_wp_error( $can_file ) ) {
                $errors[] = $safe_name . ': ' . $can_file->get_error_message();
                continue;
            }

            $dest = $target_dir . DIRECTORY_SEPARATOR . $safe_name;
            $destination_exists = file_exists( $dest );

            if ( $this->security->is_protected_system_path( $dest ) ) {
                $errors[] = $safe_name . ': ' . __( 'system files cannot be overwritten by uploads (open the file in the code editor)', 'file-editor' );
                continue;
            }

            if ( file_exists( $dest ) && 'prompt' === $policy ) {
                $conflicts[] = $safe_name;
                continue;
            }

            if ( file_exists( $dest ) && 'skip' === $policy ) {
                $skipped++;
                continue;
            }
            if ( file_exists( $dest ) && 'update' === $policy ) {
                $source_mtime = isset( $file_mtimes[ $i ] ) && is_numeric( $file_mtimes[ $i ] ) ? (int) floor( (float) $file_mtimes[ $i ] / 1000 ) : 0;
                if ( ! $this->security->is_existing_file_older_than( $dest, $source_mtime ) ) {
                    $skipped++;
                    continue;
                }
            }

            if ( @move_uploaded_file( $tmp, $dest ) ) {
                if ( isset( $file_mtimes[ $i ] ) && is_numeric( $file_mtimes[ $i ] ) && (float) $file_mtimes[ $i ] > 0 ) {
                    @touch( $dest, (int) floor( (float) $file_mtimes[ $i ] / 1000 ) );
                }
                $rel = $this->security->to_relative_path( $dest );
                $uploaded[] = $rel;
                $this->security->log_action( 'upload', $rel, $destination_exists ? 'overwrite' : 'new' );
            } else {
                $errors[] = $safe_name . ': ' . __( 'could not save the file', 'file-editor' );
            }
        }

        wp_send_json_success( array(
            'uploaded'  => $uploaded,
            'conflicts' => $conflicts,
            'errors'    => $errors,
            'skipped'   => $skipped,
        ) );
    }

    /**
     * Streams a single file as an attachment download (accepts POST or GET).
     */
    public function ajax_download_file() {
        $this->security->verify_ajax_request();
        $path = isset( $_REQUEST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_REQUEST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );

        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            wp_die( esc_html__( 'File not found.', 'file-editor' ), 404 );
        }

        $this->security->log_action( 'download', $this->security->to_relative_path( $resolved ) );

        $filename = basename( $resolved );
        header( 'Content-Description: File Transfer' );
        header( 'Content-Type: application/octet-stream' );
        header( 'X-Content-Type-Options: nosniff' );
        header( $this->attachment_disposition( $filename ) );
        header( 'Content-Length: ' . filesize( $resolved ) );
        header( 'Cache-Control: no-cache, must-revalidate' );

        while ( ob_get_level() ) {
            if ( ! @ob_end_clean() ) {
                break;
            }
        }
        readfile( $resolved );
        exit;
    }

    /**
     * Streams image, audio, and video files inline with strict XSS/CSP hardening on SVG.
     */
    public function ajax_media_stream() {
        $this->security->verify_ajax_request();
        $path = isset( $_REQUEST['path'] ) ? $this->security->sanitize_relative_path( wp_unslash( $_REQUEST['path'] ) ) : '';
        $resolved = $this->security->resolve_safe_path( $path, true );

        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            status_header( 404 );
            exit;
        }

        $ext = strtolower( pathinfo( $resolved, PATHINFO_EXTENSION ) );
        $mime_map = array(
            'png'  => 'image/png',
            'jpg'  => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif'  => 'image/gif',
            'webp' => 'image/webp',
            'svg'  => 'image/svg+xml',
            'avif' => 'image/avif',
            'ico'  => 'image/x-icon',
            'bmp'  => 'image/bmp',
            'mp3'  => 'audio/mpeg',
            'wav'  => 'audio/wav',
            'ogg'  => 'audio/ogg',
            'weba' => 'audio/webm',
            'm4a'  => 'audio/mp4',
            'aac'  => 'audio/aac',
            'flac' => 'audio/flac',
            'mp4'  => 'video/mp4',
            'm4v'  => 'video/mp4',
            'webm' => 'video/webm',
            'ogv'  => 'video/ogg',
            'mov'  => 'video/quicktime',
        );

        if ( ! isset( $mime_map[ $ext ] ) ) {
            status_header( 415 );
            exit;
        }

        $size = filesize( $resolved );
        $mime = $mime_map[ $ext ];
        header( 'Content-Type: ' . $mime );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Referrer-Policy: no-referrer' );
        if ( 'svg' === $ext ) {
            header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox" );
        }
        $range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
        $byte_range = '' !== $range ? $this->parse_byte_range( $range, $size ) : null;

        if ( false === $byte_range ) {
            status_header( 416 );
            header( "Content-Range: bytes */{$size}" );
            exit;
        }

        header( 'Accept-Ranges: bytes' );
        header( 'Cache-Control: private, max-age=3600' );
        if ( ob_get_level() ) {
            ob_end_clean();
        }

        if ( is_array( $byte_range ) ) {
            list( $start, $end ) = $byte_range;
            $length = $end - $start + 1;
            $fp = @fopen( $resolved, 'rb' );
            if ( false === $fp || 0 !== fseek( $fp, $start ) ) {
                if ( is_resource( $fp ) ) {
                    fclose( $fp );
                }
                status_header( 500 );
                exit;
            }
            status_header( 206 );
            header( "Content-Range: bytes {$start}-{$end}/{$size}" );
            header( 'Content-Length: ' . $length );
            $left = $length;
            while ( $left > 0 && ! feof( $fp ) ) {
                $chunk = fread( $fp, min( 1048576, $left ) );
                if ( false === $chunk || '' === $chunk ) {
                    break;
                }
                echo $chunk;
                $left -= strlen( $chunk );
            }
            fclose( $fp );
            exit;
        }

        header( 'Content-Length: ' . $size );
        readfile( $resolved );
        exit;
    }

    /**
     * Parses one RFC 7233 byte range, returning [start, end] or false if unsatisfiable.
     */
    private function parse_byte_range( $header, $size ) {
        if ( ! preg_match( '/^bytes=(\d*)-(\d*)$/D', $header, $matches ) || ( '' === $matches[1] && '' === $matches[2] ) ) {
            return false;
        }
        if ( 0 === $size ) {
            return false;
        }
        if ( '' === $matches[1] ) {
            $suffix = (int) $matches[2];
            return $suffix > 0 ? array( max( 0, $size - $suffix ), $size - 1 ) : false;
        }
        $start = (int) $matches[1];
        $end   = '' !== $matches[2] ? min( (int) $matches[2], $size - 1 ) : $size - 1;
        return $start <= $end && $start < $size ? array( $start, $end ) : false;
    }

    /** Builds an RFC 6266 attachment header with an ASCII fallback and UTF-8 filename. */
    private function attachment_disposition( $filename ) {
        $filename = str_replace( array( "\r", "\n", '"', '\\' ), '', (string) $filename );
        $fallback = preg_replace( '/[^A-Za-z0-9._-]/', '_', $filename );
        if ( '' === $fallback ) {
            $fallback = 'download';
        }
        return "Content-Disposition: attachment; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode( $filename );
    }

    /**
     * Packs selected files/folders into a temporary ZIP and streams it for download.
     */
    public function ajax_download_batch_zip() {
        $this->security->verify_ajax_request();
        if ( ! class_exists( 'ZipArchive' ) ) {
            wp_die( esc_html__( 'The PHP ZipArchive extension is not available on this server.', 'file-editor' ), 500 );
        }

        $raw_paths = isset( $_REQUEST['paths'] ) ? wp_unslash( $_REQUEST['paths'] ) : '';
        $paths = json_decode( (string) $raw_paths, true );
        if ( ! is_array( $paths ) || empty( $paths ) ) {
            wp_die( esc_html__( 'No files were selected for download.', 'file-editor' ), 400 );
        }

        $tmp_zip = wp_tempnam( 'flmngr-export.zip' );
        $zip = new ZipArchive();
        if ( true !== $zip->open( $tmp_zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
            wp_die( esc_html__( 'Could not create a temporary ZIP archive.', 'file-editor' ), 500 );
        }

        $resolved_list = array();
        foreach ( $paths as $rel_path ) {
            $resolved = $this->security->resolve_safe_path( $this->security->sanitize_relative_path( $rel_path ), true );
            if ( ! is_wp_error( $resolved ) && ! is_link( $resolved ) ) {
                $resolved_list[] = $resolved;
                $this->add_to_zip_recursive( $zip, $resolved, basename( $resolved ) );
            }
        }
        $zip->close();

        $download_name = $this->security->build_archive_filename( $resolved_list );
        $this->security->log_action( 'download_zip', $download_name, count( $resolved_list ) . ' items' );

        header( 'Content-Type: application/zip' );
        header( 'X-Content-Type-Options: nosniff' );
        header( $this->attachment_disposition( $download_name ) );
        header( 'Content-Length: ' . filesize( $tmp_zip ) );
        if ( ob_get_level() ) {
            ob_end_clean();
        }
        readfile( $tmp_zip );
        @unlink( $tmp_zip );
        exit;
    }

    private function add_to_zip_recursive( ZipArchive $zip, $source, $local_name ) {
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
                $this->add_to_zip_recursive( $zip, $real_source . DIRECTORY_SEPARATOR . $entry, $local_name . '/' . $entry );
            }
        } elseif ( is_file( $real_source ) ) {
            $zip->addFile( $real_source, $local_name );
        }
    }
}
}
