<?php
/**
 * Simple History logger for File Editor.
 *
 * Loaded only from the `simple_history/add_custom_logger` action, i.e. only
 * when Simple History is installed and active.
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_Simple_History_Logger' ) && class_exists( '\Simple_History\Loggers\Logger' ) ) {

class FILE_EDITOR_Simple_History_Logger extends \Simple_History\Loggers\Logger {

    /**
     * Files larger than this are logged without their contents (no diff).
     */
    const MAX_DIFF_BYTES = 262144; // 256 KB

    /** @var string Logger slug, max 30 chars. */
    public $slug = 'FileEditorPluginLogger';

    /**
     * Messages for File Editor actions. Keys match the action keys passed to
     * FILE_EDITOR_Security::log_action(), plus create_file / create_folder,
     * upload_overwrite and other_action.
     *
     * @return array<string, mixed>
     */
    public function get_info() {
        return array(
            'name'        => __( 'File Editor Logger', 'file-editor' ),
            'description' => __( 'Logs who edited, created, renamed, deleted, uploaded or downloaded files in File Editor', 'file-editor' ),
            'capability'  => 'manage_options',
            'messages'    => array(
                'edit_save'               => __( 'Edited file "{file_path}" in File Editor', 'file-editor' ),
                'edit_rollback'           => __( 'Edit of "{file_path}" caused a PHP error and was rolled back', 'file-editor' ),
                'create_file'             => __( 'Created file "{file_path}" in File Editor', 'file-editor' ),
                'create_folder'           => __( 'Created folder "{file_path}" in File Editor', 'file-editor' ),
                'duplicate'               => __( 'Duplicated "{file_path}" to "{destination}" in File Editor', 'file-editor' ),
                'rename'                  => __( 'Renamed "{file_path}" to "{destination}" in File Editor', 'file-editor' ),
                'delete'                  => __( 'Deleted "{file_path}" in File Editor', 'file-editor' ),
                'upload'                  => __( 'Uploaded file "{file_path}" in File Editor', 'file-editor' ),
                'upload_overwrite'        => __( 'Uploaded and overwrote file "{file_path}" in File Editor', 'file-editor' ),
                'download'                => __( 'Downloaded file "{file_path}" in File Editor', 'file-editor' ),
                'download_zip'            => __( 'Downloaded ZIP "{file_path}" ({details}) in File Editor', 'file-editor' ),
                'archive_create'          => __( 'Created archive "{file_path}" ({details}) in File Editor', 'file-editor' ),
                'archive_extract'         => __( 'Extracted archive "{file_path}" to "{destination}" in File Editor', 'file-editor' ),
                'blocked_edit'            => __( 'Blocked editing of protected file "{file_path}" ({details})', 'file-editor' ),
                'blocked_create'          => __( 'Blocked creating "{file_path}" in a protected location ({details})', 'file-editor' ),
                'blocked_rename'          => __( 'Blocked renaming of protected "{file_path}" ({details})', 'file-editor' ),
                'blocked_delete'          => __( 'Blocked deletion of protected "{file_path}" ({details})', 'file-editor' ),
                'blocked_upload'          => __( 'Blocked upload to protected folder "{file_path}" ({details})', 'file-editor' ),
                'blocked_archive_create'  => __( 'Blocked creating archive in protected location "{file_path}" ({details})', 'file-editor' ),
                'blocked_archive_extract' => __( 'Blocked extracting archive "{file_path}" to a protected location ({details})', 'file-editor' ),
                'backups_pruned'          => __( 'Deleted old File Editor backups ({details})', 'file-editor' ),
                'other_action'            => __( 'File Editor action "{file_editor_action}" on "{file_path}"', 'file-editor' ),
            ),
            'labels'      => array(
                'search' => array(
                    'label'     => __( 'File Editor', 'file-editor' ),
                    'label_all' => __( 'All File Editor activity', 'file-editor' ),
                    'options'   => array(
                        __( 'Edited files', 'file-editor' ) => array(
                            'edit_save',
                            'edit_rollback',
                        ),
                        __( 'Created, renamed and deleted files', 'file-editor' ) => array(
                            'create_file',
                            'create_folder',
                            'duplicate',
                            'rename',
                            'delete',
                        ),
                        __( 'Uploads and archives', 'file-editor' ) => array(
                            'upload',
                            'upload_overwrite',
                            'archive_create',
                            'archive_extract',
                        ),
                        __( 'Downloads', 'file-editor' ) => array(
                            'download',
                            'download_zip',
                        ),
                        __( 'Backups', 'file-editor' ) => array(
                            'backups_pruned',
                        ),
                        __( 'Blocked actions', 'file-editor' ) => array(
                            'blocked_edit',
                            'blocked_create',
                            'blocked_rename',
                            'blocked_delete',
                            'blocked_upload',
                            'blocked_archive_create',
                            'blocked_archive_extract',
                        ),
                    ),
                ),
            ),
        );
    }

    /**
     * Called by Simple History when the logger is enabled.
     */
    public function loaded() {
        add_action( 'file_editor/action_logged', array( $this, 'on_action_logged' ), 10, 4 );
    }

    /**
     * Writes one File Editor audit event to Simple History.
     *
     * @param string $action  Action key.
     * @param string $target  Relative path.
     * @param string $details Details string from File Editor.
     * @param array  $extra   Extra data (old_content / new_content for edits).
     */
    public function on_action_logged( $action, $target, $details, $extra ) {
        $context = array(
            'file_editor_action' => $action,
            'file_path'          => $target,
            'details'            => $details,
        );

        // "-> destination" in details, used by rename, duplicate and archive_extract.
        if ( 0 === strpos( $details, '-> ' ) ) {
            $destination = substr( $details, 3 );
            // archive_extract: "-> dir (N extracted, M skipped)".
            if ( 'archive_extract' === $action && preg_match( '/^(.*) \((.*)\)$/', $destination, $m ) ) {
                $destination        = $m[1];
                $context['details'] = $m[2];
            }
            $context['destination'] = $destination;
        }

        $message_key = $action;
        $level       = 'info';

        if ( 0 === strpos( $action, 'create_' ) ) {
            $message_key = 'create_folder' === $action ? 'create_folder' : 'create_file';
        } elseif ( 'upload' === $action && 'overwrite' === $details ) {
            $message_key = 'upload_overwrite';
        } elseif ( 0 === strpos( $action, 'blocked_' ) ) {
            $level = 'warning';
        } elseif ( 'edit_rollback' === $action ) {
            $level = 'warning';
        }

        if ( 'edit_save' === $action || 'edit_rollback' === $action ) {
            $old = isset( $extra['old_content'] ) && is_string( $extra['old_content'] ) ? $extra['old_content'] : '';
            $new = isset( $extra['new_content'] ) && is_string( $extra['new_content'] ) ? $extra['new_content'] : '';

            // Saving without changes: nothing was edited.
            if ( 'edit_save' === $action && $old === $new ) {
                return;
            }

            $context['old_file_size'] = strlen( $old );
            $context['new_file_size'] = strlen( $new );

            if ( strlen( $old ) <= self::MAX_DIFF_BYTES && strlen( $new ) <= self::MAX_DIFF_BYTES ) {
                $context['old_file_contents'] = $old;
                $context['new_file_contents'] = $new;
            } else {
                $context['file_too_large_for_diff'] = '1';
            }
        }

        $messages = $this->get_info_value_by_key( 'messages' );
        if ( ! isset( $messages[ $message_key ] ) ) {
            $message_key = 'other_action';
        }

        // Group repeated saves of the same file.
        $context['_occasionsID'] = self::class . '/' . $message_key . '/' . $target;

        if ( 'warning' === $level ) {
            $this->warning_message( $message_key, $context );
        } else {
            $this->info_message( $message_key, $context );
        }
    }

    /**
     * Shows a diff of the file contents for edits.
     *
     * @param object $row Log row.
     * @return mixed
     */
    public function get_log_row_details_output( $row ) {
        $context     = $row->context;
        $message_key = isset( $context['_message_key'] ) ? $context['_message_key'] : '';

        if ( ! in_array( $message_key, array( 'edit_save', 'edit_rollback' ), true ) ) {
            return '';
        }

        if ( ! empty( $context['file_too_large_for_diff'] ) ) {
            return '<p>' . esc_html(
                sprintf(
                    /* translators: 1: old size in bytes, 2: new size in bytes. */
                    __( 'The file is too large to show changes. Size before: %1$s bytes, after: %2$s bytes.', 'file-editor' ),
                    isset( $context['old_file_size'] ) ? $context['old_file_size'] : '?',
                    isset( $context['new_file_size'] ) ? $context['new_file_size'] : '?'
                )
            ) . '</p>';
        }

        if (
            ! class_exists( '\Simple_History\Event_Details\Event_Details_Group' ) ||
            ! class_exists( '\Simple_History\Event_Details\Event_Details_Group_Diff_Table_Formatter' ) ||
            ! class_exists( '\Simple_History\Event_Details\Event_Details_Item' )
        ) {
            return '';
        }

        return ( new \Simple_History\Event_Details\Event_Details_Group() )
            ->set_formatter( new \Simple_History\Event_Details\Event_Details_Group_Diff_Table_Formatter() )
            ->add_items(
                array(
                    new \Simple_History\Event_Details\Event_Details_Item(
                        array( 'new_file_contents', 'old_file_contents' ),
                        __( 'File contents', 'file-editor' )
                    ),
                )
            );
    }
}

}
