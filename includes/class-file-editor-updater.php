<?php
/**
 * WordPress plugin updates from GitHub Releases.
 */
defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'FILE_EDITOR_Updater' ) ) {
class FILE_EDITOR_Updater {

    const REPO  = 'antonvyukov/file-editor';
    const SLUG  = 'file-editor';
    const CACHE = 'file_editor_github_release';

    public function register_hooks() {
        add_filter( 'update_plugins_github.com', array( $this, 'check_update' ), 10, 3 );
        add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
    }

    public function check_update( $update, $plugin_data, $plugin_file ) {
        if ( plugin_basename( FILE_EDITOR_PLUGIN_FILE ) !== $plugin_file ) {
            return $update;
        }

        $release = $this->get_release();
        if ( ! $release ) {
            return $update;
        }

        // WordPress compares the release version with the installed version.
        return array(
            'slug'         => self::SLUG,
            'version'      => $release['version'],
            'url'          => 'https://github.com/' . self::REPO,
            'package'      => $release['package'],
            'requires'     => $plugin_data['RequiresWP'],
            'requires_php' => $plugin_data['RequiresPHP'],
        );
    }

    public function plugin_info( $result, $action, $args ) {
        if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
            return $result;
        }

        $release = $this->get_release();
        if ( ! $release ) {
            return $result;
        }

        return (object) array(
            'name'          => 'File Editor',
            'slug'          => self::SLUG,
            'version'       => $release['version'],
            'homepage'      => 'https://github.com/' . self::REPO,
            'download_link' => $release['package'],
            'last_updated'  => $release['date'],
            'sections'      => array(
                'changelog' => wpautop( esc_html( $release['notes'] ) ),
            ),
        );
    }

    private function get_release() {
        $cached = get_site_transient( self::CACHE );
        if ( is_array( $cached ) ) {
            return $cached ?: null;
        }

        $response = wp_remote_get(
            'https://api.github.com/repos/' . self::REPO . '/releases/latest',
            array(
                'timeout' => 10,
                'headers' => array( 'Accept' => 'application/vnd.github+json' ),
            )
        );

        $release = array();
        if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
            $release = $this->parse_release( json_decode( wp_remote_retrieve_body( $response ), true ) );
        }

        // Cache failures too, to avoid exhausting the public GitHub API rate limit.
        set_site_transient( self::CACHE, $release, $release ? HOUR_IN_SECONDS : 15 * MINUTE_IN_SECONDS );

        return $release ?: null;
    }

    private function parse_release( $data ) {
        if ( ! is_array( $data ) || ! empty( $data['draft'] ) || ! empty( $data['prerelease'] ) ||
            ! isset( $data['tag_name'], $data['assets'] ) || ! is_string( $data['tag_name'] ) ||
            ! is_array( $data['assets'] ) || ! preg_match( '/^v([0-9]+(?:\.[0-9]+)+)$/D', $data['tag_name'], $matches ) ) {
            return array();
        }

        $version = $matches[1];
        $name    = self::SLUG . '-' . $version . '.zip';
        $package = 'https://github.com/' . self::REPO . '/releases/download/' . $data['tag_name'] . '/' . $name;

        foreach ( $data['assets'] as $asset ) {
            if ( ! is_array( $asset ) || ( $asset['name'] ?? '' ) !== $name ||
                ( $asset['browser_download_url'] ?? '' ) !== $package ||
                ( $asset['state'] ?? '' ) !== 'uploaded' ) {
                continue;
            }

            return array(
                'version' => $version,
                'package' => $package,
                'notes'   => is_string( $data['body'] ?? null ) ? $data['body'] : '',
                'date'    => is_string( $data['published_at'] ?? null ) ? $data['published_at'] : '',
            );
        }

        return array();
    }
}
}
