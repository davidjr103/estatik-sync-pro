<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Estatik_SyncPro {
    const VERSION = '1.2.0';
    const OPTION_DEBUG_ENABLED = 'estatik_syncpro_debug_enabled';
    const OPTION_DEBUG_LOG_HTTP = 'estatik_syncpro_debug_log_http';
    const DEBUG_LOG_FILE = 'estatik-syncpro-debug.log';
    const POST_TYPE = 'properties';

    const META_LAST_SYNCED_AT  = '_esp_mls_last_synced_at';
    const META_LAST_CHECKED_AT = '_esp_mls_last_checked_at';
    const META_LAST_SEEN_AT    = '_esp_mls_last_seen_in_mls_at';
    const META_LAST_STATUS     = '_esp_mls_last_sync_status';
    const META_LAST_NOTE       = '_esp_mls_last_sync_note';
    const META_LAST_MLS_UPDATE = '_esp_mls_last_seen_update_value';
    const META_LAST_CHECKED_SCHEDULE_ID  = '_esp_mls_last_checked_schedule_id';
    const META_LAST_ACTION              = '_esp_mls_last_actualizer_action';
    const META_LAST_ACTION_AT           = '_esp_mls_last_actualizer_action_at';
    const META_LAST_ACTION_SCHEDULE_ID  = '_esp_mls_last_actualizer_schedule_id';
    const META_LAST_ACTION_DETAIL       = '_esp_mls_last_actualizer_action_detail';
    const META_LAST_REMOTE_STATUS       = '_esp_mls_last_remote_standard_status';
    const META_LAST_POST_STATUS         = '_esp_mls_last_post_status';
    const META_LAST_DIAGNOSTIC_WARNING  = '_esp_mls_last_diagnostic_warning';
    const META_LAST_RULE_EVAL          = '_esp_mls_last_rule_eval';
    const META_LAST_RULE_EVAL_AT       = '_esp_mls_last_rule_eval_at';
    const META_LAST_RULE_EVAL_DETAIL   = '_esp_mls_last_rule_eval_detail';
    const META_LAST_ENFORCEMENT        = '_esp_mls_last_enforcement';
    const META_LAST_ENFORCEMENT_AT     = '_esp_mls_last_enforcement_at';
    const META_IMAGE_AUDIT_STATUS      = '_esp_mls_image_audit_status';
    const META_IMAGE_AUDIT_AT          = '_esp_mls_image_audit_at';
    const META_IMAGE_AUDIT_DETAIL      = '_esp_mls_image_audit_detail';

    private static $instance = null;

    public static function instance() {
        if ( null === self::$instance ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action( 'plugins_loaded', array( $this, 'register_hooks' ) );
    }

    public function register_hooks() {
        $member_exporter = new Estatik_SyncPro_Member_Exporter();
        $member_exporter->register_hooks();

        add_action( 'admin_menu', array( $this, 'register_settings_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_post_estatik_syncpro_clear_debug_log', array( $this, 'handle_clear_debug_log' ) );
        add_action( 'admin_post_estatik_syncpro_download_debug_log', array( $this, 'handle_download_debug_log' ) );
        add_action( 'admin_init', array( $this, 'maybe_start_estatik_ajax_response_logger' ), 1 );
        add_action( 'estatik_syncpro_audit_property_images', array( $this, 'audit_property_images' ), 10, 1 );

        add_action( 'added_post_meta', array( $this, 'watch_post_meta' ), 20, 4 );
        add_action( 'updated_post_meta', array( $this, 'watch_post_meta' ), 20, 4 );
        add_action( 'save_post', array( $this, 'handle_save_post' ), 999, 3 );
        add_action( 'add_attachment', array( $this, 'log_attachment_created' ), 20, 1 );

        add_filter( 'es_property_default_fields', array( $this, 'register_estatik_default_fields' ) );
        add_filter( 'es_property_get_field_value', array( $this, 'filter_estatik_field_value' ), 10, 3 );
        add_filter( 'es_property_save_field_value', array( $this, 'filter_estatik_save_field_value' ), 10, 2 );
        add_filter( 'es_format_value', array( $this, 'filter_estatik_format_value' ), 10, 4 );
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
        add_filter( 'http_request_args', array( $this, 'add_estatik_image_import_headers' ), 20, 2 );
        add_action( 'http_api_debug', array( $this, 'log_http_api_debug' ), 10, 5 );
        add_filter( 'es_mls_media_data', array( $this, 'inspect_estatik_media_data' ), 20, 3 );
        add_filter( 'es_mls_get_media', array( $this, 'inspect_estatik_media_collection' ), 20, 3 );
        add_filter( 'wp_check_filetype_and_ext', array( $this, 'fallback_estatik_image_filetype' ), 99, 4 );

        add_filter( 'es_mls_get_base_entity_fields', array( $this, 'register_member_agent_mls_update_field' ), 20, 2 );
        add_filter( 'es_mls_render_field_config', array( $this, 'enhance_member_agent_field_config' ), 20, 2 );

        add_filter( 'manage_edit-' . self::POST_TYPE . '_columns', array( $this, 'register_admin_columns' ) );
        add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_admin_column' ), 10, 2 );
        add_filter( 'manage_edit-' . self::POST_TYPE . '_sortable_columns', array( $this, 'register_sortable_columns' ) );
        add_filter( 'request', array( $this, 'map_sort_request_vars' ) );
        add_filter( 'es_property_archive_meta_order_keys', array( $this, 'register_estatik_meta_order_keys' ) );
        add_action( 'pre_get_posts', array( $this, 'adjust_estatik_admin_sort_clause' ), 50 );
        add_filter( 'posts_clauses', array( $this, 'apply_admin_sort_sql' ), 50, 2 );
        add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );

        add_filter( 'es_mls_get_entities_mls_ids_to_check_property_sql', array( $this, 'filter_actualizer_candidate_sql' ), 20, 2 );

        add_action( 'es_mls_actualizator_before_unpublish_entity', array( $this, 'capture_actualizer_unpublish' ), 20, 4 );
        add_action( 'es_mls_actualizator_before_delete_entity', array( $this, 'capture_actualizer_delete' ), 20, 4 );
        add_action( 'es_mls_actualizator_after_update_entity', array( $this, 'capture_actualizer_update' ), 20, 4 );
        add_action( 'transition_post_status', array( $this, 'capture_post_status_transition' ), 20, 3 );

        add_shortcode( 'estatik_syncpro_last_checked', array( $this, 'shortcode_last_checked' ) );
        add_shortcode( 'estatik_syncpro_last_synced', array( $this, 'shortcode_last_synced' ) );
        add_shortcode( 'estatik_syncpro_last_seen', array( $this, 'shortcode_last_seen' ) );
    }

    public function register_settings_page() {
        add_options_page(
            'Estatik SyncPro Settings',
            'Estatik SyncPro',
            'manage_options',
            'estatik-syncpro-settings',
            array( $this, 'render_settings_page' )
        );
    }

    public function register_settings() {
        register_setting( 'estatik_syncpro_settings', self::OPTION_DEBUG_ENABLED, array(
            'type'              => 'boolean',
            'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
            'default'           => false,
        ) );

        register_setting( 'estatik_syncpro_settings', self::OPTION_DEBUG_LOG_HTTP, array(
            'type'              => 'boolean',
            'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
            'default'           => true,
        ) );

        add_settings_section(
            'estatik_syncpro_debug_section',
            'Debug Logging',
            array( $this, 'render_debug_section_intro' ),
            'estatik-syncpro-settings'
        );

        add_settings_field(
            self::OPTION_DEBUG_ENABLED,
            'Enable debug logging',
            array( $this, 'render_debug_enabled_field' ),
            'estatik-syncpro-settings',
            'estatik_syncpro_debug_section'
        );

        add_settings_field(
            self::OPTION_DEBUG_LOG_HTTP,
            'Log HTTP image requests',
            array( $this, 'render_debug_http_field' ),
            'estatik-syncpro-settings',
            'estatik_syncpro_debug_section'
        );
    }

    public function sanitize_checkbox( $value ) {
        return ! empty( $value ) ? 1 : 0;
    }

    public function render_debug_section_intro() {
        echo '<p>Debug logging is off by default. Enable it temporarily while troubleshooting Estatik MLS imports, image downloads, actualizer checks, or SyncPro stamps.</p>';
    }

    public function render_debug_enabled_field() {
        $enabled = $this->is_debug_enabled();
        echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_DEBUG_ENABLED ) . '" value="1" ' . checked( $enabled, true, false ) . '> Write SyncPro events to <code>wp-content/' . esc_html( self::DEBUG_LOG_FILE ) . '</code></label>';
    }

    public function render_debug_http_field() {
        $enabled = (bool) get_option( self::OPTION_DEBUG_LOG_HTTP, true );
        echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_DEBUG_LOG_HTTP ) . '" value="1" ' . checked( $enabled, true, false ) . '> Include WordPress HTTP API request/response diagnostics for relevant Estatik image requests</label>';
        echo '<p class="description">Only applies when debug logging is enabled. Response bodies are truncated and sensitive URL parameters are redacted.</p>';
    }

    public function render_settings_page() {
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $log_path   = $this->get_debug_log_path();
        $log_exists = file_exists( $log_path );
        $log_size   = $log_exists ? size_format( filesize( $log_path ) ) : '0 B';
        ?>
        <div class="wrap">
            <h1>Estatik SyncPro Settings</h1>

            <?php if ( isset( $_GET['estatik_syncpro_log_cleared'] ) ) : ?>
                <div class="notice notice-success is-dismissible"><p>Debug log cleared.</p></div>
            <?php endif; ?>

            <form method="post" action="options.php">
                <?php
                settings_fields( 'estatik_syncpro_settings' );
                do_settings_sections( 'estatik-syncpro-settings' );
                submit_button( 'Save Settings' );
                ?>
            </form>

            <hr>
            <h2>Debug Log</h2>
            <p><strong>Path:</strong> <code><?php echo esc_html( $log_path ); ?></code></p>
            <p><strong>Current size:</strong> <?php echo esc_html( $log_size ); ?></p>
            <p>
                <?php if ( $log_exists && filesize( $log_path ) > 0 ) : ?>
                    <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=estatik_syncpro_download_debug_log' ), 'estatik_syncpro_download_debug_log' ) ); ?>">Download Log</a>
                <?php else : ?>
                    <button class="button" disabled>Download Log</button>
                <?php endif; ?>
                <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=estatik_syncpro_clear_debug_log' ), 'estatik_syncpro_clear_debug_log' ) ); ?>">Clear Log</a>
            </p>
            <p class="description">Recommended workflow: enable logging, run one manual import, download the log, then disable logging again.</p>
        </div>
        <?php
    }

    public function handle_clear_debug_log() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized.', 'estatik-sync-pro' ) );
        }

        check_admin_referer( 'estatik_syncpro_clear_debug_log' );
        file_put_contents( $this->get_debug_log_path(), '' );
        wp_safe_redirect( add_query_arg( 'estatik_syncpro_log_cleared', '1', admin_url( 'options-general.php?page=estatik-syncpro-settings' ) ) );
        exit;
    }

    public function handle_download_debug_log() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'Unauthorized.', 'estatik-sync-pro' ) );
        }

        check_admin_referer( 'estatik_syncpro_download_debug_log' );
        $path = $this->get_debug_log_path();

        if ( ! file_exists( $path ) ) {
            wp_die( esc_html__( 'Debug log does not exist yet.', 'estatik-sync-pro' ) );
        }

        nocache_headers();
        header( 'Content-Type: text/plain; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . self::DEBUG_LOG_FILE . '"' );
        header( 'Content-Length: ' . filesize( $path ) );
        readfile( $path );
        exit;
    }

    public function watch_post_meta( $meta_id, $post_id, $meta_key, $meta_value ) {
        unset( $meta_id );

        if ( ! $this->is_property_post( $post_id ) || ! is_string( $meta_key ) ) {
            return;
        }

        if ( 0 === strpos( $meta_key, '_esp_' ) ) {
            return;
        }

        if ( ! $this->is_watched_meta_key( $meta_key ) ) {
            return;
        }

        $this->debug_log( 'watched meta change', array(
            'post_id'  => $post_id,
            'meta_key' => $meta_key,
            'value'    => $this->preview_value( $meta_value ),
        ) );

        if ( in_array( $meta_key, array( 'es_property_photo_timestamp', 'es_property_mls_update_date', 'es_property_property_mls_id' ), true ) || preg_match( '/^es_mls_actualizer_\d+_timestamp_id$/', $meta_key ) ) {
            $this->schedule_missing_image_audit( $post_id );
        }

        if ( preg_match( '/^es_mls_actualizer_(\d+)_timestamp_id$/', $meta_key, $matches ) ) {
            $schedule_id = absint( $matches[1] );
            $this->stamp( $post_id, array(
                self::META_LAST_CHECKED_AT          => $this->now(),
                self::META_LAST_SEEN_AT             => $this->now(),
                self::META_LAST_STATUS              => 'checked',
                self::META_LAST_NOTE                => 'Property was marked as seen by Estatik actualizer schedule #' . $schedule_id . '.',
                self::META_LAST_CHECKED_SCHEDULE_ID => $schedule_id,
                self::META_LAST_POST_STATUS         => get_post_status( $post_id ),
            ) );
            $this->run_runtime_actualizer_diagnostics( $post_id, $schedule_id );
            return;
        }

        if ( 'es_property_mls_update_date' === $meta_key ) {
            $new_value  = is_scalar( $meta_value ) ? (string) $meta_value : '';
            $prev_value = (string) get_post_meta( $post_id, self::META_LAST_MLS_UPDATE, true );
            $status     = ( $prev_value !== '' && $prev_value !== $new_value ) ? 'updated' : 'synced';

            $this->stamp( $post_id, array(
                self::META_LAST_SYNCED_AT   => $this->now(),
                self::META_LAST_CHECKED_AT  => $this->now(),
                self::META_LAST_SEEN_AT     => $this->now(),
                self::META_LAST_STATUS      => $status,
                self::META_LAST_NOTE        => 'Estatik wrote the MLS update date field.',
                self::META_LAST_MLS_UPDATE  => $new_value,
                self::META_LAST_POST_STATUS => get_post_status( $post_id ),
            ) );
            return;
        }

        if ( in_array( $meta_key, array(
            'es_property_property_mls_id',
            'es_property_profile_id',
            'es_property_mls_resource',
            'es_property_mls_class',
        ), true ) ) {
            $this->stamp( $post_id, array(
                self::META_LAST_CHECKED_AT  => $this->now(),
                self::META_LAST_STATUS      => 'tracked',
                self::META_LAST_NOTE        => 'MLS identity meta was written by Estatik.',
                self::META_LAST_POST_STATUS => get_post_status( $post_id ),
            ) );
        }
    }

    public function handle_save_post( $post_id, $post, $update ) {
        unset( $update );

        if ( wp_is_post_revision( $post_id ) ) {
            return;
        }

        if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
            return;
        }

        if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
            return;
        }

        if ( ! $this->is_mls_managed_property( $post_id ) ) {
            return;
        }

        $this->debug_log( 'save_post fallback', array( 'post_id' => $post_id ) );
        $this->schedule_missing_image_audit( $post_id );

        if ( ! get_post_meta( $post_id, self::META_LAST_CHECKED_AT, true ) ) {
            $this->stamp( $post_id, array(
                self::META_LAST_CHECKED_AT  => $this->now(),
                self::META_LAST_STATUS      => 'tracked',
                self::META_LAST_NOTE        => 'Fallback stamp applied on property save for MLS-managed listing.',
                self::META_LAST_POST_STATUS => get_post_status( $post_id ),
            ) );
        }
    }

    private function is_watched_meta_key( $meta_key ) {
        if ( preg_match( '/^es_mls_actualizer_\d+_timestamp_id$/', $meta_key ) ) {
            return true;
        }

        return in_array( $meta_key, array(
            'es_property_property_mls_id',
            'es_property_profile_id',
            'es_property_mls_resource',
            'es_property_mls_class',
            'es_property_mls_update_date',
            'es_property_photo_timestamp',
        ), true );
    }

    private function is_mls_managed_property( $post_id ) {
        $keys = array(
            'es_property_property_mls_id',
            'es_property_profile_id',
            'es_property_mls_resource',
            'es_property_mls_class',
        );

        foreach ( $keys as $key ) {
            $value = get_post_meta( $post_id, $key, true );
            if ( $value !== '' && $value !== null ) {
                return true;
            }
        }

        return false;
    }

    private function is_property_post( $post_id ) {
        return $post_id && self::POST_TYPE === get_post_type( $post_id );
    }


    public function maybe_start_estatik_ajax_response_logger() {
        if ( ! $this->is_debug_enabled() || ! wp_doing_ajax() ) {
            return;
        }

        $action = '';
        if ( isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ) {
            $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
        }

        if ( '' === $action || 0 !== strpos( $action, 'es_' ) ) {
            return;
        }

        $this->debug_log( 'Estatik AJAX request detected', array(
            'action'         => $action,
            'request_uri'    => isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
            'post_keys'      => array_keys( $_POST ),
            'get_keys'       => array_keys( $_GET ),
            'mls_candidates' => $this->extract_request_mls_candidates(),
        ) );

        ob_start( array( $this, 'capture_estatik_ajax_response_buffer' ) );
    }

    public function capture_estatik_ajax_response_buffer( $buffer ) {
        if ( ! $this->is_debug_enabled() || ! is_string( $buffer ) || '' === trim( $buffer ) ) {
            return $buffer;
        }

        $action = '';
        if ( isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ) {
            $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
        }

        $decoded = json_decode( $buffer, true );
        if ( is_array( $decoded ) ) {
            $this->debug_log( 'Estatik AJAX JSON response captured', array(
                'action'         => $action,
                'progress'       => isset( $decoded['progress'] ) ? $decoded['progress'] : null,
                'imported'       => isset( $decoded['imported'] ) ? $decoded['imported'] : null,
                'entity'         => isset( $decoded['entity'] ) ? $decoded['entity'] : null,
                'resource'       => isset( $decoded['resource'] ) ? $decoded['resource'] : null,
                'messages'       => $this->summarize_estatik_messages( isset( $decoded['msgContainer'] ) ? $decoded['msgContainer'] : array() ),
                'mls_candidates' => $this->extract_request_mls_candidates(),
            ) );
        } elseif ( false !== stripos( $buffer, 'Forbidden' ) || false !== stripos( $buffer, 'error' ) ) {
            $this->debug_log( 'Estatik AJAX non-JSON response contains error text', array(
                'action'         => $action,
                'body_excerpt'   => substr( wp_strip_all_tags( $buffer ), 0, 3000 ),
                'mls_candidates' => $this->extract_request_mls_candidates(),
            ) );
        }

        return $buffer;
    }

    private function summarize_estatik_messages( $messages ) {
        $summary = array();
        if ( ! is_array( $messages ) ) {
            return $summary;
        }

        foreach ( $messages as $message ) {
            if ( ! is_array( $message ) ) {
                continue;
            }
            $msg = isset( $message['msg'] ) ? wp_strip_all_tags( (string) $message['msg'] ) : '';
            $summary[] = array(
                'type' => isset( $message['type'] ) ? sanitize_key( $message['type'] ) : '',
                'msg'  => substr( $msg, 0, 1000 ),
            );
        }

        return $summary;
    }

    private function extract_request_mls_candidates() {
        $candidates = array();
        $sources = array( $_GET, $_POST, $_REQUEST );

        foreach ( $sources as $source ) {
            $flat = $this->flatten_array_for_search( $source );
            foreach ( $flat as $key => $value ) {
                if ( ! is_scalar( $value ) ) {
                    continue;
                }
                $value = (string) $value;
                if ( preg_match_all( '/\b\d{6,12}\b/', $value, $matches ) ) {
                    foreach ( $matches[0] as $candidate ) {
                        $candidates[] = $candidate;
                    }
                }
                if ( false !== stripos( (string) $key, 'ListingId' ) || false !== stripos( (string) $key, 'mls' ) ) {
                    $candidates[] = $value;
                }
            }
        }

        $candidates = array_values( array_unique( array_filter( $candidates ) ) );
        return array_slice( $candidates, 0, 20 );
    }

    private function flatten_array_for_search( $array, $prefix = '' ) {
        $result = array();
        if ( ! is_array( $array ) ) {
            return $result;
        }

        foreach ( $array as $key => $value ) {
            $new_key = '' === $prefix ? (string) $key : $prefix . '.' . (string) $key;
            if ( is_array( $value ) ) {
                $result = array_merge( $result, $this->flatten_array_for_search( $value, $new_key ) );
            } else {
                $result[ $new_key ] = $value;
            }
        }

        return $result;
    }

    private function schedule_missing_image_audit( $post_id ) {
        $post_id = absint( $post_id );
        if ( ! $post_id || ! $this->is_property_post( $post_id ) ) {
            return;
        }

        if ( ! wp_next_scheduled( 'estatik_syncpro_audit_property_images', array( $post_id ) ) ) {
            wp_schedule_single_event( time() + 90, 'estatik_syncpro_audit_property_images', array( $post_id ) );
        }
    }

    public function audit_property_images( $post_id ) {
        $post_id = absint( $post_id );
        if ( ! $this->is_property_post( $post_id ) || ! $this->is_mls_managed_property( $post_id ) ) {
            return;
        }

        $mls_id           = (string) get_post_meta( $post_id, 'es_property_property_mls_id', true );
        $photo_timestamp  = (string) get_post_meta( $post_id, 'es_property_photo_timestamp', true );
        $attachment_count = $this->count_property_attachments( $post_id );

        $status = 'ok';
        $detail = 'Property image audit passed.';

        if ( '' !== $photo_timestamp && 0 === $attachment_count ) {
            $status = 'missing_images';
            $detail = 'Property has MLS photo timestamp but zero attached images after import/update.';
        } elseif ( '' === $photo_timestamp && 0 === $attachment_count ) {
            $status = 'no_photo_timestamp_no_images';
            $detail = 'Property has no photo timestamp and zero attached images.';
        }

        update_post_meta( $post_id, self::META_IMAGE_AUDIT_STATUS, $status );
        update_post_meta( $post_id, self::META_IMAGE_AUDIT_AT, $this->now() );
        update_post_meta( $post_id, self::META_IMAGE_AUDIT_DETAIL, $detail );

        $this->debug_log( 'property image audit completed', array(
            'post_id'          => $post_id,
            'mls_id'           => $mls_id,
            'photo_timestamp'  => $photo_timestamp,
            'attachment_count' => $attachment_count,
            'status'           => $status,
            'detail'           => $detail,
        ) );
    }

    private function count_property_attachments( $post_id ) {
        global $wpdb;
        return (int) $wpdb->get_var( $wpdb->prepare(
            "SELECT COUNT(1) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_parent = %d",
            absint( $post_id )
        ) );
    }

    public function add_estatik_image_import_headers( $args, $url ) {
        if ( ! is_string( $url ) || '' === $url ) {
            return $args;
        }

        if ( ! $this->is_estatik_import_http_context() ) {
            return $args;
        }

        if ( ! $this->is_same_site_uploads_url( $url ) ) {
            return $args;
        }

        if ( ! isset( $args['headers'] ) || ! is_array( $args['headers'] ) ) {
            $args['headers'] = array();
        }

        if ( empty( $args['headers']['User-Agent'] ) ) {
            $args['headers']['User-Agent'] = 'Mozilla/5.0 (compatible; WordPress/Estatik Image Import)';
        }

        if ( empty( $args['headers']['Referer'] ) ) {
            $args['headers']['Referer'] = home_url( '/' );
        }

        $this->debug_log( 'added headers for Estatik same-site upload fetch', array(
            'url' => esc_url_raw( $url ),
        ) );

        return $args;
    }

    private function is_estatik_import_http_context() {
        if ( defined( 'DOING_CRON' ) && DOING_CRON ) {
            return true;
        }

        if ( defined( 'WP_CLI' ) && WP_CLI ) {
            return true;
        }

        $action = '';
        if ( isset( $_REQUEST['action'] ) && is_scalar( $_REQUEST['action'] ) ) {
            $action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
        }

        if ( $action && 0 === strpos( $action, 'es_' ) ) {
            return true;
        }

        $referer = '';
        if ( isset( $_SERVER['HTTP_REFERER'] ) && is_scalar( $_SERVER['HTTP_REFERER'] ) ) {
            $referer = (string) wp_unslash( $_SERVER['HTTP_REFERER'] );
        }

        return false !== strpos( $referer, 'page=es_mls' );
    }

    private function is_same_site_uploads_url( $url, $require_image_extension = false ) {
        $uploads = wp_get_upload_dir();
        if ( empty( $uploads['baseurl'] ) ) {
            return false;
        }

        $target_parts = wp_parse_url( $url );
        $upload_parts = wp_parse_url( $uploads['baseurl'] );

        if ( empty( $target_parts['host'] ) || empty( $upload_parts['host'] ) ) {
            return false;
        }

        if ( strtolower( $target_parts['host'] ) !== strtolower( $upload_parts['host'] ) ) {
            return false;
        }

        $target_path = isset( $target_parts['path'] ) ? $target_parts['path'] : '';
        $upload_path = isset( $upload_parts['path'] ) ? rtrim( $upload_parts['path'], '/' ) . '/' : '';

        if ( '' === $target_path || '' === $upload_path || 0 !== strpos( $target_path, $upload_path ) ) {
            return false;
        }

        if ( ! $require_image_extension ) {
            return true;
        }

        $extension = strtolower( pathinfo( $target_path, PATHINFO_EXTENSION ) );
        return in_array( $extension, array( 'jpg', 'jpeg', 'png', 'gif', 'webp' ), true );
    }

    public function inspect_estatik_media_data( $media_data, $args, $api ) {
        unset( $api );

        if ( ! is_array( $media_data ) ) {
            return $media_data;
        }

        $data_type    = isset( $media_data['data_type'] ) ? (string) $media_data['data_type'] : '';
        $content_type = isset( $media_data['content_type'] ) ? (string) $media_data['content_type'] : '';
        $identifier   = isset( $media_data['identifier'] ) ? (string) $media_data['identifier'] : '';
        $context      = isset( $media_data['context'] ) ? (string) $media_data['context'] : '';
        $data         = isset( $media_data['data'] ) && is_scalar( $media_data['data'] ) ? (string) $media_data['data'] : '';
        $sniffed      = '';

        if ( 'base64' === $data_type && ( '' === $content_type || ! $this->looks_like_image_mime( $content_type ) ) ) {
            $sniffed = $this->sniff_binary_image_mime( $data );
            if ( '' !== $sniffed ) {
                $media_data['content_type'] = $sniffed;
                $content_type = $sniffed;
            }
        }

        $contains_forbidden = is_string( $data ) && false !== stripos( substr( $data, 0, 500 ), 'Forbidden' );

        if ( $this->is_debug_enabled() && $this->is_estatik_import_http_context() ) {
            $this->debug_log( 'Estatik media data inspected', array(
                'identifier'         => $identifier,
                'context'            => $context,
                'data_type'          => $data_type,
                'content_type'       => $content_type,
                'sniffed_mime'       => $sniffed,
                'contains_forbidden' => $contains_forbidden,
                'is_url'             => filter_var( $data, FILTER_VALIDATE_URL ) ? true : false,
                'data_preview'       => $this->preview_media_data( $data, $data_type ),
                'mls_candidates'     => $this->extract_request_mls_candidates(),
                'args_value'         => isset( $args['value'] ) && is_scalar( $args['value'] ) ? (string) $args['value'] : '',
            ) );
        }

        return $media_data;
    }

    public function inspect_estatik_media_collection( $media, $args, $api ) {
        unset( $api );

        if ( $this->is_debug_enabled() && $this->is_estatik_import_http_context() ) {
            $summary = array();
            if ( is_array( $media ) ) {
                foreach ( array_slice( $media, 0, 40 ) as $item ) {
                    if ( is_array( $item ) ) {
                        $data = isset( $item['data'] ) && is_scalar( $item['data'] ) ? (string) $item['data'] : '';
                        $summary[] = array(
                            'identifier'   => isset( $item['identifier'] ) ? (string) $item['identifier'] : '',
                            'data_type'    => isset( $item['data_type'] ) ? (string) $item['data_type'] : '',
                            'content_type' => isset( $item['content_type'] ) ? (string) $item['content_type'] : '',
                            'context'      => isset( $item['context'] ) ? (string) $item['context'] : '',
                            'is_url'       => filter_var( $data, FILTER_VALIDATE_URL ) ? true : false,
                            'data_preview' => $this->preview_media_data( $data, isset( $item['data_type'] ) ? (string) $item['data_type'] : '' ),
                        );
                    }
                }
            }

            $this->debug_log( 'Estatik media collection returned', array(
                'count'          => is_array( $media ) ? count( $media ) : 0,
                'items'          => $summary,
                'mls_candidates' => $this->extract_request_mls_candidates(),
                'args_value'     => isset( $args['value'] ) && is_scalar( $args['value'] ) ? (string) $args['value'] : '',
            ) );
        }

        return $media;
    }

    public function fallback_estatik_image_filetype( $data, $file, $filename, $mimes ) {
        unset( $mimes );

        if ( ! $this->is_estatik_import_http_context() ) {
            return $data;
        }

        if ( ! empty( $data['ext'] ) && ! empty( $data['type'] ) ) {
            return $data;
        }

        $image_info = is_string( $file ) && file_exists( $file ) ? @getimagesize( $file ) : false;
        if ( ! is_array( $image_info ) || empty( $image_info['mime'] ) || ! $this->looks_like_image_mime( $image_info['mime'] ) ) {
            return $data;
        }

        $ext = $this->extension_from_mime( $image_info['mime'] );
        if ( '' === $ext ) {
            return $data;
        }

        $data['ext']  = $ext;
        $data['type'] = $image_info['mime'];

        $lower_filename = strtolower( (string) $filename );
        if ( ! preg_match( '/\.(jpg|jpeg|png|gif|webp)$/', $lower_filename ) ) {
            $data['proper_filename'] = (string) $filename . '.' . $ext;
        }

        $this->debug_log( 'Estatik image filetype fallback applied', array(
            'filename' => (string) $filename,
            'file'     => (string) $file,
            'mime'     => $image_info['mime'],
            'ext'      => $ext,
        ) );

        return $data;
    }

    private function sniff_binary_image_mime( $data ) {
        if ( ! is_string( $data ) || '' === $data ) {
            return '';
        }

        if ( 0 === strncmp( $data, "\xFF\xD8\xFF", 3 ) ) {
            return 'image/jpeg';
        }

        if ( 0 === strncmp( $data, "\x89PNG\r\n\x1A\n", 8 ) ) {
            return 'image/png';
        }

        if ( 0 === strncmp( $data, 'GIF87a', 6 ) || 0 === strncmp( $data, 'GIF89a', 6 ) ) {
            return 'image/gif';
        }

        if ( strlen( $data ) > 12 && 'RIFF' === substr( $data, 0, 4 ) && 'WEBP' === substr( $data, 8, 4 ) ) {
            return 'image/webp';
        }

        return '';
    }

    private function looks_like_image_mime( $mime ) {
        return is_string( $mime ) && 0 === strpos( strtolower( trim( $mime ) ), 'image/' );
    }

    private function extension_from_mime( $mime ) {
        $mime = strtolower( trim( (string) $mime ) );
        $map = array(
            'image/jpeg' => 'jpg',
            'image/jpg'  => 'jpg',
            'image/png'  => 'png',
            'image/gif'  => 'gif',
            'image/webp' => 'webp',
        );
        return isset( $map[ $mime ] ) ? $map[ $mime ] : '';
    }

    private function preview_media_data( $data, $data_type ) {
        if ( ! is_string( $data ) || '' === $data ) {
            return '';
        }

        if ( filter_var( $data, FILTER_VALIDATE_URL ) ) {
            return $this->redact_url( $data );
        }

        $prefix = substr( $data, 0, 80 );
        $printable = preg_replace( '/[^\x20-\x7E]/', '.', $prefix );

        return sprintf(
            '%s data length=%d prefix=%s',
            '' !== $data_type ? $data_type : 'binary',
            strlen( $data ),
            $printable
        );
    }

    public function log_attachment_created( $attachment_id ) {
        if ( ! $this->is_debug_enabled() ) {
            return;
        }

        $parent_id = wp_get_post_parent_id( $attachment_id );
        if ( ! $parent_id || self::POST_TYPE !== get_post_type( $parent_id ) ) {
            return;
        }

        $this->debug_log( 'Attachment created', array(
            'attachment_id' => absint( $attachment_id ),
            'parent_id'     => absint( $parent_id ),
            'mime_type'     => get_post_mime_type( $attachment_id ),
            'file'          => get_attached_file( $attachment_id ),
        ) );
    }

    public function filter_actualizer_candidate_sql( $sql, $schedule ) {
        global $wpdb;

        if ( ! is_string( $sql ) || '' === trim( $sql ) ) {
            return $sql;
        }

        if ( ! is_object( $schedule ) || ! method_exists( $schedule, 'get_meta_key_name' ) ) {
            return $sql;
        }

        $profile_id = isset( $schedule->profile_id ) ? absint( $schedule->profile_id ) : 0;
        $resource   = isset( $schedule->resource ) ? (string) $schedule->resource : '';
        $class      = isset( $schedule->class ) ? (string) $schedule->class : '';
        $limit      = isset( $schedule->limit_deletion ) ? absint( $schedule->limit_deletion ) : 0;
        $timestamp  = isset( $schedule->timestamp_id ) ? (string) $schedule->timestamp_id : '';
        $meta_key   = (string) $schedule->get_meta_key_name();

        if ( ! $profile_id || '' === $resource || '' === $meta_key ) {
            return $sql;
        }

        if ( ! $limit ) {
            $limit = 5;
        }

        $status_case = "CASE sync_status.meta_value
            WHEN 'error' THEN 0
            WHEN 'out_of_sync' THEN 0
            WHEN 'stale' THEN 0
            WHEN 'tracked' THEN 1
            WHEN 'updated' THEN 2
            WHEN 'synced' THEN 3
            WHEN 'checked' THEN 4
            ELSE 5
        END";

        $sql = "SELECT DISTINCT posts.ID
            FROM {$wpdb->posts} posts
            INNER JOIN {$wpdb->postmeta} pm_mls_id
                ON posts.ID = pm_mls_id.post_id
               AND pm_mls_id.meta_key = 'es_property_property_mls_id'
               AND pm_mls_id.meta_value <> ''
            INNER JOIN {$wpdb->postmeta} pm_resource
                ON posts.ID = pm_resource.post_id
               AND pm_resource.meta_key = 'es_property_mls_resource'
               AND pm_resource.meta_value = %s
            INNER JOIN {$wpdb->postmeta} pm_profile
                ON posts.ID = pm_profile.post_id
               AND pm_profile.meta_key = 'es_property_profile_id'
               AND pm_profile.meta_value = %d";

        $prepare_args = array( $resource, $profile_id );

        if ( '' !== $class ) {
            $sql .= "
            INNER JOIN {$wpdb->postmeta} pm_class
                ON posts.ID = pm_class.post_id
               AND pm_class.meta_key = 'es_property_mls_class'
               AND pm_class.meta_value = %s";
            $prepare_args[] = $class;
        }

        $sql .= "
            LEFT JOIN {$wpdb->postmeta} actualizer_marker
                ON posts.ID = actualizer_marker.post_id
               AND actualizer_marker.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} sync_checked
                ON posts.ID = sync_checked.post_id
               AND sync_checked.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} sync_seen
                ON posts.ID = sync_seen.post_id
               AND sync_seen.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} sync_status
                ON posts.ID = sync_status.post_id
               AND sync_status.meta_key = %s
            WHERE posts.post_type = %s
              AND posts.post_status NOT IN ('trash', 'auto-draft')
              AND (
                    actualizer_marker.meta_id IS NULL
                    OR actualizer_marker.meta_value <> %s
              )
            ORDER BY
                CASE WHEN sync_checked.meta_value IS NULL OR sync_checked.meta_value = '' THEN 0 ELSE 1 END ASC,
                {$status_case} ASC,
                CASE WHEN sync_seen.meta_value IS NULL OR sync_seen.meta_value = '' THEN 0 ELSE 1 END ASC,
                CASE WHEN sync_checked.meta_value IS NULL OR sync_checked.meta_value = '' THEN NULL ELSE CAST(sync_checked.meta_value AS DATETIME) END ASC,
                CASE WHEN sync_seen.meta_value IS NULL OR sync_seen.meta_value = '' THEN NULL ELSE CAST(sync_seen.meta_value AS DATETIME) END ASC,
                posts.ID ASC
            LIMIT %d";

        array_push(
            $prepare_args,
            $meta_key,
            self::META_LAST_CHECKED_AT,
            self::META_LAST_SEEN_AT,
            self::META_LAST_STATUS,
            self::POST_TYPE,
            $timestamp,
            $limit
        );

        $prepared_sql = $wpdb->prepare( $sql, $prepare_args );

        $this->debug_log( 'actualizer candidate sql overridden', array(
            'schedule_id' => method_exists( $schedule, 'get_id' ) ? absint( $schedule->get_id() ) : 0,
            'profile_id'  => $profile_id,
            'resource'    => $resource,
            'class'       => $class,
            'limit'       => $limit,
        ) );

        return $prepared_sql;
    }

    private function get_queue_preview_candidates( $post_id, $limit = 5 ) {
        global $wpdb;

        $limit = max( 1, absint( $limit ) );
        $mls_id = (string) get_post_meta( $post_id, 'es_property_property_mls_id', true );
        $profile_id = (int) get_post_meta( $post_id, 'es_property_profile_id', true );
        $resource = (string) get_post_meta( $post_id, 'es_property_mls_resource', true );
        $class = (string) get_post_meta( $post_id, 'es_property_mls_class', true );

        if ( '' === $mls_id || ! $profile_id || '' === $resource ) {
            return array();
        }

        $status_case = "CASE sync_status.meta_value
            WHEN 'error' THEN 0
            WHEN 'out_of_sync' THEN 0
            WHEN 'stale' THEN 0
            WHEN 'tracked' THEN 1
            WHEN 'updated' THEN 2
            WHEN 'synced' THEN 3
            WHEN 'checked' THEN 4
            ELSE 5
        END";

        $sql = "SELECT DISTINCT posts.ID
            FROM {$wpdb->posts} posts
            INNER JOIN {$wpdb->postmeta} pm_mls_id
                ON posts.ID = pm_mls_id.post_id
               AND pm_mls_id.meta_key = 'es_property_property_mls_id'
               AND pm_mls_id.meta_value <> ''
            INNER JOIN {$wpdb->postmeta} pm_resource
                ON posts.ID = pm_resource.post_id
               AND pm_resource.meta_key = 'es_property_mls_resource'
               AND pm_resource.meta_value = %s
            INNER JOIN {$wpdb->postmeta} pm_profile
                ON posts.ID = pm_profile.post_id
               AND pm_profile.meta_key = 'es_property_profile_id'
               AND pm_profile.meta_value = %d
            LEFT JOIN {$wpdb->postmeta} sync_checked
                ON posts.ID = sync_checked.post_id
               AND sync_checked.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} sync_seen
                ON posts.ID = sync_seen.post_id
               AND sync_seen.meta_key = %s
            LEFT JOIN {$wpdb->postmeta} sync_status
                ON posts.ID = sync_status.post_id
               AND sync_status.meta_key = %s
            WHERE posts.post_type = %s
              AND posts.post_status NOT IN ('trash', 'auto-draft')";

        $prepare_args = array(
            $resource,
            $profile_id,
            self::META_LAST_CHECKED_AT,
            self::META_LAST_SEEN_AT,
            self::META_LAST_STATUS,
            self::POST_TYPE,
        );

        if ( '' !== $class ) {
            $sql .= "
              AND EXISTS (
                    SELECT 1
                    FROM {$wpdb->postmeta} pm_class
                    WHERE pm_class.post_id = posts.ID
                      AND pm_class.meta_key = 'es_property_mls_class'
                      AND pm_class.meta_value = %s
              )";
            $prepare_args[] = $class;
        }

        $sql .= "
            ORDER BY
                CASE WHEN sync_checked.meta_value IS NULL OR sync_checked.meta_value = '' THEN 0 ELSE 1 END ASC,
                {$status_case} ASC,
                CASE WHEN sync_seen.meta_value IS NULL OR sync_seen.meta_value = '' THEN 0 ELSE 1 END ASC,
                CASE WHEN sync_checked.meta_value IS NULL OR sync_checked.meta_value = '' THEN NULL ELSE CAST(sync_checked.meta_value AS DATETIME) END ASC,
                CASE WHEN sync_seen.meta_value IS NULL OR sync_seen.meta_value = '' THEN NULL ELSE CAST(sync_seen.meta_value AS DATETIME) END ASC,
                posts.ID ASC
            LIMIT %d";
        $prepare_args[] = $limit;

        return array_map( 'absint', (array) $wpdb->get_col( $wpdb->prepare( $sql, $prepare_args ) ) );
    }

    private function stamp( $post_id, array $meta ) {
        foreach ( $meta as $key => $value ) {
            update_post_meta( $post_id, $key, $value );
        }
    }

    private function now() {
        return current_time( 'mysql' );
    }

    public function log_http_api_debug( $response, $context, $class, $args, $url ) {
        unset( $class );

        if ( ! $this->is_debug_enabled() || ! get_option( self::OPTION_DEBUG_LOG_HTTP, true ) ) {
            return;
        }

        if ( ! is_string( $url ) || ! $this->is_relevant_http_debug_url( $url ) ) {
            return;
        }

        $method = isset( $args['method'] ) ? $args['method'] : 'GET';

        if ( 'response' !== $context ) {
            if ( 'request' === $context ) {
                $this->debug_log( 'HTTP request starting', array(
                    'url'     => $this->redact_url( $url ),
                    'method'  => $method,
                    'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : null,
                    'headers' => isset( $args['headers'] ) ? $this->redact_headers( (array) $args['headers'] ) : array(),
                ) );
            }
            return;
        }

        if ( is_wp_error( $response ) ) {
            $this->debug_log( 'HTTP request WP_Error', array(
                'url'        => $this->redact_url( $url ),
                'method'     => $method,
                'error_code' => $response->get_error_code(),
                'error_msg'  => $response->get_error_message(),
                'error_data' => $response->get_error_data(),
            ) );
            return;
        }

        $this->debug_log( 'HTTP request completed', array(
            'url'            => $this->redact_url( $url ),
            'method'         => $method,
            'status_code'    => wp_remote_retrieve_response_code( $response ),
            'status_message' => wp_remote_retrieve_response_message( $response ),
            'headers'        => $this->redact_headers( (array) wp_remote_retrieve_headers( $response ) ),
            'body_excerpt'   => substr( (string) wp_remote_retrieve_body( $response ), 0, 2000 ),
        ) );
    }

    private function debug_log( $message, array $context = array() ) {
        if ( ! $this->is_debug_enabled() ) {
            return;
        }

        $entry = array(
            'timestamp_utc' => gmdate( 'Y-m-d H:i:s' ),
            'site_url'      => site_url(),
            'message'       => $message,
            'context'       => $context,
        );

        error_log( wp_json_encode( $entry, JSON_UNESCAPED_SLASHES ) . PHP_EOL, 3, $this->get_debug_log_path() );
    }

    private function is_debug_enabled() {
        if ( defined( 'ESTATIK_SYNCPRO_DEBUG' ) && ESTATIK_SYNCPRO_DEBUG ) {
            return true;
        }

        return (bool) get_option( self::OPTION_DEBUG_ENABLED, false );
    }

    private function get_debug_log_path() {
        return trailingslashit( WP_CONTENT_DIR ) . self::DEBUG_LOG_FILE;
    }

    private function is_relevant_http_debug_url( $url ) {
        $lower = strtolower( $url );

        if ( false !== strpos( $lower, 'spark' ) || false !== strpos( $lower, 'fbs' ) || false !== strpos( $lower, 'flexmls' ) ) {
            return true;
        }

        if ( $this->is_same_site_uploads_url( $url ) ) {
            return true;
        }

        return false !== strpos( $lower, 'photo' ) || false !== strpos( $lower, 'image' );
    }

    private function redact_url( $url ) {
        $sensitive = array( 'access_token', 'token', 'bearer', 'apikey', 'api_key', 'key', 'authorization' );
        foreach ( $sensitive as $param ) {
            $url = preg_replace( '/([?&]' . preg_quote( $param, '/' ) . '=)[^&]+/i', '$1REDACTED', $url );
        }
        return esc_url_raw( $url );
    }

    private function redact_headers( array $headers ) {
        foreach ( $headers as $key => $value ) {
            if ( in_array( strtolower( (string) $key ), array( 'authorization', 'cookie', 'x-api-key' ), true ) ) {
                $headers[ $key ] = 'REDACTED';
            }
        }
        return $headers;
    }

    private function preview_value( $value ) {
        if ( is_scalar( $value ) || null === $value ) {
            return (string) $value;
        }

        return wp_json_encode( $value );
    }

    public function capture_actualizer_unpublish( $entity, $schedule_id, $trigger, $condition ) {
        $this->capture_actualizer_action_event( 'unpublish', $entity, $schedule_id, $trigger, $condition );
    }

    public function capture_actualizer_delete( $entity, $schedule_id, $trigger, $condition ) {
        $this->capture_actualizer_action_event( 'delete', $entity, $schedule_id, $trigger, $condition );
    }

    public function capture_actualizer_update( $entity, $schedule_id, $trigger, $condition ) {
        $this->capture_actualizer_action_event( 'update', $entity, $schedule_id, $trigger, $condition );
    }

    private function capture_actualizer_action_event( $action, $entity, $schedule_id, $trigger, $condition ) {
        $post_id = $this->extract_entity_post_id( $entity );

        if ( ! $this->is_property_post( $post_id ) ) {
            return;
        }

        $detail = array_filter( array(
            $trigger ? (string) $trigger : '',
            $condition ? (string) $condition : '',
        ) );

        $meta = array(
            self::META_LAST_ACTION             => sanitize_key( $action ),
            self::META_LAST_ACTION_AT          => $this->now(),
            self::META_LAST_ACTION_SCHEDULE_ID => absint( $schedule_id ),
            self::META_LAST_ACTION_DETAIL      => implode( ' | ', $detail ),
            self::META_LAST_POST_STATUS        => get_post_status( $post_id ),
            self::META_LAST_NOTE               => sprintf( 'Estatik actualizer %s event captured by SyncPro.', sanitize_key( $action ) ),
        );

        if ( 'update' === $action ) {
            $meta[ self::META_LAST_STATUS ] = 'updated';
        } elseif ( 'unpublish' === $action ) {
            $meta[ self::META_LAST_STATUS ] = 'unpublish_match';
        } elseif ( 'delete' === $action ) {
            $meta[ self::META_LAST_STATUS ] = 'delete_match';
        }

        $parsed_condition = $this->parse_actualizer_condition( $condition );
        if ( ! empty( $parsed_condition['field'] ) && 'StandardStatus' === $parsed_condition['field'] ) {
            $meta[ self::META_LAST_REMOTE_STATUS ] = $parsed_condition['value'];
        }

        $this->stamp( $post_id, $meta );

        $this->debug_log( 'actualizer action captured', array(
            'post_id'     => $post_id,
            'action'      => $action,
            'schedule_id' => absint( $schedule_id ),
            'trigger'     => $trigger,
            'condition'   => $condition,
        ) );
    }

    public function capture_post_status_transition( $new_status, $old_status, $post ) {
        if ( ! $post instanceof WP_Post || self::POST_TYPE !== $post->post_type ) {
            return;
        }

        update_post_meta( $post->ID, self::META_LAST_POST_STATUS, $new_status );

        if ( 'publish' !== $new_status || 'publish' === $old_status ) {
            return;
        }

        $last_action = (string) get_post_meta( $post->ID, self::META_LAST_ACTION, true );
        $last_action_at = (string) get_post_meta( $post->ID, self::META_LAST_ACTION_AT, true );

        if ( 'unpublish' !== $last_action || ! $this->normalize_datetime_to_timestamp( $last_action_at ) ) {
            return;
        }

        $warning = sprintf(
            'Property transitioned back to publish after a recorded unpublish action. Previous status: %1$s. Recorded at: %2$s.',
            $old_status,
            $last_action_at
        );

        update_post_meta( $post->ID, self::META_LAST_DIAGNOSTIC_WARNING, $warning );
        update_post_meta( $post->ID, self::META_LAST_NOTE, $warning );
    }

    private function extract_entity_post_id( $entity ) {
        if ( is_object( $entity ) && method_exists( $entity, 'get_id' ) ) {
            return absint( $entity->get_id() );
        }

        return 0;
    }

    private function parse_actualizer_condition( $condition ) {
        $result = array(
            'field' => '',
            'value' => '',
        );

        if ( ! is_scalar( $condition ) ) {
            return $result;
        }

        $condition = trim( (string) $condition );
        if ( '' === $condition ) {
            return $result;
        }

        if ( preg_match( '/^([^\s]+)\s+is\s+(.+)$/', $condition, $matches ) ) {
            $result['field'] = trim( $matches[1] );
            $result['value'] = trim( $matches[2] );
        }

        return $result;
    }

    private function get_matching_actualizer_schedules( $post_id ) {
        if ( ! function_exists( 'es_get_actualizer_schedules' ) || ! function_exists( 'es_mls_get_actualizer' ) ) {
            return array();
        }

        $profile_id = (int) get_post_meta( $post_id, 'es_property_profile_id', true );
        $resource   = (string) get_post_meta( $post_id, 'es_property_mls_resource', true );
        $class      = (string) get_post_meta( $post_id, 'es_property_mls_class', true );

        if ( ! $profile_id || '' === $resource ) {
            return array();
        }

        $schedule_ids = (array) es_get_actualizer_schedules( $profile_id );
        $schedules = array();

        foreach ( $schedule_ids as $schedule_id ) {
            $schedule = es_mls_get_actualizer( $schedule_id );
            if ( ! $schedule || ! is_object( $schedule ) ) {
                continue;
            }

            if ( isset( $schedule->resource ) && (string) $schedule->resource !== $resource ) {
                continue;
            }

            $schedule_class = isset( $schedule->class ) ? (string) $schedule->class : '';
            if ( '' !== $schedule_class && $schedule_class !== $class ) {
                continue;
            }

            $schedules[] = $schedule;
        }

        return $schedules;
    }

    private function format_rule_values( $value ) {
        if ( is_array( $value ) ) {
            $value = array_filter( array_map( 'strval', $value ), 'strlen' );
            return $value ? implode( ', ', $value ) : '—';
        }

        $value = is_scalar( $value ) ? trim( (string) $value ) : '';
        return '' !== $value ? $value : '—';
    }

    private function get_action_state_message( $post_id ) {
        $last_checked = (string) get_post_meta( $post_id, self::META_LAST_CHECKED_AT, true );
        $last_action_at = (string) get_post_meta( $post_id, self::META_LAST_ACTION_AT, true );

        $checked_ts = $this->normalize_datetime_to_timestamp( $last_checked );
        $action_ts  = $this->normalize_datetime_to_timestamp( $last_action_at );

        if ( ! $checked_ts && ! $action_ts ) {
            return 'No check or action recorded yet.';
        }

        if ( $checked_ts && ! $action_ts ) {
            return 'Checked, but no actualizer action has been recorded yet.';
        }

        if ( $checked_ts > $action_ts ) {
            return 'Property has been checked since the last recorded actualizer action.';
        }

        return 'Most recent recorded actualizer action is current.';
    }


    private function run_runtime_actualizer_diagnostics( $post_id, $schedule_id ) {
        $post_id = absint( $post_id );
        $schedule_id = absint( $schedule_id );

        if ( ! $post_id || ! $schedule_id ) {
            return;
        }

        if ( ! function_exists( 'es_mls_get_actualizer' ) || ! function_exists( 'es_get_entity' ) ) {
            return;
        }

        $schedule = es_mls_get_actualizer( $schedule_id );
        if ( ! $schedule || ! is_object( $schedule ) || ! method_exists( $schedule, 'get_mls_entity' ) ) {
            return;
        }

        $entity = es_get_entity( 'property', $post_id );
        if ( ! $entity ) {
            return;
        }

        $item = $schedule->get_mls_entity( $entity );

        if ( $item instanceof Exception ) {
            $message = 'Runtime actualizer diagnostic failed: ' . $item->getMessage();
            $this->stamp( $post_id, array(
                self::META_LAST_RULE_EVAL        => 'error',
                self::META_LAST_RULE_EVAL_AT     => $this->now(),
                self::META_LAST_RULE_EVAL_DETAIL => $message,
                self::META_LAST_DIAGNOSTIC_WARNING => $message,
            ) );
            $this->debug_log( 'runtime diagnostic exception', array( 'post_id' => $post_id, 'schedule_id' => $schedule_id, 'message' => $item->getMessage() ) );
            return;
        }

        if ( ! is_array( $item ) || empty( $item ) ) {
            $message = 'Runtime actualizer diagnostic did not receive a remote MLS row for this property.';
            $this->stamp( $post_id, array(
                self::META_LAST_RULE_EVAL        => 'no_remote_item',
                self::META_LAST_RULE_EVAL_AT     => $this->now(),
                self::META_LAST_RULE_EVAL_DETAIL => $message,
            ) );
            return;
        }

        $remote_status = isset( $item['StandardStatus'] ) && is_scalar( $item['StandardStatus'] ) ? trim( (string) $item['StandardStatus'] ) : '';
        $delete_match = $this->runtime_schedule_rule_matches( $schedule, $item, 'delete' );
        $unpublish_match = $this->runtime_schedule_rule_matches( $schedule, $item, 'unpublish' );

        $detail_parts = array();
        $detail_parts[] = 'schedule #' . $schedule_id;
        $detail_parts[] = '' !== $remote_status ? 'remote StandardStatus=' . $remote_status : 'remote StandardStatus missing';
        $detail_parts[] = 'delete_match=' . ( $delete_match ? 'yes' : 'no' );
        $detail_parts[] = 'unpublish_match=' . ( $unpublish_match ? 'yes' : 'no' );
        $detail = implode( ' | ', $detail_parts );

        $meta = array(
            self::META_LAST_RULE_EVAL        => $unpublish_match ? 'unpublish_match' : ( $delete_match ? 'delete_match' : 'no_match' ),
            self::META_LAST_RULE_EVAL_AT     => $this->now(),
            self::META_LAST_RULE_EVAL_DETAIL => $detail,
        );

        if ( '' !== $remote_status ) {
            $meta[ self::META_LAST_REMOTE_STATUS ] = $remote_status;
        }

        $warning = '';

        if ( $unpublish_match && 'publish' === get_post_status( $post_id ) ) {
            if ( $this->is_runtime_enforcement_enabled() ) {
                $entity->deactivate();
                $meta[ self::META_LAST_ENFORCEMENT ] = 'drafted';
                $meta[ self::META_LAST_ENFORCEMENT_AT ] = $this->now();
                $meta[ self::META_LAST_NOTE ] = 'SyncPro enforcement drafted the property after Estatik checked it and the runtime unpublish rule matched.';
                $warning = 'SyncPro enforcement drafted a still-published property after a matched runtime unpublish evaluation.';
            } else {
                $warning = 'Runtime unpublish rule matched while the property remained published. Enable ESTATIK_SYNCPRO_ENFORCE_ACTUALIZER_STATUS to let SyncPro draft these properties safely after check.';
            }
        } elseif ( $delete_match && 'publish' === get_post_status( $post_id ) ) {
            $warning = 'Runtime delete rule matched while the property is still published. Review Estatik actualizer behavior before enabling any delete-side enforcement.';
        } else {
            $meta[ self::META_LAST_ENFORCEMENT ] = '';
        }

        if ( '' !== $warning ) {
            $meta[ self::META_LAST_DIAGNOSTIC_WARNING ] = $warning;
        } else {
            $meta[ self::META_LAST_DIAGNOSTIC_WARNING ] = '';
        }

        $this->stamp( $post_id, $meta );

        $this->debug_log( 'runtime diagnostic evaluated', array(
            'post_id' => $post_id,
            'schedule_id' => $schedule_id,
            'remote_status' => $remote_status,
            'delete_match' => $delete_match,
            'unpublish_match' => $unpublish_match,
            'post_status' => get_post_status( $post_id ),
            'enforce' => $this->is_runtime_enforcement_enabled(),
        ) );
    }

    private function runtime_schedule_rule_matches( $schedule, array $item, $action ) {
        $field_prop = $action . '_on_field';
        $value_prop = $action . '_on_value';
        $operator_prop = $action . '_operator';

        $field = isset( $schedule->{$field_prop} ) ? trim( (string) $schedule->{$field_prop} ) : '';
        $values = isset( $schedule->{$value_prop} ) ? $schedule->{$value_prop} : array();
        $operator = isset( $schedule->{$operator_prop} ) && $schedule->{$operator_prop} ? (string) $schedule->{$operator_prop} : 'equal';

        if ( '' === $field ) {
            return false;
        }

        if ( ! is_array( $values ) ) {
            $values = '' !== trim( (string) $values ) ? array( (string) $values ) : array();
        }

        $values = array_values( array_filter( array_map( 'strval', $values ), 'strlen' ) );
        $remote = isset( $item[ $field ] ) && is_scalar( $item[ $field ] ) ? trim( (string) $item[ $field ] ) : '';

        $lookup_values = array();
        if ( ! empty( $values ) && function_exists( 'es_mls_get_mls_api' ) && isset( $schedule->profile_id ) ) {
            $api = es_mls_get_mls_api( $schedule->profile_id );
            if ( $api && method_exists( $api, 'get_lookup_value_label' ) && method_exists( $schedule, 'get_fields_data' ) ) {
                $actualizer_data = $schedule->get_fields_data();
                foreach ( $values as $value ) {
                    $lookup = $api->get_lookup_value_label( array_merge( $actualizer_data, array(
                        'field' => $field,
                        'value' => $value,
                    ) ) );
                    if ( is_scalar( $lookup ) && '' !== trim( (string) $lookup ) ) {
                        $lookup_values[] = trim( (string) $lookup );
                    }
                }
            }
        }

        $comparison_values = array_unique( array_merge( array_map( 'trim', $values ), $lookup_values ) );

        if ( 'not_equal' === $operator ) {
            if ( '' === $remote ) {
                return false;
            }
            return ! in_array( $remote, $comparison_values, true );
        }

        if ( empty( $comparison_values ) ) {
            return '' === $remote;
        }

        return '' !== $remote && in_array( $remote, $comparison_values, true );
    }

    private function is_runtime_enforcement_enabled() {
        return defined( 'ESTATIK_SYNCPRO_ENFORCE_ACTUALIZER_STATUS' ) && ESTATIK_SYNCPRO_ENFORCE_ACTUALIZER_STATUS;
    }


    public function register_estatik_default_fields( $fields ) {
        if ( ! is_array( $fields ) ) {
            return $fields;
        }

        if ( ! isset( $fields['esp_last_checked_display'] ) ) {
            $fields['esp_last_checked_display'] = array(
                'label' => __( 'Last checked', 'estatik-sync-pro' ),
                'type' => 'text',
                'formatter' => 'esp_relative_checked',
                'section_machine_name' => 'basic-facts',
                'frontend_tab_machine_name' => 'basic-facts',
                'is_visible' => true,
                'is_pdf_visible' => false,
                'mls_import_support' => false,
                'search_support' => false,
                'attributes' => array(
                    'readonly' => 'readonly',
                    'disabled' => 'disabled',
                ),
                'fb_settings' => array(
                    'disable_type_edit' => true,
                    'disable_name_edit' => true,
                ),
            );
        }

        return $fields;
    }

    public function filter_estatik_field_value( $value, $field, $entity ) {
        if ( 'esp_last_checked_display' !== $field ) {
            return $value;
        }

        if ( ! is_object( $entity ) || ! method_exists( $entity, 'get_id' ) ) {
            return '';
        }

        return $this->get_last_checked_datetime( $entity->get_id() );
    }

    public function filter_estatik_save_field_value( $value, $field ) {
        if ( 'esp_last_checked_display' === $field ) {
            return null;
        }

        return $value;
    }

    public function filter_estatik_format_value( $formatted_value, $value, $format, $args ) {
        unset( $args );

        if ( 'esp_relative_checked' !== $format ) {
            return $formatted_value;
        }

        return $this->render_checked_relative_markup( $value );
    }

    private function format_checked_relative( $value ) {
        $timestamp = $this->normalize_datetime_to_timestamp( $value );

        if ( ! $timestamp ) {
            return '';
        }

        $diff = max( 0, current_time( 'timestamp' ) - $timestamp );

        if ( $diff < MINUTE_IN_SECONDS ) {
            $diff = MINUTE_IN_SECONDS;
        }

        if ( $diff < HOUR_IN_SECONDS ) {
            $count = (int) floor( $diff / MINUTE_IN_SECONDS );
            return sprintf(
                /* translators: %s: number of minutes */
                _n( 'Checked %s minute ago', 'Checked %s minutes ago', $count, 'estatik-sync-pro' ),
                number_format_i18n( $count )
            );
        }

        if ( $diff < DAY_IN_SECONDS ) {
            $count = (int) floor( $diff / HOUR_IN_SECONDS );
            $unit  = 1 === $count ? __( 'hr', 'estatik-sync-pro' ) : __( 'hrs', 'estatik-sync-pro' );
            return sprintf( __( 'Checked %1$s %2$s ago', 'estatik-sync-pro' ), number_format_i18n( $count ), $unit );
        }

        if ( $diff < WEEK_IN_SECONDS ) {
            $count = (int) floor( $diff / DAY_IN_SECONDS );
            return sprintf(
                /* translators: %s: number of days */
                _n( 'Checked %s day ago', 'Checked %s days ago', $count, 'estatik-sync-pro' ),
                number_format_i18n( $count )
            );
        }

        if ( $diff < MONTH_IN_SECONDS ) {
            $count = (int) floor( $diff / WEEK_IN_SECONDS );
            return sprintf(
                /* translators: %s: number of weeks */
                _n( 'Checked %s week ago', 'Checked %s weeks ago', $count, 'estatik-sync-pro' ),
                number_format_i18n( $count )
            );
        }

        if ( $diff < YEAR_IN_SECONDS ) {
            $count = (int) floor( $diff / MONTH_IN_SECONDS );
            return sprintf(
                /* translators: %s: number of months */
                _n( 'Checked %s month ago', 'Checked %s months ago', $count, 'estatik-sync-pro' ),
                number_format_i18n( $count )
            );
        }

        $count = (int) floor( $diff / YEAR_IN_SECONDS );
        return sprintf(
            /* translators: %s: number of years */
            _n( 'Checked %s year ago', 'Checked %s years ago', $count, 'estatik-sync-pro' ),
            number_format_i18n( $count )
        );
    }

    private function get_last_checked_datetime( $post_id ) {
        $post_id = absint( $post_id );
        if ( ! $post_id ) {
            return '';
        }

        return (string) get_post_meta( $post_id, self::META_LAST_CHECKED_AT, true );
    }

    private function render_checked_relative_markup( $value ) {
        $text = $this->format_checked_relative( $value );
        if ( '' === $text ) {
            return '';
        }

        $timestamp = $this->normalize_datetime_to_timestamp( $value );
        if ( ! $timestamp ) {
            return esc_html( $text );
        }

        return sprintf(
            '<span class="esp-last-checked-live" data-esp-unix="%1$s">%2$s</span>',
            esc_attr( (string) $timestamp ),
            esc_html( $text )
        );
    }

    private function normalize_datetime_to_timestamp( $value ) {
        if ( empty( $value ) || ! is_scalar( $value ) ) {
            return 0;
        }

        $string = trim( (string) $value );
        if ( '' === $string ) {
            return 0;
        }

        if ( ctype_digit( $string ) ) {
            return (int) $string;
        }

        $datetime = date_create( $string, wp_timezone() );
        if ( ! $datetime ) {
            return 0;
        }

        return $datetime->getTimestamp();
    }

    public function enqueue_frontend_assets() {
        if ( is_admin() ) {
            return;
        }

        wp_enqueue_script(
            'estatik-sync-pro-frontend',
            plugin_dir_url( dirname( __FILE__ ) ) . 'assets/js/frontend.js',
            array(),
            self::VERSION,
            true
        );
    }

    public function register_member_agent_mls_update_field( $fields, $entity ) {
        if ( 'agent' !== $entity || ! is_array( $fields ) ) {
            return $fields;
        }

        if ( ! isset( $fields['mls_update_date'] ) || ! is_array( $fields['mls_update_date'] ) ) {
            $fields['mls_update_date'] = array(
                'label' => __( 'MLS Update date', 'estatik-sync-pro' ),
            );
        }

        $fields['mls_update_date']['mls_import_support'] = true;

        if ( empty( $fields['mls_update_date']['description'] ) ) {
            $fields['mls_update_date']['description'] = __( 'Use this for Member/Agent automatic imports when your MLS exposes ModificationTimestamp.', 'estatik-sync-pro' );
        }

        return $fields;
    }

    public function enhance_member_agent_field_config( $field_config, $data ) {
        if ( ! is_array( $field_config ) || ! is_array( $data ) ) {
            return $field_config;
        }

        $resource = isset( $data['resource'] ) ? (string) $data['resource'] : '';
        $entity   = isset( $data['entity'] ) ? (string) $data['entity'] : '';
        $system   = isset( $data['system_name'] ) ? (string) $data['system_name'] : '';

        if ( 'Member' !== $resource || 'agent' !== $entity || 'ModificationTimestamp' !== $system ) {
            return $field_config;
        }

        if ( isset( $field_config['fields'] ) && is_array( $field_config['fields'] ) ) {
            if ( ! isset( $field_config['fields']['mls_update_date'] ) || ! is_array( $field_config['fields']['mls_update_date'] ) ) {
                $field_config['fields']['mls_update_date'] = array(
                    'label' => __( 'MLS Update date', 'estatik-sync-pro' ),
                    'mls_import_support' => true,
                );
            }

            if ( empty( $field_config['fields']['mls_update_date']['mls_import_support'] ) ) {
                $field_config['fields']['mls_update_date']['mls_import_support'] = true;
            }

            $field_config['fields_pluck'] = wp_list_pluck( $field_config['fields'], 'label' );
        }

        return $field_config;
    }

    public function register_admin_columns( $columns ) {
        $columns['esp_last_synced'] = 'MLS Last Synced';
        $columns['esp_last_checked'] = 'MLS Last Checked';
        $columns['esp_last_seen'] = 'MLS Last Seen';
        $columns['esp_sync_status'] = 'MLS Sync Status';
        return $columns;
    }


    public function register_sortable_columns( $columns ) {
        $columns['esp_last_synced'] = 'esp_last_synced';
        $columns['esp_last_checked'] = 'esp_last_checked';
        $columns['esp_last_seen'] = 'esp_last_seen';
        $columns['esp_sync_status'] = 'esp_sync_status';
        return $columns;
    }


    public function map_sort_request_vars( $vars ) {
        if ( ! is_admin() || ! is_array( $vars ) ) {
            return $vars;
        }

        $post_type = isset( $vars['post_type'] ) ? $vars['post_type'] : '';
        if ( is_array( $post_type ) ) {
            if ( ! in_array( self::POST_TYPE, $post_type, true ) ) {
                return $vars;
            }
        } elseif ( self::POST_TYPE !== $post_type ) {
            return $vars;
        }

        $map = array(
            'esp_last_synced'  => self::META_LAST_SYNCED_AT,
            'esp_last_checked' => self::META_LAST_CHECKED_AT,
            'esp_last_seen'    => self::META_LAST_SEEN_AT,
            'esp_sync_status'  => self::META_LAST_STATUS,
        );

        if ( empty( $vars['orderby'] ) || ! is_string( $vars['orderby'] ) ) {
            return $vars;
        }

        if ( isset( $map[ $vars['orderby'] ] ) ) {
            $vars['orderby'] = $map[ $vars['orderby'] ];
        }

        return $vars;
    }



    public function adjust_estatik_admin_sort_clause( $query ) {
        global $pagenow;

        if ( ! $query instanceof WP_Query || ! is_admin() || ! $query->is_main_query() ) {
            return;
        }

        if ( 'edit.php' !== $pagenow ) {
            return;
        }

        $post_type = $query->get( 'post_type' );
        if ( is_array( $post_type ) ) {
            if ( ! in_array( self::POST_TYPE, $post_type, true ) ) {
                return;
            }
        } elseif ( self::POST_TYPE !== $post_type ) {
            return;
        }

        $requested_orderby = isset( $_GET['orderby'] ) && is_scalar( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
        if ( '' === $requested_orderby ) {
            return;
        }

        $requested_order = isset( $_GET['order'] ) && is_scalar( $_GET['order'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_GET['order'] ) ) ) : '';
        $requested_order = 'ASC' === $requested_order ? 'ASC' : 'DESC';

        $map = array(
            'esp_last_synced'  => array( 'meta_key' => self::META_LAST_SYNCED_AT, 'type' => 'DATETIME' ),
            'esp_last_checked' => array( 'meta_key' => self::META_LAST_CHECKED_AT, 'type' => 'DATETIME' ),
            'esp_last_seen'    => array( 'meta_key' => self::META_LAST_SEEN_AT, 'type' => 'DATETIME' ),
            'esp_sync_status'  => array( 'meta_key' => self::META_LAST_STATUS, 'type' => 'CHAR' ),
        );

        if ( empty( $map[ $requested_orderby ] ) ) {
            return;
        }

        $config = $map[ $requested_orderby ];
        $query->set( 'esp_sort_requested', $requested_orderby );
        $query->set( 'esp_sort_meta_key', $config['meta_key'] );
        $query->set( 'esp_sort_type', $config['type'] );
        $query->set( 'esp_sort_order', $requested_order );
    }

    public function apply_admin_sort_sql( $clauses, $query ) {
        global $wpdb, $pagenow;

        if ( ! $query instanceof WP_Query || ! is_admin() || ! $query->is_main_query() ) {
            return $clauses;
        }

        if ( 'edit.php' !== $pagenow ) {
            return $clauses;
        }

        $post_type = $query->get( 'post_type' );
        if ( is_array( $post_type ) ) {
            if ( ! in_array( self::POST_TYPE, $post_type, true ) ) {
                return $clauses;
            }
        } elseif ( self::POST_TYPE !== $post_type ) {
            return $clauses;
        }

        $meta_key = $query->get( 'esp_sort_meta_key' );
        $type     = $query->get( 'esp_sort_type' );
        $order    = $query->get( 'esp_sort_order' );

        if ( ! is_string( $meta_key ) || '' === $meta_key ) {
            return $clauses;
        }

        $order = 'ASC' === strtoupper( (string) $order ) ? 'ASC' : 'DESC';
        $type  = 'CHAR' === strtoupper( (string) $type ) ? 'CHAR' : 'DATETIME';

        $alias = 'esp_sort_pm';
        $join  = " LEFT JOIN {$wpdb->postmeta} {$alias} ON ({$wpdb->posts}.ID = {$alias}.post_id AND {$alias}.meta_key = '" . esc_sql( $meta_key ) . "')";

        if ( false === strpos( $clauses['join'], $alias ) ) {
            $clauses['join'] .= $join;
        }

        if ( 'DATETIME' === $type ) {
            $sort_expr = "CAST({$alias}.meta_value AS DATETIME)";
        } else {
            $sort_expr = "{$alias}.meta_value";
        }

        $empty_bucket = "CASE WHEN {$alias}.meta_value IS NULL OR {$alias}.meta_value = '' THEN 1 ELSE 0 END";
        $secondary    = "{$wpdb->posts}.post_date DESC, {$wpdb->posts}.ID DESC";
        $clauses['orderby'] = "{$empty_bucket} ASC, {$sort_expr} {$order}, {$secondary}";

        return $clauses;
    }

    public function register_estatik_meta_order_keys( $keys ) {
        if ( ! is_array( $keys ) ) {
            $keys = array();
        }

        $keys[] = self::META_LAST_SYNCED_AT;
        $keys[] = self::META_LAST_CHECKED_AT;
        $keys[] = self::META_LAST_SEEN_AT;
        $keys[] = self::META_LAST_STATUS;

        return array_values( array_unique( $keys ) );
    }

    public function render_admin_column( $column, $post_id ) {
        switch ( $column ) {
            case 'esp_last_synced':
                echo esc_html( $this->format_meta_datetime( $post_id, self::META_LAST_SYNCED_AT ) );
                break;
            case 'esp_last_checked':
                echo esc_html( $this->format_meta_datetime( $post_id, self::META_LAST_CHECKED_AT ) );
                break;
            case 'esp_last_seen':
                echo esc_html( $this->format_meta_datetime( $post_id, self::META_LAST_SEEN_AT ) );
                break;
            case 'esp_sync_status':
                echo esc_html( (string) get_post_meta( $post_id, self::META_LAST_STATUS, true ) );
                break;
        }
    }

    public function register_meta_box() {
        add_meta_box(
            'esp-mls-sync-audit',
            'MLS Sync Audit',
            array( $this, 'render_meta_box' ),
            self::POST_TYPE,
            'side',
            'default'
        );
    }

    public function render_meta_box( $post ) {
        $post_status = get_post_status( $post->ID );
        $rows = array(
            'WP Post Status' => $post_status,
            'Last Synced' => get_post_meta( $post->ID, self::META_LAST_SYNCED_AT, true ),
            'Last Checked' => get_post_meta( $post->ID, self::META_LAST_CHECKED_AT, true ),
            'Last Seen' => get_post_meta( $post->ID, self::META_LAST_SEEN_AT, true ),
            'Last Checked Schedule' => get_post_meta( $post->ID, self::META_LAST_CHECKED_SCHEDULE_ID, true ),
            'Sync Status' => get_post_meta( $post->ID, self::META_LAST_STATUS, true ),
            'Sync Note' => get_post_meta( $post->ID, self::META_LAST_NOTE, true ),
            'MLS ID' => get_post_meta( $post->ID, 'es_property_property_mls_id', true ),
            'MLS Update Date' => get_post_meta( $post->ID, 'es_property_mls_update_date', true ),
        );

        echo '<table class="widefat striped">';
        foreach ( $rows as $label => $value ) {
            echo '<tr>';
            echo '<td><strong>' . esc_html( $label ) . '</strong></td>';
            echo '<td>' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
            echo '</tr>';
        }
        echo '</table>';

        $diagnostic_rows = array(
            'Action State' => $this->get_action_state_message( $post->ID ),
            'Last Actualizer Action' => get_post_meta( $post->ID, self::META_LAST_ACTION, true ),
            'Last Action At' => get_post_meta( $post->ID, self::META_LAST_ACTION_AT, true ),
            'Last Action Schedule' => get_post_meta( $post->ID, self::META_LAST_ACTION_SCHEDULE_ID, true ),
            'Last Action Detail' => get_post_meta( $post->ID, self::META_LAST_ACTION_DETAIL, true ),
            'Last Remote StandardStatus' => get_post_meta( $post->ID, self::META_LAST_REMOTE_STATUS, true ),
            'Last Rule Eval' => get_post_meta( $post->ID, self::META_LAST_RULE_EVAL, true ),
            'Last Rule Eval At' => get_post_meta( $post->ID, self::META_LAST_RULE_EVAL_AT, true ),
            'Last Rule Eval Detail' => get_post_meta( $post->ID, self::META_LAST_RULE_EVAL_DETAIL, true ),
            'Last Enforcement' => get_post_meta( $post->ID, self::META_LAST_ENFORCEMENT, true ),
            'Last Enforcement At' => get_post_meta( $post->ID, self::META_LAST_ENFORCEMENT_AT, true ),
            'Diagnostic Warning' => get_post_meta( $post->ID, self::META_LAST_DIAGNOSTIC_WARNING, true ),
        );

        echo '<p><strong>' . esc_html__( 'Actualizer Diagnostics', 'estatik-sync-pro' ) . '</strong></p>';
        echo '<table class="widefat striped">';
        foreach ( $diagnostic_rows as $label => $value ) {
            echo '<tr>';
            echo '<td><strong>' . esc_html( $label ) . '</strong></td>';
            echo '<td>' . esc_html( is_scalar( $value ) ? (string) $value : '' ) . '</td>';
            echo '</tr>';
        }
        echo '</table>';

        $matching_schedules = $this->get_matching_actualizer_schedules( $post->ID );
        echo '<p><strong>' . esc_html__( 'Matching Actualizer Schedules', 'estatik-sync-pro' ) . '</strong></p>';
        if ( ! empty( $matching_schedules ) ) {
            echo '<table class="widefat striped">';
            echo '<thead><tr><th>ID</th><th>Schedule</th><th>Delete Rule</th><th>Unpublish Rule</th></tr></thead><tbody>';
            foreach ( $matching_schedules as $schedule ) {
                $schedule_id = method_exists( $schedule, 'get_id' ) ? absint( $schedule->get_id() ) : 0;
                $schedule_name = isset( $schedule->schedule ) ? (string) $schedule->schedule : '';
                $delete_rule = $this->format_rule_values( isset( $schedule->delete_on_field ) ? $schedule->delete_on_field : '' );
                if ( '—' !== $delete_rule ) {
                    $delete_rule .= ' (' . $this->format_rule_values( isset( $schedule->delete_operator ) ? $schedule->delete_operator : '' ) . '): ' . $this->format_rule_values( isset( $schedule->delete_on_value ) ? $schedule->delete_on_value : '' );
                }
                $unpublish_rule = $this->format_rule_values( isset( $schedule->unpublish_on_field ) ? $schedule->unpublish_on_field : '' );
                if ( '—' !== $unpublish_rule ) {
                    $unpublish_rule .= ' (' . $this->format_rule_values( isset( $schedule->unpublish_operator ) ? $schedule->unpublish_operator : '' ) . '): ' . $this->format_rule_values( isset( $schedule->unpublish_on_value ) ? $schedule->unpublish_on_value : '' );
                }
                echo '<tr>';
                echo '<td>' . esc_html( (string) $schedule_id ) . '</td>';
                echo '<td>' . esc_html( $schedule_name ) . '</td>';
                echo '<td>' . esc_html( $delete_rule ) . '</td>';
                echo '<td>' . esc_html( $unpublish_rule ) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p>' . esc_html__( 'No matching Estatik actualizer schedules were found for this property profile/resource/class.', 'estatik-sync-pro' ) . '</p>';
        }

        $queue_preview = $this->get_queue_preview_candidates( $post->ID, 5 );
        if ( ! empty( $queue_preview ) ) {
            echo '<p><strong>' . esc_html__( 'Reconciliation Queue Preview', 'estatik-sync-pro' ) . '</strong></p>';
            echo '<ol style="margin:0 0 0 18px;">';
            foreach ( $queue_preview as $candidate_id ) {
                $candidate_mls_id = (string) get_post_meta( $candidate_id, 'es_property_property_mls_id', true );
                $candidate_checked = (string) get_post_meta( $candidate_id, self::META_LAST_CHECKED_AT, true );
                $candidate_status = (string) get_post_meta( $candidate_id, self::META_LAST_STATUS, true );
                $label = sprintf( '#%1$d', $candidate_id );
                if ( '' !== $candidate_mls_id ) {
                    $label .= ' · MLS ' . $candidate_mls_id;
                }
                if ( '' !== $candidate_status ) {
                    $label .= ' · ' . $candidate_status;
                }
                if ( '' !== $candidate_checked ) {
                    $label .= ' · ' . $candidate_checked;
                } else {
                    $label .= ' · never checked';
                }
                echo '<li>' . esc_html( $label ) . '</li>';
            }
            echo '</ol>';
        }

        echo '<p style="margin-top:10px;">SyncPro 1.1.6 keeps the reconciliation queue prioritization and diagnostics, now renders the frontend Last checked field from the true MLS last checked timestamp with live relative time updates, and exposes MLS Update date mapping for Member/Agent automatic imports, and adds browser-like headers for Estatik same-site image import fetches.</p>';
        echo '<p style="margin-top:10px;">Enable <code>ESTATIK_SYNCPRO_DEBUG</code> in wp-config.php to write hook activity to the PHP error log.</p>';
        echo '<p style="margin-top:10px;">Enable <code>ESTATIK_SYNCPRO_ENFORCE_ACTUALIZER_STATUS</code> in wp-config.php to let SyncPro draft still-published properties when the runtime unpublish rule matches after a recent actualizer check.</p>';
    }

    private function format_meta_datetime( $post_id, $meta_key ) {
        $value = (string) get_post_meta( $post_id, $meta_key, true );
        return $value ? $value : '';
    }

    public function shortcode_last_checked( $atts = array(), $content = '', $tag = '' ) {
        unset( $atts, $content, $tag );
        return $this->render_checked_relative_markup( $this->get_last_checked_datetime( get_the_ID() ) );
    }

    public function shortcode_last_synced( $atts = array(), $content = '', $tag = '' ) {
        unset( $atts, $content, $tag );
        return esc_html( (string) get_post_meta( get_the_ID(), self::META_LAST_SYNCED_AT, true ) );
    }

    public function shortcode_last_seen( $atts = array(), $content = '', $tag = '' ) {
        unset( $atts, $content, $tag );
        return esc_html( (string) get_post_meta( get_the_ID(), self::META_LAST_SEEN_AT, true ) );
    }
}
