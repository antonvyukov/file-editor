<?php
/**
 * Plugin Name:       File Editor
 * Plugin URI:        https://wordpress.org/
 * Description:       Standalone WordPress file manager with directory tree, uploads, ZIP archives, media previews, and a full-screen code editor with syntax highlighting.
 * Version:           1.38
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Web-Steps - клуб веб-разработчиков на WordPress
 * Author URI:        https://web-steps.ru/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       file-editor
 * Update URI:        https://github.com/antonvyukov/file-editor
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'FILE_EDITOR_VERSION' ) ) {
    define( 'FILE_EDITOR_VERSION', '1.38' );
}
if ( ! defined( 'FILE_EDITOR_PLUGIN_FILE' ) ) {
    define( 'FILE_EDITOR_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'FILE_EDITOR_PLUGIN_DIR' ) ) {
    define( 'FILE_EDITOR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
}
if ( ! defined( 'FILE_EDITOR_PLUGIN_URL' ) ) {
    define( 'FILE_EDITOR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'FILE_EDITOR_OPTION_KEY' ) ) {
    define( 'FILE_EDITOR_OPTION_KEY', 'file_editor_settings' );
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-flmngr-security.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/translations.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-flmngr-backend.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-flmngr-archives.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-flmngr-editor.php';
require_once plugin_dir_path( __FILE__ ) . 'admin/class-flmngr-admin.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-file-editor-updater.php';

/**
 * Default plugin options stored on activation.
 */
if ( ! function_exists( 'file_editor_get_default_options' ) ) {
    function file_editor_get_default_options() {
        return array(
            'root_scope'       => 'abspath',
            'max_upload_mb'    => 100,
            'allowed_roles'    => array( 'administrator' ),
            'editor_theme'     => 'light',
            'syntax_theme'     => 'default',
            'ui_font_size'     => 15,
            'editor_font_size' => 13,
            'backup_on_save'   => true,
            'php_lint_check'   => true,
        );
    }
}

register_activation_hook( __FILE__, function( $network_wide = false ) {
    if ( false === get_option( FILE_EDITOR_OPTION_KEY ) ) {
        add_option( FILE_EDITOR_OPTION_KEY, file_editor_get_default_options() );
    }
    if (
        ! $network_wide &&
        ! isset( $_GET['activate-multi'] ) &&
        ! ( defined( 'WP_CLI' ) && WP_CLI ) &&
        ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
    ) {
        set_transient( 'file_editor_activation_redirect', 1, 60 );
    }
} );

add_action( 'plugins_loaded', function() {
    if ( defined( 'FILE_EDITOR_BOOTED' ) ) {
        return;
    }
    define( 'FILE_EDITOR_BOOTED', true );

    $security = new FILE_EDITOR_Security();
    $backend  = new FILE_EDITOR_Backend( $security );
    $backend->register_hooks();

    $archives = new FILE_EDITOR_Archives( $security );
    $archives->register_hooks();

    $editor = new FILE_EDITOR_Editor( $security );
    $editor->register_hooks();

    ( new FILE_EDITOR_Updater() )->register_hooks();

    if ( is_admin() ) {
        $admin = new FILE_EDITOR_Admin( $security );
        $admin->register_hooks();
    }
} );

/**
 * Shortcode [flmngr_files] linking authorized users to the WP File Manager.
 */
if ( ! shortcode_exists( 'flmngr_files' ) ) {
    add_shortcode( 'flmngr_files', function( $atts ) {
        $security = new FILE_EDITOR_Security();
        if ( ! $security->user_has_access() ) {
            return '<p class="flmngr-no-access">' . esc_html__( 'You do not have permission to access the file manager.', 'file-editor' ) . '</p>';
        }

        $atts = shortcode_atts( array(
            'title' => __( 'Open File Manager', 'file-editor' ),
        ), $atts, 'flmngr_files' );

        return sprintf(
            '<a class="button button-primary" href="%s">%s</a>',
            esc_url( admin_url( 'admin.php?page=file-editor' ) ),
            esc_html( $atts['title'] )
        );
    } );
}
