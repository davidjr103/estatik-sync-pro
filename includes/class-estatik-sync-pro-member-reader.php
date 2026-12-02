<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** An export error whose message is safe to show without exposing MLS responses. */
class Estatik_SyncPro_Export_Error extends RuntimeException {
    private $retry_after;

    public function __construct( $message, $code = 0, $retry_after = 0 ) {
        parent::__construct( $message, (int) $code );
        $this->retry_after = max( 0, min( 60, (int) $retry_after ) );
    }

    public function get_retry_after() {
        return $this->retry_after;
    }
}

/**
 * Reads raw Member pages using Estatik's saved connection and authentication.
 * Does not call entity/import APIs, read preview filters, or cache MLS records.
 */
final class Estatik_SyncPro_Member_Reader {
    private $api;
    private $profile;
    private $client;
    private $origin;
    private $host;
    private $port;
    private $member_path;
    private $first_url;

    public function __construct( $api ) {
        if ( ! is_object( $api ) || ! method_exists( $api, 'get_profile' ) ||
            ! method_exists( $api, 'get_http_client' ) || ! method_exists( $api, 'get_authorization_header' ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The Estatik Web API connection is not available.' );
        }

        $this->api = $api;
        try {
            $this->profile = $api->get_profile();
            $base_url = is_object( $this->profile ) && isset( $this->profile->url ) ? $this->profile->url : null;
        } catch ( Throwable $error ) {
            throw new Estatik_SyncPro_Export_Error( 'The saved MLS connection could not be read.' );
        }

        $parts = $this->parse_url( $base_url );
        if ( ! $parts || ! $this->is_https_url( $parts ) ||
            array_key_exists( 'query', $parts ) || array_key_exists( 'fragment', $parts ) ||
            array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The saved MLS URL must be an HTTPS service URL without credentials, a query, or a fragment.' );
        }

        $this->host = strtolower( $parts['host'] );
        $this->port = isset( $parts['port'] ) ? (int) $parts['port'] : 443;
        $this->origin = 'https://' . $this->host . ( 443 === $this->port ? '' : ':' . $this->port );
        $base_path = isset( $parts['path'] ) ? $this->remove_dot_segments( $parts['path'] ) : '';
        $this->member_path = rtrim( $base_path, '/' ) . '/Member';

        $fields = array( 'MemberKey', 'MemberFullName', 'MemberFirstName', 'MemberLastName', 'MemberEmail', 'MemberCity' );
        $limit = 'replication.sparkapi.com' === $this->host ? 500 : 25;
        $this->first_url = $this->origin . $this->member_path . '?$select=' . implode( ',', $fields ) . '&$top=' . $limit . '&$count=true';
    }

    public function initial_url() {
        return $this->first_url;
    }

    /**
     * @return array{rows:array,next_url:string,total:int|null,page_id:string,fallback:bool}
     */
    public function fetch_page( $url = null ) {
        $request_url = $this->validate_page_url( null === $url ? $this->initial_url() : $url );
        $fallback = false;
        $refreshed = false;
        $response = $this->request( $request_url, $refreshed );

        // Some feeds reject optional fields or the larger replication page size.
        // Retry only the first page, without changing the export's record scope.
        if ( 400 === $this->status_code( $response ) && $request_url === $this->initial_url() ) {
            $request_url = $this->origin . $this->member_path . '?$top=25&$count=true';
            $fallback = true;
            $response = $this->request( $request_url, $refreshed );
        }

        $status = $this->status_code( $response );
        if ( 200 !== $status ) {
            throw $this->http_error( $status, $response );
        }

        try {
            $body = json_decode( (string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR );
        } catch ( Throwable $error ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS returned invalid JSON. The export was not completed.', 502 );
        }

        if ( ! ( $body instanceof stdClass ) || property_exists( $body, 'error' ) ||
            ! property_exists( $body, 'value' ) || ! is_array( $body->value ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS did not return a valid Member result. The export was not completed.', 502 );
        }

        $rows = array();
        foreach ( $body->value as $row ) {
            if ( ! ( $row instanceof stdClass ) ) {
                throw new Estatik_SyncPro_Export_Error( 'The MLS returned an invalid Member record. The export was not completed.', 502 );
            }
            $rows[] = $this->json_value_to_array( $row );
        }

        $next_url = '';
        if ( property_exists( $body, '@odata.nextLink' ) && null !== $body->{'@odata.nextLink'} ) {
            $next_url = $this->resolve_next_url( $body->{'@odata.nextLink'}, $request_url );
            if ( $next_url === $request_url ) {
                throw new Estatik_SyncPro_Export_Error( 'The MLS repeated the same page link. The export was stopped to avoid duplicate pages.', 502 );
            }
        }

        return array(
            'rows'     => $rows,
            'next_url' => $next_url,
            'total'    => $this->read_total( $body ),
            'page_id'  => hash( 'sha256', $request_url ),
            'fallback' => $fallback,
        );
    }

    /** Use the native client directly to avoid import/disconnect exception hooks. */
    private function request( $url, &$refreshed ) {
        try {
            if ( ! $this->client ) {
                $this->client = $this->api->get_http_client();
            }
        } catch ( Throwable $error ) {
            throw new Estatik_SyncPro_Export_Error( 'The Estatik HTTP client could not be loaded.' );
        }

        if ( ! is_object( $this->client ) || ! method_exists( $this->client, 'request' ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The Estatik HTTP client is not available.' );
        }

        $headers = $this->authorization_headers( false );
        while ( true ) {
            try {
                $response = $this->client->request( 'GET', $url, array(
                    'headers'         => $headers,
                    'http_errors'     => false,
                    'allow_redirects' => false,
                    'verify'          => true,
                    'connect_timeout' => 8,
                    'timeout'         => 20,
                ) );
            } catch ( Throwable $error ) {
                throw new Estatik_SyncPro_Export_Error( 'The MLS could not be reached. Please retry the export.', 503, 5 );
            }

            if ( 401 === $this->status_code( $response ) && ! $refreshed &&
                ! empty( $this->profile->client_id ) && ! empty( $this->profile->client_secret ) ) {
                $refreshed = true;
                $headers = $this->authorization_headers( true );
                continue;
            }

            return $response;
        }
    }

    private function authorization_headers( $force ) {
        try {
            $headers = $this->api->get_authorization_header( $force );
        } catch ( Throwable $error ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS could not authenticate this connection. Check its Estatik connection settings.', 401 );
        }
        if ( ! is_array( $headers ) || empty( $headers ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS connection did not provide authentication headers.', 401 );
        }
        return $headers;
    }

    private function status_code( $response ) {
        try {
            $status = is_object( $response ) && method_exists( $response, 'getStatusCode' ) ? (int) $response->getStatusCode() : 0;
        } catch ( Throwable $error ) {
            $status = 0;
        }
        if ( $status < 100 || $status > 599 ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS returned an invalid HTTP response.', 502 );
        }
        return $status;
    }

    private function http_error( $status, $response ) {
        $messages = array(
            400 => 'The MLS rejected the Member export request. Check that this connection supports Member exports.',
            401 => 'The MLS rejected this connection\'s authentication. Check its Estatik connection settings.',
            403 => 'This MLS connection does not have permission to read Member records.',
            404 => 'The Member resource is not available at this MLS connection.',
            429 => 'The MLS request limit was reached. The export can be retried shortly.',
        );
        $message = isset( $messages[ $status ] ) ? $messages[ $status ] : 'The MLS request failed (HTTP ' . (int) $status . '). The export was not completed.';
        $retry_after = 0;
        if ( 429 === $status || $status >= 500 ) {
            $retry_after = 5;
            try {
                $header = method_exists( $response, 'getHeaderLine' ) ? trim( $response->getHeaderLine( 'Retry-After' ) ) : '';
                if ( '' !== $header ) {
                    if ( ctype_digit( $header ) ) {
                        $retry_after = (float) $header;
                    } else {
                        $timestamp = strtotime( $header );
                        if ( false !== $timestamp ) {
                            $retry_after = $timestamp - time();
                        }
                    }
                }
            } catch ( Throwable $error ) {
                // An invalid retry header must not expose the response or prevent a safe error.
            }
            $retry_after = max( 1, min( 60, $retry_after ) );
        }
        return new Estatik_SyncPro_Export_Error( $message, $status, $retry_after );
    }

    private function read_total( $body ) {
        if ( ! property_exists( $body, '@odata.count' ) || null === $body->{'@odata.count'} ) {
            return null;
        }
        $total = $body->{'@odata.count'};
        if ( is_int( $total ) && $total >= 0 ) {
            return $total;
        }
        if ( is_string( $total ) && preg_match( '/^(0|[1-9][0-9]*)$/D', $total ) ) {
            $parsed = filter_var( $total, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
            if ( false !== $parsed ) {
                return $parsed;
            }
        }
        throw new Estatik_SyncPro_Export_Error( 'The MLS returned an invalid record count. The export was not completed.', 502 );
    }

    private function json_value_to_array( $value ) {
        if ( is_object( $value ) ) {
            $value = get_object_vars( $value );
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[ $key ] = $this->json_value_to_array( $item );
            }
        }
        return $value;
    }

    private function parse_url( $url ) {
        if ( ! is_string( $url ) || '' === $url || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
            return false;
        }
        try {
            return parse_url( $url );
        } catch ( Throwable $error ) {
            return false;
        }
    }

    private function is_https_url( $parts ) {
        return isset( $parts['scheme'], $parts['host'] ) && 'https' === strtolower( $parts['scheme'] ) &&
            '' !== $parts['host'] && false === strpos( $parts['host'], '%' ) &&
            ( ! isset( $parts['port'] ) || $parts['port'] > 0 );
    }

    private function validate_page_url( $url ) {
        $parts = $this->parse_url( $url );
        if ( ! $parts || ! $this->is_https_url( $parts ) ||
            array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts ) || array_key_exists( 'fragment', $parts ) ||
            strtolower( $parts['host'] ) !== $this->host ||
            ( isset( $parts['port'] ) ? (int) $parts['port'] : 443 ) !== $this->port ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS returned an unsafe or invalid continuation link. The export was stopped.', 502 );
        }

        $path = isset( $parts['path'] ) ? $this->remove_dot_segments( $parts['path'] ) : '';
        if ( $path !== $this->member_path && $path !== $this->member_path . '/' ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS continuation link does not point to the Member resource. The export was stopped.', 502 );
        }

        if ( isset( $parts['query'] ) ) {
            foreach ( preg_split( '/[&;]/', $parts['query'] ) as $parameter ) {
                $pair = explode( '=', $parameter, 2 );
                $name = strtolower( trim( rawurldecode( str_replace( '+', ' ', $pair[0] ) ) ) );
                if ( '$filter' === $name || '$search' === $name ) {
                    throw new Estatik_SyncPro_Export_Error( 'The MLS continuation link added a filter. The export was stopped to avoid omitting Members.', 502 );
                }
            }
        }

        return $this->origin . $path . ( array_key_exists( 'query', $parts ) ? '?' . $parts['query'] : '' );
    }

    private function resolve_next_url( $reference, $request_url ) {
        $parts = $this->parse_url( $reference );
        if ( ! $parts || array_key_exists( 'user', $parts ) || array_key_exists( 'pass', $parts ) || array_key_exists( 'fragment', $parts ) ) {
            throw new Estatik_SyncPro_Export_Error( 'The MLS returned an invalid continuation link. The export was stopped.', 502 );
        }

        if ( isset( $parts['scheme'] ) ) {
            return $this->validate_page_url( $reference );
        }
        if ( isset( $parts['host'] ) ) {
            return $this->validate_page_url( 'https:' . $reference );
        }

        $base = $this->parse_url( $request_url );
        $path = isset( $parts['path'] ) ? $parts['path'] : '';
        if ( '' === $path ) {
            $path = $base['path'];
            $query = array_key_exists( 'query', $parts ) ? $parts['query'] : ( isset( $base['query'] ) ? $base['query'] : null );
        } else {
            if ( '/' !== $path[0] ) {
                $path = substr( $base['path'], 0, strrpos( $base['path'], '/' ) + 1 ) . $path;
            }
            $path = $this->remove_dot_segments( $path );
            $query = array_key_exists( 'query', $parts ) ? $parts['query'] : null;
        }

        return $this->validate_page_url( $this->origin . $path . ( null !== $query ? '?' . $query : '' ) );
    }

    /** RFC 3986 section 5.2.4: resolve relative paths without decoding query tokens. */
    private function remove_dot_segments( $path ) {
        $output = '';
        while ( '' !== $path ) {
            if ( 0 === strpos( $path, '../' ) ) {
                $path = substr( $path, 3 );
            } elseif ( 0 === strpos( $path, './' ) ) {
                $path = substr( $path, 2 );
            } elseif ( 0 === strpos( $path, '/./' ) ) {
                $path = substr( $path, 2 );
            } elseif ( '/.' === $path ) {
                $path = '/';
            } elseif ( 0 === strpos( $path, '/../' ) || '/..' === $path ) {
                $path = '/..' === $path ? '/' : substr( $path, 3 );
                $last_slash = strrpos( $output, '/' );
                $output = false === $last_slash ? '' : substr( $output, 0, $last_slash );
            } elseif ( '.' === $path || '..' === $path ) {
                $path = '';
            } else {
                $next_slash = strpos( $path, '/', '/' === $path[0] ? 1 : 0 );
                if ( false === $next_slash ) {
                    $output .= $path;
                    $path = '';
                } else {
                    $output .= substr( $path, 0, $next_slash );
                    $path = substr( $path, $next_slash );
                }
            }
        }
        return $output;
    }
}
