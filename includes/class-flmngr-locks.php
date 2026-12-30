<?php
/**
 * "Someone else is editing this file" warnings through the WordPress Heartbeat API,
 * like the post edit lock in WordPress.
 *
 * A lock is only a warning: it never blocks saving. Conflicting saves are still
 * caught by the hash check in FILE_EDITOR_Editor::ajax_save_file().
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_Locks' ) ) {
class FILE_EDITOR_Locks {

    /** A lock not refreshed by a heartbeat for this long is gone. */
    const LOCK_TTL = 75;

    /** At most this many open tabs are checked per heartbeat. */
    const MAX_PATHS = 20;

    /** @var FILE_EDITOR_Security */
    private $security;

    public function __construct( FILE_EDITOR_Security $security ) {
        $this->security = $security;
    }

    public function register_hooks() {
        add_filter( 'heartbeat_received', array( $this, 'on_heartbeat' ), 10, 2 );
        add_action( 'wp_ajax_file_editor_lock_release', array( $this, 'ajax_release' ) );
    }

    private function lock_key( $rel ) {
        return 'file_editor_lock_' . md5( $rel );
    }

    /**
     * Lock of a file held by another user, or null.
     *
     * @param string $rel Relative path.
     * @return array{user: string, since: string}|null
     */
    public function get_foreign_lock( $rel ) {
        $lock = get_transient( $this->lock_key( $rel ) );
        if ( ! is_array( $lock ) || empty( $lock['uid'] ) || (int) $lock['uid'] === get_current_user_id() ) {
            return null;
        }
        if ( empty( $lock['time'] ) || time() - (int) $lock['time'] > self::LOCK_TTL ) {
            return null;
        }
        return array(
            'user'  => (string) ( $lock['name'] ?? '' ),
            'since' => gmdate( 'c', (int) ( $lock['since'] ?? $lock['time'] ) ),
        );
    }

    /**
     * Takes or refreshes the current user's lock, unless another user holds it.
     *
     * @param string $rel Relative path.
     */
    private function refresh_own_lock( $rel ) {
        if ( null !== $this->get_foreign_lock( $rel ) ) {
            return;
        }
        $key  = $this->lock_key( $rel );
        $old  = get_transient( $key );
        $user = wp_get_current_user();
        $since = ( is_array( $old ) && (int) ( $old['uid'] ?? 0 ) === get_current_user_id() && ! empty( $old['since'] ) ) ? (int) $old['since'] : time();

        set_transient( $key, array(
            'uid'   => get_current_user_id(),
            'name'  => $user && $user->exists() ? $user->display_name : '',
            'time'  => time(),
            'since' => $since,
        ), self::LOCK_TTL * 2 );
    }

    /**
     * Normalizes a path sent by the browser to the relative path of an existing file, or ''.
     */
    private function to_existing_rel( $raw ) {
        if ( ! is_string( $raw ) || '' === $raw ) {
            return '';
        }
        $resolved = $this->security->resolve_safe_path( $this->security->sanitize_relative_path( $raw ), true );
        if ( is_wp_error( $resolved ) || ! is_file( $resolved ) ) {
            return '';
        }
        return $this->security->to_relative_path( $resolved );
    }

    /**
     * Heartbeat: data.file_editor_lock = { active: "<path>", open: ["<path>", ...] }.
     * Response: file_editor_lock = { locks: { "<path>": { user, since } } }.
     */
    public function on_heartbeat( $response, $data ) {
        if ( empty( $data['file_editor_lock'] ) || ! is_array( $data['file_editor_lock'] ) || ! $this->security->user_has_access() ) {
            return $response;
        }
        $req = $data['file_editor_lock'];

        $active = $this->to_existing_rel( $req['active'] ?? '' );
        if ( '' !== $active ) {
            $this->refresh_own_lock( $active );
        }

        $locks = array();
        $open  = isset( $req['open'] ) && is_array( $req['open'] ) ? array_slice( $req['open'], 0, self::MAX_PATHS ) : array();
        foreach ( $open as $raw ) {
            $rel = $this->to_existing_rel( $raw );
            if ( '' === $rel ) {
                continue;
            }
            $lock = $this->get_foreign_lock( $rel );
            if ( $lock ) {
                $locks[ $rel ] = $lock;
            }
        }

        $response['file_editor_lock'] = array( 'locks' => (object) $locks );
        return $response;
    }

    /**
     * Releases the current user's lock when a tab is closed.
     */
    public function ajax_release() {
        $this->security->verify_ajax_request();
        $rel = $this->to_existing_rel( isset( $_POST['path'] ) ? wp_unslash( $_POST['path'] ) : '' );
        if ( '' !== $rel ) {
            $lock = get_transient( $this->lock_key( $rel ) );
            if ( is_array( $lock ) && (int) ( $lock['uid'] ?? 0 ) === get_current_user_id() ) {
                delete_transient( $this->lock_key( $rel ) );
            }
        }
        wp_send_json_success();
    }
}
}
