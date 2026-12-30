<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$file_editor_options = get_option( 'file_editor_settings', array() );

// Backups and the audit log are kept unless the admin opted in to deleting them.
if ( is_array( $file_editor_options ) && ! empty( $file_editor_options['delete_data_on_uninstall'] ) ) {
    $file_editor_backup_dir = untrailingslashit( WP_CONTENT_DIR ) . DIRECTORY_SEPARATOR . 'file-editor-backups';

    if ( is_dir( $file_editor_backup_dir ) && ! is_link( $file_editor_backup_dir ) ) {
        try {
            $file_editor_items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $file_editor_backup_dir, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ( $file_editor_items as $file_editor_item ) {
                // Symlinks are removed as links, never followed.
                if ( $file_editor_item->isDir() && ! $file_editor_item->isLink() ) {
                    @rmdir( $file_editor_item->getPathname() );
                } else {
                    @unlink( $file_editor_item->getPathname() );
                }
            }
            @rmdir( $file_editor_backup_dir );
        } catch ( Exception $e ) {
            // Leave whatever could not be removed.
        }
    }
}

delete_option( 'file_editor_settings' );
delete_option( 'file_editor_version' );
