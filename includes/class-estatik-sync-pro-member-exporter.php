<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Authenticated, stateless Member exports. No importer or schedule is invoked.
 * CSV pages are assembled in the administrator's browser only after completion.
 */
final class Estatik_SyncPro_Member_Exporter {
    const ACTION = 'estatik_syncpro_export_members_page';
    const CURSOR_TTL = 3600;
    const MAX_PAGES = 10000;

    public function register_hooks() {
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
        add_action( 'wp_ajax_' . self::ACTION, array( $this, 'handle_page' ) );
    }

    public function enqueue_assets() {
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( 'es_mls' !== $page || ! current_user_can( 'manage_options' ) || ! function_exists( 'es_mls_get_active_profile_id' ) || ! function_exists( 'es_mls_get_profile' ) ) {
            return;
        }

        $profile_id = (string) es_mls_get_active_profile_id();
        $profile = $profile_id ? es_mls_get_profile( $profile_id ) : null;
        if ( ! $profile || ! is_a( $profile, 'Es_Web_Api_Profile' ) ) {
            return;
        }

        $plugin_file = dirname( __DIR__ ) . '/estatik-sync-pro.php';
        wp_enqueue_style( 'estatik-syncpro-member-export', plugins_url( 'assets/css/member-export.css', $plugin_file ), array(), Estatik_SyncPro::VERSION );
        wp_enqueue_script( 'estatik-syncpro-member-export', plugins_url( 'assets/js/member-export.js', $plugin_file ), array(), Estatik_SyncPro::VERSION, true );
        wp_localize_script( 'estatik-syncpro-member-export', 'EstatikSyncProExport', array(
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( self::nonce_action( $profile_id ) ),
            'profileId' => $profile_id,
            'filename' => 'agents-' . wp_date( 'Y-m-d' ) . '.csv',
            'strings' => array(
                'button' => __( 'Export All Agents CSV', 'estatik-sync-pro' ),
                'scope' => __( 'Exports all agents from this connection. Preview filters are ignored. Columns: name, email, membercity.', 'estatik-sync-pro' ),
                'preparing' => __( 'Starting agent export...', 'estatik-sync-pro' ),
                'progress' => __( '{rows} agents read', 'estatik-sync-pro' ),
                'progressTotal' => __( '{rows} of {total} agents read', 'estatik-sync-pro' ),
                'complete' => __( '{rows} agents exported. Your CSV is ready.', 'estatik-sync-pro' ),
                'error' => __( 'The export could not finish. No partial CSV was created. Please try again.', 'estatik-sync-pro' ),
                'retry' => __( 'Retry export', 'estatik-sync-pro' ),
                'retrying' => __( 'Retrying this page (attempt {attempt})...', 'estatik-sync-pro' ),
                'cancel' => __( 'Cancel export', 'estatik-sync-pro' ),
                'cancelled' => __( 'Export cancelled. No CSV was created.', 'estatik-sync-pro' ),
                'download' => __( 'Download CSV', 'estatik-sync-pro' ),
            ),
        ) );
    }

    private static function nonce_action( $profile_id ) {
        return self::ACTION . '|' . $profile_id;
    }

    /** Every page is authenticated separately; no public AJAX route is registered. */
    public function handle_page() {
        nocache_headers();
        try {
            if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
                throw new Estatik_SyncPro_Export_Error( __( 'Use the Export All Agents CSV button to start an export.', 'estatik-sync-pro' ), 405 );
            }
            if ( ! current_user_can( 'manage_options' ) ) {
                throw new Estatik_SyncPro_Export_Error( __( 'You do not have permission to export agents.', 'estatik-sync-pro' ), 403 );
            }

            $profile_id = isset( $_POST['profile_id'] ) && is_string( $_POST['profile_id'] ) ? sanitize_text_field( wp_unslash( $_POST['profile_id'] ) ) : '';
            $nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? wp_unslash( $_POST['nonce'] ) : '';
            if ( '' === $profile_id || strlen( $profile_id ) > 200 || ! wp_verify_nonce( $nonce, self::nonce_action( $profile_id ) ) ) {
                throw new Estatik_SyncPro_Export_Error( __( 'The export session expired. Reload the MLS page and try again.', 'estatik-sync-pro' ), 403 );
            }
            if ( isset( $_POST['cursor'] ) && ! is_string( $_POST['cursor'] ) ) {
                throw new Estatik_SyncPro_Export_Error( __( 'The export continuation is invalid. Start a new export.', 'estatik-sync-pro' ), 400 );
            }
            $cursor = isset( $_POST['cursor'] ) ? wp_unslash( $_POST['cursor'] ) : '';
            $data = $this->page_response( $profile_id, $cursor );
        } catch ( Estatik_SyncPro_Export_Error $error ) {
            $code = (int) $error->getCode();
            $retryable = 429 === $code || ( $code >= 500 && $code <= 599 );
            $status = $code >= 400 && $code <= 599 ? $code : 400;
            wp_send_json_error( array(
                'message' => $error->getMessage(),
                'retryable' => $retryable,
                'retry_after' => method_exists( $error, 'get_retry_after' ) ? $error->get_retry_after() : 0,
            ), $status );
            return;
        } catch ( Throwable $error ) {
            // Native HTTP exceptions may contain Authorization headers or member data.
            wp_send_json_error( array(
                'message' => __( 'The export could not read this MLS connection. Check the connection in Estatik and try again. No partial CSV was created.', 'estatik-sync-pro' ),
                'retryable' => false,
                'retry_after' => 0,
            ), 500 );
            return;
        }

        wp_send_json_success( $data );
    }

    private function page_response( $profile_id, $cursor ) {
        if ( ! function_exists( 'es_mls_get_active_profile_id' ) || ! function_exists( 'es_mls_get_profile' ) || ! function_exists( 'es_mls_get_mls_api' ) ) {
            throw new Estatik_SyncPro_Export_Error( __( 'Activate Estatik with MLS Web API support before exporting agents.', 'estatik-sync-pro' ), 400 );
        }
        if ( (string) es_mls_get_active_profile_id() !== $profile_id ) {
            throw new Estatik_SyncPro_Export_Error( __( 'The active MLS connection changed. Reload the page before exporting.', 'estatik-sync-pro' ), 409 );
        }

        $profile = es_mls_get_profile( $profile_id );
        if ( ! $profile || ! is_a( $profile, 'Es_Web_Api_Profile' ) ) {
            throw new Estatik_SyncPro_Export_Error( __( 'Agent CSV export requires an Estatik MLS Web API connection.', 'estatik-sync-pro' ), 400 );
        }
        if ( ! $profile->is_valid_connection ) {
            // Avoid the native API constructor's connect/disconnect side effects.
            throw new Estatik_SyncPro_Export_Error( __( 'Reconnect this MLS profile in Estatik before exporting agents.', 'estatik-sync-pro' ), 409 );
        }

        $state = array( 'url' => null, 'page' => 0, 'rows' => 0, 'total' => null, 'expires' => time() + self::CURSOR_TTL );
        if ( '' !== $cursor ) {
            $state = self::decode_cursor( $cursor, $profile_id, (string) $profile->url, get_current_user_id() );
        }
        if ( $state['page'] >= self::MAX_PAGES ) {
            throw new Estatik_SyncPro_Export_Error( __( 'The MLS pagination did not finish within the export limit. No CSV was created.', 'estatik-sync-pro' ), 400 );
        }

        $api = es_mls_get_mls_api( $profile_id );
        if ( ! is_object( $api ) || ! is_callable( array( $api, 'get_http_client' ) ) || ! is_callable( array( $api, 'get_authorization_header' ) ) ) {
            throw new Estatik_SyncPro_Export_Error( __( 'This Estatik API client does not support agent CSV export.', 'estatik-sync-pro' ), 400 );
        }
        $reader = new Estatik_SyncPro_Member_Reader( $api );
        $page = $reader->fetch_page( $state['url'] );
        $rows = $state['rows'] + count( $page['rows'] );
        $total = null !== $state['total'] ? $state['total'] : $page['total'];
        $done = '' === $page['next_url'];

        if ( null !== $state['total'] && null !== $page['total'] && $state['total'] !== $page['total'] ) {
            throw new Estatik_SyncPro_Export_Error( __( 'The MLS record count changed during export. Start again to obtain a complete CSV.', 'estatik-sync-pro' ), 409 );
        }
        if ( null !== $total && ( $rows > $total || ( $done && $rows !== $total ) ) ) {
            throw new Estatik_SyncPro_Export_Error( __( 'The MLS returned an incomplete or inconsistent result set. No CSV was created. Please start the export again.', 'estatik-sync-pro' ), 409 );
        }

        $next_cursor = '';
        if ( ! $done ) {
            $next_cursor = self::encode_cursor( array(
                'url' => $page['next_url'],
                'page' => $state['page'] + 1,
                'rows' => $rows,
                'total' => $total,
                'expires' => $state['expires'],
            ), $profile_id, (string) $profile->url, get_current_user_id() );
        }

        return array(
            'csv' => self::csv_chunk( $page['rows'], 0 === $state['page'] ),
            'cursor' => $next_cursor,
            'rows' => $rows,
            'total' => $total,
            'page' => $state['page'] + 1,
            'page_id' => $page['page_id'],
            'done' => $done,
        );
    }

    /** Sign server-issued continuations; callers cannot supply arbitrary API URLs. */
    public static function encode_cursor( array $state, $profile_id, $base_url, $user_id ) {
        $payload = array(
            'v' => 1,
            'user' => (int) $user_id,
            'profile' => (string) $profile_id,
            'base' => hash( 'sha256', $base_url ),
            'state' => $state,
        );
        $encoded = rtrim( strtr( base64_encode( wp_json_encode( $payload ) ), '+/', '-_' ), '=' );
        return $encoded . '.' . hash_hmac( 'sha256', $encoded, wp_salt( 'nonce' ) );
    }

    public static function decode_cursor( $cursor, $profile_id, $base_url, $user_id ) {
        $invalid = __( 'The export continuation expired or is invalid. Start a new export.', 'estatik-sync-pro' );
        if ( ! is_string( $cursor ) || strlen( $cursor ) > 32768 || ! preg_match( '/^([A-Za-z0-9_-]+)\.([a-f0-9]{64})$/D', $cursor, $parts ) ) {
            throw new Estatik_SyncPro_Export_Error( $invalid, 400 );
        }
        $signature = hash_hmac( 'sha256', $parts[1], wp_salt( 'nonce' ) );
        if ( ! hash_equals( $signature, $parts[2] ) ) {
            throw new Estatik_SyncPro_Export_Error( $invalid, 403 );
        }
        $json = base64_decode( strtr( $parts[1], '-_', '+/' ), true );
        $data = false !== $json ? json_decode( $json, true ) : null;
        if ( ! is_array( $data ) || 1 !== ( isset( $data['v'] ) ? $data['v'] : null ) || (int) $user_id !== ( isset( $data['user'] ) ? $data['user'] : null ) || $profile_id !== ( isset( $data['profile'] ) ? $data['profile'] : null ) || hash( 'sha256', $base_url ) !== ( isset( $data['base'] ) ? $data['base'] : null ) || ! isset( $data['state'] ) || ! is_array( $data['state'] ) ) {
            throw new Estatik_SyncPro_Export_Error( $invalid, 403 );
        }

        $state = $data['state'];
        if ( ! isset( $state['url'], $state['page'], $state['rows'], $state['expires'] ) || ! is_string( $state['url'] ) || '' === $state['url'] || ! is_int( $state['page'] ) || $state['page'] < 1 || ! is_int( $state['rows'] ) || $state['rows'] < 0 || ! is_int( $state['expires'] ) || $state['expires'] < time() || ! array_key_exists( 'total', $state ) || ( null !== $state['total'] && ( ! is_int( $state['total'] ) || $state['total'] < 0 ) ) ) {
            throw new Estatik_SyncPro_Export_Error( $invalid, 400 );
        }
        return $state;
    }

    /** Encode complete records; blank fields and shared emails remain separate rows. */
    public static function csv_chunk( array $rows, $include_header = false ) {
        $stream = fopen( 'php://memory', 'w+' );
        if ( false === $stream ) {
            throw new Estatik_SyncPro_Export_Error( __( 'Unable to prepare the CSV data.', 'estatik-sync-pro' ), 500 );
        }
        try {
            if ( $include_header ) {
                fwrite( $stream, "\xEF\xBB\xBF" );
                self::write_csv_row( $stream, array( 'name', 'email', 'membercity' ) );
            }
            foreach ( $rows as $row ) {
                if ( ! is_array( $row ) ) {
                    throw new Estatik_SyncPro_Export_Error( __( 'The MLS returned an invalid Member record. No CSV was created.', 'estatik-sync-pro' ), 400 );
                }
                $name = self::value_text( isset( $row['MemberFullName'] ) ? $row['MemberFullName'] : null );
                if ( '' === trim( $name ) ) {
                    $name = trim( self::value_text( isset( $row['MemberFirstName'] ) ? $row['MemberFirstName'] : null ) ) . ' ' . trim( self::value_text( isset( $row['MemberLastName'] ) ? $row['MemberLastName'] : null ) );
                    $name = trim( $name );
                }
                self::write_csv_row( $stream, array(
                    self::csv_literal( $name ),
                    self::csv_literal( self::value_text( isset( $row['MemberEmail'] ) ? $row['MemberEmail'] : null ) ),
                    self::csv_literal( self::value_text( isset( $row['MemberCity'] ) ? $row['MemberCity'] : null ) ),
                ) );
            }
            rewind( $stream );
            $csv = stream_get_contents( $stream );
            if ( false === $csv ) {
                throw new Estatik_SyncPro_Export_Error( __( 'Unable to prepare the CSV data.', 'estatik-sync-pro' ), 500 );
            }
            return $csv;
        } finally {
            fclose( $stream );
        }
    }

    private static function write_csv_row( $stream, array $values ) {
        if ( false === fputcsv( $stream, $values, ',', '"', '' ) ) {
            throw new Estatik_SyncPro_Export_Error( __( 'Unable to prepare the CSV data.', 'estatik-sync-pro' ), 500 );
        }
    }

    private static function value_text( $value ) {
        if ( null === $value ) {
            return '';
        }
        return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
    }

    private static function csv_literal( $value ) {
        // Quoting alone does not stop spreadsheet programs from evaluating formulas.
        if ( preg_match( '/^[\s\p{Z}\p{C}]*[=+\-@]/u', $value ) || preg_match( '/^[\t\r\n]/', $value ) ) {
            return "'" . $value;
        }
        return $value;
    }
}
