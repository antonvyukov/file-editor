<?php
defined( 'ABSPATH' ) || exit;
$options = $this->security->get_options();
$all_roles = wp_roles()->get_names();
?>
<div class="wrap">
    <h1><?php esc_html_e( 'File Manager Settings', 'file-editor' ); ?></h1>
    <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
        <input type="hidden" name="action" value="file_editor_save_settings" />
        <?php wp_nonce_field( 'file_editor_save_settings' ); ?>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><label for="flmngr_root_scope"><?php esc_html_e( 'Default root directory', 'file-editor' ); ?></label></th>
                <td>
                    <select id="flmngr_root_scope" name="file_editor_settings[root_scope]">
                        <option value="abspath" <?php selected( $options['root_scope'], 'abspath' ); ?>>ABSPATH (Site root)</option>
                        <option value="wp-content" <?php selected( $options['root_scope'], 'wp-content' ); ?>>wp-content</option>
                        <option value="uploads" <?php selected( $options['root_scope'], 'uploads' ); ?>>wp-content/uploads</option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Sets the folder opened when you enter the file manager.', 'file-editor' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="flmngr_ui_font_size"><?php esc_html_e( 'Font size (folders and files)', 'file-editor' ); ?></label></th>
                <td>
                    <?php $current_ui_font = max( 12, min( 18, (int) ( $options['ui_font_size'] ?? 15 ) ) ); ?>
                    <select id="flmngr_ui_font_size" name="file_editor_settings[ui_font_size]">
                        <option value="12" <?php selected( $current_ui_font, 12 ); ?>>12 px — Small</option>
                        <option value="13" <?php selected( $current_ui_font, 13 ); ?>>13 px — Compact</option>
                        <option value="14" <?php selected( $current_ui_font, 14 ); ?>>14 px — Medium</option>
                        <option value="15" <?php selected( $current_ui_font, 15 ); ?>>15 px — Large (default)</option>
                        <option value="16" <?php selected( $current_ui_font, 16 ); ?>>16 px — Larger</option>
                        <option value="17" <?php selected( $current_ui_font, 17 ); ?>>17 px — Very large</option>
                        <option value="18" <?php selected( $current_ui_font, 18 ); ?>>18 px — Largest</option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Sets the font size for both the folder tree and the file list.', 'file-editor' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="flmngr_editor_font_size"><?php esc_html_e( 'Editor font size', 'file-editor' ); ?></label></th>
                <td>
                    <?php $current_editor_font = max( 11, min( 20, (int) ( $options['editor_font_size'] ?? 13 ) ) ); ?>
                    <select id="flmngr_editor_font_size" name="file_editor_settings[editor_font_size]">
                        <option value="11" <?php selected( $current_editor_font, 11 ); ?>>11 px — Small</option>
                        <option value="12" <?php selected( $current_editor_font, 12 ); ?>>12 px — Compact</option>
                        <option value="13" <?php selected( $current_editor_font, 13 ); ?>>13 px — Standard (default)</option>
                        <option value="14" <?php selected( $current_editor_font, 14 ); ?>>14 px — Medium</option>
                        <option value="15" <?php selected( $current_editor_font, 15 ); ?>>15 px — Large</option>
                        <option value="16" <?php selected( $current_editor_font, 16 ); ?>>16 px — Very large</option>
                        <option value="18" <?php selected( $current_editor_font, 18 ); ?>>18 px — Extra large</option>
                        <option value="20" <?php selected( $current_editor_font, 20 ); ?>>20 px — Largest</option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Sets the monospace font size in the built-in code editor.', 'file-editor' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="flmngr_editor_theme"><?php esc_html_e( 'Editor panel theme', 'file-editor' ); ?></label></th>
                <td>
                    <?php $current_editor_theme = in_array( $options['editor_theme'] ?? 'light', array( 'dark', 'light' ), true ) ? $options['editor_theme'] : 'light'; ?>
                    <select id="flmngr_editor_theme" name="file_editor_settings[editor_theme]">
                        <option value="dark" <?php selected( $current_editor_theme, 'dark' ); ?>><?php esc_html_e( 'Dark', 'file-editor' ); ?></option>
                        <option value="light" <?php selected( $current_editor_theme, 'light' ); ?>><?php esc_html_e( 'Light (default)', 'file-editor' ); ?></option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Appearance of the built-in editor toolbar and search panel.', 'file-editor' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="flmngr_syntax_theme"><?php esc_html_e( 'Code syntax highlighting theme', 'file-editor' ); ?></label></th>
                <td>
                    <?php $current_syntax_theme = in_array( $options['syntax_theme'] ?? 'default', array( 'default', 'one-dark', 'dracula', 'monokai', 'nord', 'solarized-light' ), true ) ? $options['syntax_theme'] : 'default'; ?>
                    <select id="flmngr_syntax_theme" name="file_editor_settings[syntax_theme]">
                        <option value="one-dark" <?php selected( $current_syntax_theme, 'one-dark' ); ?>>One Dark (dark)</option>
                        <option value="dracula" <?php selected( $current_syntax_theme, 'dracula' ); ?>>Dracula (dark purple)</option>
                        <option value="monokai" <?php selected( $current_syntax_theme, 'monokai' ); ?>>Monokai (high contrast dark)</option>
                        <option value="nord" <?php selected( $current_syntax_theme, 'nord' ); ?>>Nord (cool dark blue)</option>
                        <option value="default" <?php selected( $current_syntax_theme, 'default' ); ?>>Classic Light (default)</option>
                        <option value="solarized-light" <?php selected( $current_syntax_theme, 'solarized-light' ); ?>>Solarized Light (warm light)</option>
                    </select>
                    <p class="description"><?php esc_html_e( 'Color scheme for the code editor background and syntax highlighting.', 'file-editor' ); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="flmngr_max_upload_mb"><?php esc_html_e( 'Maximum file size (MB)', 'file-editor' ); ?></label></th>
                <td>
                    <input id="flmngr_max_upload_mb" name="file_editor_settings[max_upload_mb]" type="number" min="1" max="1024" value="<?php echo esc_attr( $options['max_upload_mb'] ); ?>" />
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Allowed roles', 'file-editor' ); ?></th>
                <td>
                    <?php foreach ( $all_roles as $role_key => $role_label ) : ?>
                        <label style="display:block;margin-bottom:4px;">
                            <input type="checkbox" name="file_editor_settings[allowed_roles][]" value="<?php echo esc_attr( $role_key ); ?>" <?php checked( in_array( $role_key, (array) $options['allowed_roles'], true ) ); ?> />
                            <?php echo esc_html( translate_user_role( $role_label ) ); ?>
                        </label>
                    <?php endforeach; ?>
                    <p class="description" style="color:#b32d2e;">
                        <strong><?php esc_html_e( 'Security notice:', 'file-editor' ); ?></strong>
                        <?php esc_html_e( 'Access to ABSPATH, wp-content, and PHP/executable code editing is restricted to Administrators (and Super Admins on WordPress Multisite) to prevent remote code execution through lower-privileged roles. WordPress system files can be edited safely (with backups and automatic rollback), but deleting or renaming critical system paths is blocked.', 'file-editor' ); ?>
                    </p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e( 'Code editor and protection', 'file-editor' ); ?></th>
                <td>
                    <label style="display:block;margin-bottom:6px;">
                        <input type="checkbox" name="file_editor_settings[backup_on_save]" value="1" <?php checked( ! empty( $options['backup_on_save'] ) ); ?> />
                        <?php esc_html_e( 'Create a protected backup (.bak.php in wp-content/file-editor-backups/) before saving a file', 'file-editor' ); ?>
                    </label>
                    <label style="display:block;">
                        <input type="checkbox" name="file_editor_settings[php_lint_check]" value="1" <?php checked( ! empty( $options['php_lint_check'] ) ); ?> />
                        <?php esc_html_e( 'Check PHP syntax and run a loopback health check with automatic rollback on fatal errors', 'file-editor' ); ?>
                    </label>
                </td>
            </tr>
        </table>
        <?php submit_button(); ?>
    </form>
</div>
