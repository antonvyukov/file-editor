<?php
defined( 'ABSPATH' ) || exit;
$ui_options       = $this->security->get_options();
$ui_font_size     = max( 12, min( 18, (int) ( $ui_options['ui_font_size'] ?? 15 ) ) );
$editor_font_size = max( 11, min( 20, (int) ( $ui_options['editor_font_size'] ?? 13 ) ) );
$syntax_theme     = in_array( $ui_options['syntax_theme'] ?? 'default', array( 'default', 'one-dark', 'dracula', 'monokai', 'nord', 'solarized-light' ), true ) ? $ui_options['syntax_theme'] : 'default';
?>
<div class="wrap flmngr-wp-wrap" style="--flmngr-ui-font-size: <?php echo esc_attr( $ui_font_size ); ?>px; --flmngr-editor-font-size: <?php echo esc_attr( $editor_font_size ); ?>px;">
    <div class="flmngr-wp-header">
        <div class="flmngr-title-row">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'File Editor', 'file-editor' ); ?></h1>
            <span class="flmngr-version-badge" title="<?php esc_attr_e( 'Plugin version', 'file-editor' ); ?>">v<?php echo esc_html( FILE_EDITOR_VERSION ); ?></span>
        </div>
        <a href="<?php echo esc_url( admin_url( 'admin.php?page=file-editor-settings' ) ); ?>" class="page-title-action flmngr-btn-icon">
            <span class="dashicons dashicons-admin-generic"></span>
            <span><?php esc_html_e( 'Settings', 'file-editor' ); ?></span>
        </a>
    </div>

    <?php if ( $this->security->is_file_mods_disabled() ) : ?>
        <div class="notice notice-warning inline flmngr-sec-banner">
            <p><strong><?php esc_html_e( 'Read-only mode (DISALLOW_FILE_MODS):', 'file-editor' ); ?></strong> <?php esc_html_e( 'Creating, editing, uploading, extracting, and deleting files are disabled in wp-config.php.', 'file-editor' ); ?></p>
        </div>
    <?php elseif ( $this->security->is_file_edit_disabled() ) : ?>
        <div class="notice notice-warning inline flmngr-sec-banner">
            <p><strong><?php esc_html_e( 'DISALLOW_FILE_EDIT restriction:', 'file-editor' ); ?></strong> <?php esc_html_e( 'Editing and uploading executable code (.php, .htaccess, etc.) are disabled by the WordPress configuration.', 'file-editor' ); ?></p>
        </div>
    <?php endif; ?>

    <div class="flmngr-workspace">
        <!-- Sidebar Folder Tree -->
        <aside class="flmngr-sidebar" aria-label="<?php esc_attr_e( 'Directory tree', 'file-editor' ); ?>">
            <div class="flmngr-sidebar-header">
                <span class="dashicons dashicons-networking"></span>
                <span><?php esc_html_e( 'Site folders', 'file-editor' ); ?></span>
                <button type="button" class="flmngr-icon-only" id="flmngr-refresh-tree" title="<?php esc_attr_e( 'Refresh tree', 'file-editor' ); ?>">
                    <span class="dashicons dashicons-update"></span>
                </button>
            </div>
            <div id="flmngr-folder-tree" class="flmngr-folder-tree">
                <div class="flmngr-tree-loading"><?php esc_html_e( 'Loading...', 'file-editor' ); ?></div>
            </div>
            <div class="flmngr-side-lists">
                <div class="flmngr-sidebar-header">
                    <span class="dashicons dashicons-star-filled"></span>
                    <span><?php esc_html_e( 'Favorites', 'file-editor' ); ?></span>
                    <button type="button" class="flmngr-icon-only" id="flmngr-quick-open-btn" title="<?php esc_attr_e( 'Go to file (Ctrl+P)', 'file-editor' ); ?>" aria-label="<?php esc_attr_e( 'Go to file (Ctrl+P)', 'file-editor' ); ?>">
                        <span class="dashicons dashicons-search"></span>
                    </button>
                </div>
                <div id="flmngr-fav-list" class="flmngr-side-list"></div>
                <div class="flmngr-sidebar-header">
                    <span class="dashicons dashicons-clock"></span>
                    <span><?php esc_html_e( 'Recent files', 'file-editor' ); ?></span>
                    <button type="button" class="flmngr-icon-only" id="flmngr-recent-clear" title="<?php esc_attr_e( 'Clear the list', 'file-editor' ); ?>" aria-label="<?php esc_attr_e( 'Clear the list', 'file-editor' ); ?>">
                        <span class="dashicons dashicons-dismiss"></span>
                    </button>
                </div>
                <div id="flmngr-recent-list" class="flmngr-side-list"></div>
            </div>
        </aside>

        <!-- Main Tabbed File Browser & Multi-File Editor Panel -->
        <div class="flmngr-main">
            <div id="flmngr-notice" class="flmngr-inline-notice" hidden>
                <span id="flmngr-notice-text"></span>
                <button type="button" class="flmngr-icon-only" id="flmngr-notice-close" aria-label="<?php esc_attr_e( 'Dismiss notice', 'file-editor' ); ?>">
                    <span class="dashicons dashicons-no-alt"></span>
                </button>
            </div>

            <!-- Persistent Tabs Bar: Pinned Files Tab + Arbitrary Open File Tabs -->
            <div id="flmngr-tabs-bar" class="flmngr-tabs-bar" role="tablist" aria-label="<?php esc_attr_e( 'File manager and open file tabs', 'file-editor' ); ?>">
                <button type="button" class="flmngr-tab-btn is-active" data-tab-id="__files__" role="tab" aria-selected="true">
                    <span class="dashicons dashicons-portfolio"></span>
                    <span><?php esc_html_e( 'File List', 'file-editor' ); ?></span>
                </button>
            </div>

            <!-- Tab 1 Panel: File List -->
            <div id="flmngr-tab-files" class="flmngr-tab-panel is-active">
                <!-- Full Interactive Breadcrumb Navigation -->
                <nav class="flmngr-breadcrumbs-nav" id="flmngr-breadcrumbs" aria-label="<?php esc_attr_e( 'Folder navigation', 'file-editor' ); ?>"></nav>

                <div class="flmngr-wp-toolbar">
                    <div class="flmngr-toolbar-buttons">
                        <label id="flmngr-upload-label" class="button button-primary flmngr-btn-icon">
                            <span class="dashicons dashicons-upload"></span>
                            <span><?php esc_html_e( 'Upload', 'file-editor' ); ?></span>
                            <input type="file" id="flmngr-file-input" multiple style="display:none;" />
                        </label>
                        <button type="button" class="button flmngr-btn-icon" id="flmngr-new-folder">
                            <span class="dashicons dashicons-category"></span>
                            <span><?php esc_html_e( 'Folder', 'file-editor' ); ?></span>
                        </button>
                        <button type="button" class="button flmngr-btn-icon" id="flmngr-new-file">
                            <span class="dashicons dashicons-media-code"></span>
                            <span><?php esc_html_e( 'File', 'file-editor' ); ?></span>
                        </button>
                        <button type="button" class="button flmngr-btn-icon" id="flmngr-download-zip" disabled>
                            <span class="dashicons dashicons-download"></span>
                            <span><?php esc_html_e( 'Download ZIP', 'file-editor' ); ?></span>
                        </button>
                        <button type="button" class="button flmngr-btn-icon" id="flmngr-pack-zip" disabled>
                            <span class="dashicons dashicons-archive"></span>
                            <span><?php esc_html_e( 'Archive', 'file-editor' ); ?></span>
                        </button>
                        <button type="button" class="button flmngr-btn-icon flmngr-btn-danger" id="flmngr-delete-selected" disabled>
                            <span class="dashicons dashicons-trash"></span>
                            <span><?php esc_html_e( 'Delete', 'file-editor' ); ?></span>
                        </button>
                    </div>

                    <!-- Compact Upload Dropzone on Remaining Row Space -->
                    <label for="flmngr-file-input" id="flmngr-dropzone" class="flmngr-dropzone flmngr-dropzone-inline" title="<?php esc_attr_e( 'Drop files here or click to upload to the current folder', 'file-editor' ); ?>">
                        <span class="dashicons dashicons-cloud-upload"></span>
                        <span class="flmngr-dropzone-text"><?php esc_html_e( 'Drop files here', 'file-editor' ); ?></span>
                    </label>
                </div>

                <!-- Search & Filters -->
                <div class="flmngr-filter-bar">
                    <div class="flmngr-search-box">
                        <span class="dashicons dashicons-search"></span>
                        <input type="search" id="flmngr-search-input" placeholder="<?php esc_attr_e( 'Filter by file name...', 'file-editor' ); ?>" />
                    </div>
                    <button type="button" class="button flmngr-btn-icon" id="flmngr-recent-open" title="<?php esc_attr_e( 'Files changed recently in this folder and its subfolders', 'file-editor' ); ?>">
                        <span class="dashicons dashicons-clock"></span>
                        <span><?php esc_html_e( 'Recently changed', 'file-editor' ); ?></span>
                    </button>
                    <button type="button" class="button flmngr-btn-icon" id="flmngr-content-search-open" title="<?php esc_attr_e( 'Search text inside files of this folder and its subfolders', 'file-editor' ); ?>">
                        <span class="dashicons dashicons-search"></span>
                        <span><?php esc_html_e( 'Search in files', 'file-editor' ); ?></span>
                    </button>
                    <div class="flmngr-filter-tabs" role="tablist">
                        <button type="button" class="flmngr-tab is-active" data-filter="all"><?php esc_html_e( 'All', 'file-editor' ); ?></button>
                        <button type="button" class="flmngr-tab" data-filter="code"><?php esc_html_e( 'Code', 'file-editor' ); ?></button>
                        <button type="button" class="flmngr-tab" data-filter="archives"><?php esc_html_e( 'Archives', 'file-editor' ); ?></button>
                        <button type="button" class="flmngr-tab" data-filter="media"><?php esc_html_e( 'Media', 'file-editor' ); ?></button>
                    </div>
                    <span class="flmngr-count-badge" id="flmngr-item-count">0 items</span>
                </div>

                <div class="flmngr-table-wrap">
                    <table class="wp-list-table widefat fixed striped flmngr-file-table">
                        <thead>
                            <tr>
                                <td class="manage-column column-cb check-column"><input type="checkbox" id="flmngr-select-all" /></td>
                                <th><?php esc_html_e( 'Name', 'file-editor' ); ?></th>
                                <th style="width:130px;"><?php esc_html_e( 'Size', 'file-editor' ); ?></th>
                                <th style="width:175px;"><?php esc_html_e( 'Modified', 'file-editor' ); ?></th>
                                <th style="width:68px;text-align:right;"></th>
                            </tr>
                        </thead>
                        <tbody id="flmngr-file-list">
                            <tr><td colspan="5"><?php esc_html_e( 'Loading file list...', 'file-editor' ); ?></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Tab 2+ Panel: Embedded CodeMirror Editor -->
            <div id="flmngr-tab-editor" class="flmngr-tab-panel" hidden>
                <div class="flmngr-code-dialog flmngr-inline-editor flmngr-syntax-<?php echo esc_attr( $syntax_theme ); ?>" id="flmngr-code-dialog">
                    <div class="flmngr-code-topbar">
                        <div class="flmngr-code-title">
                            <span class="dashicons dashicons-editor-code"></span>
                            <strong id="flmngr-editor-filename">file.php</strong>
                            <span id="flmngr-editor-protected" class="flmngr-protected-icon dashicons dashicons-lock" hidden title="<?php esc_attr_e( 'System file protected from deletion and renaming; editing is protected by a .bak.php backup and automatic rollback', 'file-editor' ); ?>" aria-label="<?php esc_attr_e( 'System file', 'file-editor' ); ?>"></span>
                            <span id="flmngr-editor-status" class="flmngr-editor-status"></span>
                            <span id="flmngr-editor-lastedit" class="flmngr-editor-lastedit" hidden></span>
                            <span id="flmngr-editor-lock" class="flmngr-editor-lock" role="status" hidden></span>
                        </div>
                        <div class="flmngr-code-actions">
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-fav" aria-pressed="false" title="<?php esc_attr_e( 'Add to favorites', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-star-empty"></span>
                            </button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-changes" title="<?php esc_attr_e( 'Show unsaved changes', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-editor-ul"></span>
                                <span><?php esc_html_e( 'Changes', 'file-editor' ); ?></span>
                            </button>
                            <?php if ( $this->security->user_can_view_history() ) : ?>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-history" title="<?php esc_attr_e( 'Backups and change history of this file', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-backup"></span>
                                <span><?php esc_html_e( 'History', 'file-editor' ); ?></span>
                            </button>
                            <?php endif; ?>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-find" title="<?php esc_attr_e( 'Find and replace (Ctrl+F)', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-search"></span>
                                <span><?php esc_html_e( 'Find', 'file-editor' ); ?></span>
                            </button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-wrap" title="<?php esc_attr_e( 'Wrap long lines', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-editor-break"></span>
                                <span><?php esc_html_e( 'Wrap', 'file-editor' ); ?></span>
                            </button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-fullscreen" title="<?php esc_attr_e( 'Full screen (F11)', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-fullscreen-alt"></span>
                                <span><?php esc_html_e( 'Full screen', 'file-editor' ); ?></span>
                            </button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-editor-save" title="<?php esc_attr_e( 'Save changes (Ctrl+S)', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-saved"></span>
                                <span><?php esc_html_e( 'Save', 'file-editor' ); ?></span>
                            </button>
                        </div>
                    </div>
                    <div id="flmngr-search-panel" class="flmngr-search-panel" hidden>
                        <div class="flmngr-search-group">
                            <input type="text" id="flmngr-find-input" class="flmngr-search-input" placeholder="<?php esc_attr_e( 'Find text...', 'file-editor' ); ?>" />
                            <span id="flmngr-find-count" class="flmngr-find-count">0 / 0</span>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-find-case" title="<?php esc_attr_e( 'Match case', 'file-editor' ); ?>">Aa</button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-find-prev" title="<?php esc_attr_e( 'Previous match (Shift+Enter)', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-arrow-up-alt2"></span>
                            </button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-find-next" title="<?php esc_attr_e( 'Next match (Enter)', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-arrow-down-alt2"></span>
                            </button>
                        </div>
                        <div class="flmngr-search-group">
                            <input type="text" id="flmngr-replace-input" class="flmngr-search-input" placeholder="<?php esc_attr_e( 'Replace with...', 'file-editor' ); ?>" />
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-replace-one"><?php esc_html_e( 'Replace', 'file-editor' ); ?></button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-replace-all"><?php esc_html_e( 'Replace all', 'file-editor' ); ?></button>
                            <button type="button" class="button flmngr-editor-btn" id="flmngr-find-close" title="<?php esc_attr_e( 'Close search', 'file-editor' ); ?>">
                                <span class="dashicons dashicons-no-alt"></span>
                            </button>
                        </div>
                    </div>
                    <div class="flmngr-code-body">
                        <textarea id="flmngr-code-textarea"></textarea>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Row 3-Dots Dropdown Menu (dynamically positioned) -->
<div id="flmngr-row-menu" class="flmngr-row-menu" hidden></div>

<!-- Media Preview Modal (Images, Audio, Video) -->
<div id="flmngr-media-modal" class="flmngr-code-modal" hidden>
    <div class="flmngr-media-dialog">
        <div class="flmngr-code-topbar">
            <div class="flmngr-code-title">
                <span class="dashicons dashicons-format-gallery"></span>
                <strong id="flmngr-media-filename">media</strong>
                <span id="flmngr-media-counter" class="flmngr-media-counter"></span>
            </div>
            <button type="button" class="flmngr-media-x" id="flmngr-media-close-top" title="<?php esc_attr_e( 'Close (Esc)', 'file-editor' ); ?>" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>
        <div id="flmngr-media-stage" class="flmngr-media-stage"></div>
        <div class="flmngr-media-footer">
            <div class="flmngr-media-nav">
                <button type="button" class="button flmngr-editor-btn" id="flmngr-media-prev" title="<?php esc_attr_e( 'Previous file (←)', 'file-editor' ); ?>">
                    <span class="dashicons dashicons-arrow-left-alt2"></span>
                    <span><?php esc_html_e( 'Back', 'file-editor' ); ?></span>
                </button>
                <span id="flmngr-media-counter-foot" class="flmngr-media-counter-foot"></span>
                <button type="button" class="button flmngr-editor-btn" id="flmngr-media-next" title="<?php esc_attr_e( 'Next file (→)', 'file-editor' ); ?>">
                    <span><?php esc_html_e( 'Next', 'file-editor' ); ?></span>
                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                </button>
            </div>
            <div class="flmngr-code-actions">
                <button type="button" class="button button-primary flmngr-editor-btn" id="flmngr-media-download">
                    <span class="dashicons dashicons-download"></span>
                    <span><?php esc_html_e( 'Download', 'file-editor' ); ?></span>
                </button>
                <button type="button" class="button flmngr-editor-btn" id="flmngr-media-close">
                    <span class="dashicons dashicons-no-alt"></span>
                    <span><?php esc_html_e( 'Close', 'file-editor' ); ?></span>
                </button>
            </div>
        </div>
    </div>
</div>
<!-- Archive Inspector Modal -->
<div id="flmngr-archive-modal" class="flmngr-code-modal" hidden>
    <div class="flmngr-dialog-card">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-archive-title">archive.zip</strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-archive-close"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div id="flmngr-archive-entries" class="flmngr-archive-entries"></div>
        <div class="flmngr-dialog-foot">
            <button type="button" class="button" id="flmngr-archive-extract-here"><?php esc_html_e( 'Extract here', 'file-editor' ); ?></button>
            <button type="button" class="button button-primary" id="flmngr-archive-extract-sub"><?php esc_html_e( 'Extract to subfolder', 'file-editor' ); ?></button>
        </div>
    </div>
</div>
<!-- Prompt / Confirm Modal -->
<div id="flmngr-prompt-modal" class="flmngr-code-modal" hidden>
    <form id="flmngr-prompt-form" class="flmngr-dialog-card flmngr-dialog-sm">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-prompt-title"><?php esc_html_e( 'Action', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-prompt-cancel-x"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body">
            <p id="flmngr-prompt-desc" class="description" style="margin-top:0;"></p>
            <input type="text" id="flmngr-prompt-input" class="regular-text" style="width:100%;" />
        </div>
        <div class="flmngr-dialog-foot">
            <div id="flmngr-conflict-actions" role="radiogroup" aria-label="<?php esc_attr_e( 'Existing files', 'file-editor' ); ?>" hidden>
                <label><input type="radio" name="flmngr-conflict-policy" value="skip" data-conflict-help="<?php esc_attr_e( 'Skip existing files', 'file-editor' ); ?>" checked /><span><?php esc_html_e( 'Skip', 'file-editor' ); ?></span></label>
                <label><input type="radio" name="flmngr-conflict-policy" value="update" data-conflict-help="<?php esc_attr_e( 'Update only when the source file is newer', 'file-editor' ); ?>" /><span><?php esc_html_e( 'Update', 'file-editor' ); ?></span></label>
                <label><input type="radio" name="flmngr-conflict-policy" value="overwrite" data-conflict-help="<?php esc_attr_e( 'Replace existing files', 'file-editor' ); ?>" /><span><?php esc_html_e( 'Overwrite', 'file-editor' ); ?></span></label>
            </div>
            <div id="flmngr-conflict-help" role="status" aria-live="polite" hidden></div>
            <div class="flmngr-prompt-actions">
                <button type="button" class="button" id="flmngr-prompt-cancel"><?php esc_html_e( 'Cancel', 'file-editor' ); ?></button>
                <button type="submit" class="button button-primary" id="flmngr-prompt-ok"><?php esc_html_e( 'Apply', 'file-editor' ); ?></button>
            </div>
        </div>
    </form>
</div>
<!-- Diff Modal (unsaved changes, save preview, conflicts, backups) -->
<div id="flmngr-diff-modal" class="flmngr-code-modal" hidden>
    <div class="flmngr-dialog-card flmngr-dialog-wide" role="dialog" aria-modal="true" aria-labelledby="flmngr-diff-title">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-diff-title"><?php esc_html_e( 'Changes', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-diff-close" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body">
            <p id="flmngr-diff-desc" class="description" style="margin-top:0;"></p>
            <div class="flmngr-diff-legend">
                <span class="flmngr-diff-legend-del" id="flmngr-diff-left-label"></span>
                <span class="flmngr-diff-legend-add" id="flmngr-diff-right-label"></span>
                <span id="flmngr-diff-stats" class="flmngr-diff-stats"></span>
            </div>
            <div id="flmngr-diff-view" class="flmngr-diff-view"></div>
        </div>
        <div class="flmngr-dialog-foot" id="flmngr-diff-actions"></div>
    </div>
</div>
<!-- History Modal (backups and audit entries of one file) -->
<div id="flmngr-history-modal" class="flmngr-code-modal" hidden>
    <div class="flmngr-dialog-card flmngr-dialog-wide" role="dialog" aria-modal="true" aria-labelledby="flmngr-history-title">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-history-title"><?php esc_html_e( 'File history', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-history-close" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body flmngr-history-body">
            <h3 class="flmngr-history-h"><?php esc_html_e( 'Backups', 'file-editor' ); ?></h3>
            <div id="flmngr-history-backups" class="flmngr-history-list"></div>
            <h3 class="flmngr-history-h"><?php esc_html_e( 'Recent actions', 'file-editor' ); ?></h3>
            <div id="flmngr-history-entries" class="flmngr-history-list"></div>
        </div>
    </div>
</div>
<!-- Search in File Contents Modal -->
<div id="flmngr-csearch-modal" class="flmngr-code-modal" hidden>
    <form id="flmngr-csearch-form" class="flmngr-dialog-card flmngr-dialog-wide" role="dialog" aria-modal="true" aria-labelledby="flmngr-csearch-title">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-csearch-title"><?php esc_html_e( 'Search in files', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-csearch-close" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body">
            <p class="description" style="margin-top:0;"><?php esc_html_e( 'Folder:', 'file-editor' ); ?> <code id="flmngr-csearch-path">/</code></p>
            <div class="flmngr-csearch-row">
                <input type="search" id="flmngr-csearch-input" class="regular-text" placeholder="<?php esc_attr_e( 'Text to find, e.g. eval( or base64_decode', 'file-editor' ); ?>" />
                <label><input type="checkbox" id="flmngr-csearch-case" /> <?php esc_html_e( 'Match case', 'file-editor' ); ?></label>
                <button type="submit" class="button button-primary" id="flmngr-csearch-go"><?php esc_html_e( 'Search', 'file-editor' ); ?></button>
            </div>
            <p id="flmngr-csearch-status" class="description" role="status" aria-live="polite"></p>
            <div id="flmngr-csearch-results" class="flmngr-csearch-results"></div>
        </div>
    </form>
</div>
<!-- Recently Changed Files Modal -->
<div id="flmngr-recent-modal" class="flmngr-code-modal" hidden>
    <form id="flmngr-recent-form" class="flmngr-dialog-card flmngr-dialog-wide" role="dialog" aria-modal="true" aria-labelledby="flmngr-recent-title">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-recent-title"><?php esc_html_e( 'Recently changed files', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-recent-close" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body">
            <p class="description" style="margin-top:0;"><?php esc_html_e( 'Folder:', 'file-editor' ); ?> <code id="flmngr-recent-path">/</code></p>
            <div class="flmngr-csearch-row">
                <label for="flmngr-recent-days"><?php esc_html_e( 'Changed during the last', 'file-editor' ); ?></label>
                <select id="flmngr-recent-days">
                    <option value="1"><?php esc_html_e( '1 day', 'file-editor' ); ?></option>
                    <option value="7" selected><?php esc_html_e( '7 days', 'file-editor' ); ?></option>
                    <option value="30"><?php esc_html_e( '30 days', 'file-editor' ); ?></option>
                    <option value="90"><?php esc_html_e( '90 days', 'file-editor' ); ?></option>
                </select>
                <button type="submit" class="button button-primary" id="flmngr-recent-go"><?php esc_html_e( 'Show', 'file-editor' ); ?></button>
            </div>
            <p id="flmngr-recent-status" class="description" role="status" aria-live="polite"></p>
            <div id="flmngr-recent-results" class="flmngr-csearch-results"></div>
        </div>
    </form>
</div>
<!-- Quick Open Modal (Ctrl+P) -->
<div id="flmngr-quick-modal" class="flmngr-code-modal flmngr-quick-modal" hidden>
    <div class="flmngr-dialog-card" role="dialog" aria-modal="true" aria-labelledby="flmngr-quick-title">
        <div class="flmngr-dialog-head">
            <strong id="flmngr-quick-title"><?php esc_html_e( 'Go to file', 'file-editor' ); ?></strong>
            <button type="button" class="flmngr-icon-only" id="flmngr-quick-close" aria-label="<?php esc_attr_e( 'Close', 'file-editor' ); ?>"><span class="dashicons dashicons-no-alt"></span></button>
        </div>
        <div class="flmngr-dialog-body">
            <input type="search" id="flmngr-quick-input" class="regular-text" style="width:100%;" autocomplete="off" placeholder="<?php esc_attr_e( 'File name or part of the path, e.g. header.php', 'file-editor' ); ?>" />
            <p id="flmngr-quick-status" class="description" role="status" aria-live="polite"></p>
            <div id="flmngr-quick-results" class="flmngr-quick-results"></div>
        </div>
    </div>
</div>
