<?php
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_Admin' ) ) {
class FILE_EDITOR_Admin {

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_action( 'admin_menu', array( $this, 'register_menus' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_init', array( $this, 'maybe_activation_redirect' ) );
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'admin_post_file_editor_save_settings', array( $this, 'save_settings' ) );
    }

    public function maybe_activation_redirect() {
        if ( ! get_transient( 'file_editor_activation_redirect' ) ) {
            return;
        }
        delete_transient( 'file_editor_activation_redirect' );

        if (
            isset( $_GET['activate-multi'] ) ||
            is_network_admin() ||
            ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ||
            ( defined( 'REST_REQUEST' ) && REST_REQUEST )
        ) {
            return;
        }

        if ( ! $this->security->user_has_access() ) {
            return;
        }

        if ( isset( $_GET['page'] ) && 'file-editor' === sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
            return;
        }

        wp_safe_redirect( admin_url( 'admin.php?page=file-editor' ) );
        exit;
    }

    public function register_menus() {
        if ( ! $this->security->user_has_access() ) {
            return;
        }

        $menu_icon = '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24">'
            . '<path fill="#000" fill-rule="evenodd" d="M4.5 3h5L12 5.5h7.5a2 2 0 0 1 2 2V19a2 2 0 0 1-2 2h-15a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2ZM4.5 4.5a.5.5 0 0 0-.5.5v14a.5.5 0 0 0 .5.5h15a.5.5 0 0 0 .5-.5V7.5a.5.5 0 0 0-.5-.5h-8.12L8.88 4.5H4.5Z"/>'
            . '<path fill="#000" d="m9.75 10.5 1.06 1.06L8.62 13.75l2.19 2.19L9.75 17 6.5 13.75l3.25-3.25Zm4.5 0 3.25 3.25L14.25 17l-1.06-1.06 2.19-2.19-2.19-2.19 1.06-1.06Z"/>'
            . '</svg>';

        add_menu_page(
            __( 'File Editor', 'file-editor' ),
            __( 'File Editor', 'file-editor' ),
            'read',
            'file-editor',
            array( $this, 'render_manager_page' ),
            'data:image/svg+xml;base64,' . base64_encode( $menu_icon ),
            11
        );

        add_submenu_page(
            'file-editor',
            __( 'Settings', 'file-editor' ),
            __( 'Settings', 'file-editor' ),
            is_multisite() ? 'manage_network_options' : 'manage_options',
            'file-editor-settings',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting( 'file_editor_settings_group', FILE_EDITOR_OPTION_KEY, array(
            'sanitize_callback' => array( $this, 'sanitize_settings' ),
        ) );
    }

    public function save_settings() {
        $capability = is_multisite() ? 'manage_network_options' : 'manage_options';
        if ( ! current_user_can( $capability ) ) {
            wp_die( esc_html__( 'You do not have permission to change these settings.', 'file-editor' ), 403 );
        }
        check_admin_referer( 'file_editor_save_settings' );

        $input = isset( $_POST[ FILE_EDITOR_OPTION_KEY ] ) ? wp_unslash( $_POST[ FILE_EDITOR_OPTION_KEY ] ) : array();
        $previous = $this->security->get_backups_per_file();
        $clean    = $this->sanitize_settings( $input );
        update_option( FILE_EDITOR_OPTION_KEY, $clean );

        // Only an intentionally enabled or lowered limit prunes existing copies.
        if ( $clean['backups_per_file'] > 0 && ( 0 === $previous || $clean['backups_per_file'] < $previous ) ) {
            $this->security->prune_all_backups();
        }

        wp_safe_redirect( admin_url( 'admin.php?page=file-editor' ) );
        exit;
    }

    public function sanitize_settings( $input ) {
        $clean = array();
        $clean['root_scope']       = in_array( $input['root_scope'] ?? '', array( 'abspath', 'wp-content', 'uploads' ), true ) ? $input['root_scope'] : 'abspath';
        $clean['max_upload_mb']    = max( 1, min( 1024, (int) ( $input['max_upload_mb'] ?? 100 ) ) );
        // Only roles that exist on this site.
        $existing_roles            = array_keys( wp_roles()->get_names() );
        $roles                     = ! empty( $input['allowed_roles'] ) ? array_map( 'sanitize_key', (array) $input['allowed_roles'] ) : array();
        $roles                     = array_values( array_intersect( array_unique( $roles ), $existing_roles ) );
        $clean['allowed_roles']    = ! empty( $roles ) ? $roles : array( 'administrator' );
        $clean['editor_theme']     = in_array( $input['editor_theme'] ?? '', array( 'dark', 'light' ), true ) ? $input['editor_theme'] : 'light';
        $clean['syntax_theme']     = in_array( $input['syntax_theme'] ?? '', array( 'default', 'one-dark', 'dracula', 'monokai', 'nord', 'solarized-light' ), true ) ? $input['syntax_theme'] : 'default';
        $clean['ui_font_size']     = max( 12, min( 18, (int) ( $input['ui_font_size'] ?? 15 ) ) );
        $clean['editor_font_size'] = max( 11, min( 20, (int) ( $input['editor_font_size'] ?? 13 ) ) );
        $clean['backup_on_save']   = ! empty( $input['backup_on_save'] );
        $clean['backups_per_file'] = max( 0, min( 100, (int) ( $input['backups_per_file'] ?? 0 ) ) );
        $clean['php_lint_check']   = ! empty( $input['php_lint_check'] );
        $clean['diff_before_save'] = in_array( $input['diff_before_save'] ?? '', array( 'never', 'protected', 'all' ), true ) ? $input['diff_before_save'] : 'protected';
        $clean['delete_data_on_uninstall'] = ! empty( $input['delete_data_on_uninstall'] );
        return $clean;
    }

    public function enqueue_assets( $hook ) {
        if ( false === strpos( (string) $hook, 'file-editor' ) ) {
            return;
        }

        if ( ! $this->security->user_has_access() ) {
            return;
        }

        $options = $this->security->get_options();

        // Enqueue WordPress native CodeMirror editor (no external CDN required)
        $cm_settings = wp_enqueue_code_editor( array( 'type' => 'application/x-httpd-php' ) );
        wp_enqueue_script( 'wp-theme-plugin-editor' );
        wp_enqueue_style( 'wp-codemirror' );

        wp_enqueue_style( 'dashicons' );
        wp_enqueue_style( 'file-editor-admin', FILE_EDITOR_PLUGIN_URL . 'assets/css/flmngr-wp-admin.css', array(), FILE_EDITOR_VERSION );
        // Linters bundled with WordPress, used by CodeMirror's lint addon for JS, CSS, JSON and HTML files.
        foreach ( array( 'jshint', 'csslint', 'jsonlint', 'htmlhint' ) as $linter ) {
            if ( wp_script_is( $linter, 'registered' ) ) {
                wp_enqueue_script( $linter );
            }
        }

        // heartbeat: "someone else is editing this file" warnings.
        wp_enqueue_script( 'file-editor-admin', FILE_EDITOR_PLUGIN_URL . 'assets/js/flmngr-wp-admin.js', array( 'jquery', 'heartbeat', 'wp-i18n' ), FILE_EDITOR_VERSION, true );

        $default_path = '/';
        $theme_dir    = function_exists( 'get_stylesheet_directory' ) ? get_stylesheet_directory() : '';
        if ( '' !== $theme_dir && is_dir( $theme_dir ) ) {
            $real_theme = realpath( $theme_dir );
            if ( false !== $real_theme && $this->security->is_within_root( $real_theme ) ) {
                $default_path = $this->security->to_relative_path( $real_theme );
            }
        }

        wp_set_script_translations( 'file-editor-admin', 'file-editor', FILE_EDITOR_PLUGIN_DIR . 'languages' );

        wp_localize_script( 'file-editor-admin', 'FlmngrWPConfig', array(
            'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
            'nonce'            => wp_create_nonce( 'file_editor_nonce' ),
            'prefix'           => 'file_editor',
            'siteSlug'         => $this->security->get_site_slug(),
            'rootLabel'        => $this->security->get_root_dir(),
            'rootUrl'          => $this->security->get_root_url(),
            'rootScope'        => $options['root_scope'],
            'defaultPath'      => $default_path,
            'maxUploadMb'      => (int) $options['max_upload_mb'],
            'scanLimit'        => FILE_EDITOR_Security::MAX_DIRECTORY_SCAN_ITEMS,
            'editorTheme'      => $options['editor_theme'],
            'syntaxTheme'      => in_array( $options['syntax_theme'] ?? 'default', array( 'default', 'one-dark', 'dracula', 'monokai', 'nord', 'solarized-light' ), true ) ? $options['syntax_theme'] : 'default',
            'uiFontSize'       => max( 12, min( 18, (int) ( $options['ui_font_size'] ?? 15 ) ) ),
            'editorFontSize'   => max( 11, min( 20, (int) ( $options['editor_font_size'] ?? 13 ) ) ),
            'codeMirror'       => $cm_settings,
            'locale'           => determine_locale(),
            'isMultisite'      => is_multisite(),
            'canEditCode'      => $this->security->user_can_edit_code(),
            'diffBeforeSave'   => in_array( $options['diff_before_save'] ?? 'protected', array( 'never', 'protected', 'all' ), true ) ? $options['diff_before_save'] : 'protected',
            'currentUser'      => wp_get_current_user()->user_login,
            'disallowFileMods' => $this->security->is_file_mods_disabled(),
            'disallowFileEdit' => $this->security->is_file_edit_disabled(),
            'features'         => array(
                'uploadDownload' => true,
                'archiveManager' => true,
                'codeEditor'     => true,
                'fullscreen'     => true,
                'mediaPreview'   => true,
            ),
        ) );
    }

    public function render_manager_page() {
        include FILE_EDITOR_PLUGIN_DIR . 'admin/views/manager-page.php';
    }

    public function render_settings_page() {
        include FILE_EDITOR_PLUGIN_DIR . 'admin/views/settings-page.php';
    }
}
}
