<?php
/**
 * Standalone regression checks for the Member CSV export.
 *
 * Run: php tests/member-export-test.php
 * Uses only fake MLS responses; no WordPress installation or MLS credentials.
 */

define( 'ABSPATH', __DIR__ . '/' );

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function trailingslashit( $value ) { return rtrim( $value, '/\\' ) . '/'; }
function untrailingslashit( $value ) { return rtrim( $value, '/\\' ); }
function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
function wp_unslash( $value ) { return is_array( $value ) ? array_map( 'wp_unslash', $value ) : stripslashes( $value ); }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function wp_check_invalid_utf8( $value, $strip = false ) { return $value; }
function add_action( $hook, $callback = null ) { $GLOBALS['export_test_hooks'][] = $hook; }
function add_filter() {}
function wp_salt( $scheme = 'auth' ) { return 'test-only-export-signing-key-' . $scheme; }
function current_user_can( $capability ) { return ! empty( $GLOBALS['export_test_can_manage'] ) && 'manage_options' === $capability; }
function get_current_user_id() { return isset( $GLOBALS['export_test_user'] ) ? $GLOBALS['export_test_user'] : 42; }
function wp_verify_nonce( $nonce, $action ) { return hash_equals( 'valid-' . $action, $nonce ); }
function nocache_headers() {}
function wp_send_json_error( $data, $status = null ) { throw new Export_Test_Json_Result( false, $data, null === $status ? 200 : $status ); }
function wp_send_json_success( $data, $status = null ) { throw new Export_Test_Json_Result( true, $data, null === $status ? 200 : $status ); }
function es_mls_get_active_profile_id() { return isset( $GLOBALS['export_test_profile_id'] ) ? $GLOBALS['export_test_profile_id'] : ''; }
function es_mls_get_profile( $profile_id ) { return $profile_id === es_mls_get_active_profile_id() && isset( $GLOBALS['export_test_api'] ) ? $GLOBALS['export_test_api']->get_profile() : null; }
function es_mls_get_mls_api( $profile_id ) {
    $GLOBALS['export_test_factory_calls'][] = $profile_id;
    return isset( $GLOBALS['export_test_api'] ) ? $GLOBALS['export_test_api'] : null;
}

// Retrieval and formatting must never call any entity/import mutation API.
function wp_insert_post() { throw new RuntimeException( 'Unexpected wp_insert_post' ); }
function wp_update_post() { throw new RuntimeException( 'Unexpected wp_update_post' ); }
function wp_insert_user() { throw new RuntimeException( 'Unexpected wp_insert_user' ); }
function wp_update_user() { throw new RuntimeException( 'Unexpected wp_update_user' ); }
function update_post_meta() { throw new RuntimeException( 'Unexpected update_post_meta' ); }
function add_post_meta() { throw new RuntimeException( 'Unexpected add_post_meta' ); }
function update_option() { throw new RuntimeException( 'Unexpected update_option' ); }
function set_transient() { throw new RuntimeException( 'Unexpected set_transient' ); }
function wp_schedule_event() { throw new RuntimeException( 'Unexpected wp_schedule_event' ); }

require_once __DIR__ . '/../includes/class-estatik-sync-pro-member-reader.php';
require_once __DIR__ . '/../includes/class-estatik-sync-pro-member-exporter.php';

final class Export_Test_Json_Result extends RuntimeException {
    public $success;
    public $data;
    public $status;
    public function __construct( $success, $data, $status ) {
        parent::__construct( 'Captured JSON response' );
        $this->success = $success; $this->data = $data; $this->status = $status;
    }
}

class Es_Web_Api_Profile {
    public $url;
    public $client_id = '';
    public $client_secret = '';
    public $access_token = 'test-private-token';
    public $is_valid_connection = true;
    public function __construct( $url ) { $this->url = $url; }
}

final class Export_Test_Body {
    private $body;
    public function __construct( $body ) { $this->body = $body; }
    public function getContents() { return $this->body; }
    public function __toString() { return $this->body; }
}

final class Export_Test_Response {
    private $status;
    private $body;
    private $headers;
    public function __construct( $status, $body, $headers = array() ) {
        $this->status = $status;
        $this->body = is_string( $body ) ? $body : json_encode( $body );
        $this->headers = array_change_key_case( $headers, CASE_LOWER );
    }
    public function getStatusCode() { return $this->status; }
    public function getBody() { return new Export_Test_Body( $this->body ); }
    public function getHeaderLine( $name ) { return isset( $this->headers[ strtolower( $name ) ] ) ? (string) $this->headers[ strtolower( $name ) ] : ''; }
    public function getHeader( $name ) { $value = $this->getHeaderLine( $name ); return '' === $value ? array() : array( $value ); }
}

final class Export_Test_Client {
    public $requests = array();
    private $responses;
    public function __construct( array $responses ) { $this->responses = $responses; }
    public function request( $method, $url, $options = array() ) {
        $this->requests[] = array( 'method' => $method, 'url' => $url, 'options' => $options );
        if ( ! $this->responses ) {
            throw new RuntimeException( 'Unexpected extra API request' );
        }
        $response = array_shift( $this->responses );
        if ( $response instanceof Throwable ) { throw $response; }
        return $response;
    }
}

final class Export_Test_Api {
    public $client;
    public $auth_refreshes = 0;
    private $profile;
    public function __construct( array $responses, $url = 'https://replication.sparkapi.com/Version/3/Reso/OData/' ) {
        $this->client = new Export_Test_Client( $responses );
        $this->profile = new Es_Web_Api_Profile( $url );
    }
    public function get_profile() { return $this->profile; }
    public function get_http_client() { return $this->client; }
    public function get_authorization_header( $force = false ) {
        if ( $force ) { $this->auth_refreshes++; }
        return array( 'Authorization' => 'Bearer test-private-token', 'Accept-Encoding' => 'gzip' );
    }
}

$checks = 0;
$failures = array();

function check_same( $expected, $actual, $message ) {
    if ( $expected !== $actual ) {
        throw new RuntimeException( $message . '\nExpected: ' . var_export( $expected, true ) . '\nActual: ' . var_export( $actual, true ) );
    }
}
function check_true( $condition, $message ) {
    if ( ! $condition ) { throw new RuntimeException( $message ); }
}
function check_throws( $callback, $message = 'Expected a safe export error' ) {
    try { $callback(); } catch ( Estatik_SyncPro_Export_Error $error ) { return $error; }
    throw new RuntimeException( $message );
}
function export_test( $name, $callback ) {
    global $checks, $failures;
    $checks++;
    try { $callback(); echo "PASS $name\n"; }
    catch ( Throwable $error ) { $failures[] = $name . ': ' . $error->getMessage(); echo "FAIL $name: " . $error->getMessage() . "\n"; }
}
function csv_rows( $csv ) {
    $csv = preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
    $stream = fopen( 'php://temp', 'w+' );
    fwrite( $stream, $csv ); rewind( $stream );
    $rows = array();
    while ( false !== ( $row = fgetcsv( $stream, 0, ',', '"', '' ) ) ) { $rows[] = $row; }
    fclose( $stream );
    return $rows;
}
function endpoint_setup( array $responses ) {
    $GLOBALS['export_test_can_manage'] = true;
    $GLOBALS['export_test_user'] = 42;
    $GLOBALS['export_test_profile_id'] = '67abcf001fe23';
    $GLOBALS['export_test_factory_calls'] = array();
    $GLOBALS['export_test_api'] = new Export_Test_Api( $responses );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    return $GLOBALS['export_test_api'];
}
function endpoint_page( array $overrides = array() ) {
    $profile = es_mls_get_active_profile_id();
    $_POST = array_merge( array(
        'profile_id' => $profile,
        'nonce' => 'valid-' . Estatik_SyncPro_Member_Exporter::ACTION . '|' . $profile,
    ), $overrides );
    try { ( new Estatik_SyncPro_Member_Exporter() )->handle_page(); }
    catch ( Export_Test_Json_Result $result ) { return $result; }
    throw new RuntimeException( 'Endpoint did not return a JSON result' );
}

export_test( 'initial request does not inherit Manual filters or put credentials in its URL', function () {
    $_POST = array( 'query' => array( 'MemberCity' => 'Reno' ), 'filter' => "MemberCity eq 'Reno'", 'resource' => 'Property' );
    $_GET = array( '$filter' => "MemberEmail ne null" );
    $api = new Export_Test_Api( array( new Export_Test_Response( 200, array( 'value' => array() ) ) ) );
    $reader = new Estatik_SyncPro_Member_Reader( $api );
    $url = $reader->initial_url();
    parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
    check_same( '/Version/3/Reso/OData/Member', parse_url( $url, PHP_URL_PATH ), 'Only Member resource should be requested' );
    check_true( ! isset( $query['$filter'] ) && ! isset( $query['filter'] ) && ! isset( $query['query'] ), 'An export request contains a filter' );
    check_true( false === strpos( $url, 'Reno' ) && false === strpos( $url, 'test-private-token' ), 'Preview criteria or credentials leaked into URL' );
    $reader->fetch_page();
    $request = $api->client->requests[0];
    check_same( 'GET', $request['method'], 'Exporter must only read remote Member records' );
    check_same( false, $request['options']['allow_redirects'], 'Redirects must not receive the token' );
    check_same( false, $request['options']['http_errors'], 'HTTP errors need safe explicit handling' );
    check_true( ! empty( $request['options']['timeout'] ), 'HTTP requests need a finite timeout' );
    $_POST = $_GET = array();
} );

export_test( 'all pages retain out-of-city records, blank values, and shared emails', function () {
    $next = 'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=page2';
    $first = array(
        array( 'MemberKey' => '1', 'MemberFullName' => 'Agent One', 'MemberEmail' => 'shared@example.test', 'MemberCity' => 'Reno' ),
        array( 'MemberKey' => '2', 'MemberFirstName' => 'Agent', 'MemberLastName' => 'Two', 'MemberEmail' => 'shared@example.test', 'MemberCity' => 'Sparks' ),
    );
    $last = array( array( 'MemberKey' => '3', 'MemberFullName' => '', 'MemberEmail' => null, 'MemberCity' => null ) );
    $api = new Export_Test_Api( array(
        new Export_Test_Response( 200, array( 'value' => $first, '@odata.nextLink' => $next, '@odata.count' => 3 ) ),
        new Export_Test_Response( 200, array( 'value' => $last, '@odata.count' => 3 ) ),
    ) );
    $reader = new Estatik_SyncPro_Member_Reader( $api );
    $page1 = $reader->fetch_page();
    check_same( $first, $page1['rows'], 'Page one records were filtered or modified' );
    check_same( $next, $page1['next_url'], 'Provider pagination URL was not retained' );
    $page2 = $reader->fetch_page( $page1['next_url'] );
    check_same( $last, $page2['rows'], 'Blank-field member was dropped' );
    check_true( empty( $page2['next_url'] ), 'Last page should finish pagination' );
    $csv = Estatik_SyncPro_Member_Exporter::csv_chunk( $page1['rows'], true ) . Estatik_SyncPro_Member_Exporter::csv_chunk( $page2['rows'] );
    check_same( array(
        array( 'name', 'email', 'membercity' ),
        array( 'Agent One', 'shared@example.test', 'Reno' ),
        array( 'Agent Two', 'shared@example.test', 'Sparks' ),
        array( '', '', '' ),
    ), csv_rows( $csv ), 'The three-column full export did not preserve every member' );
    check_same( 2, count( $api->client->requests ), 'Should follow exactly two pages' );
} );

export_test( 'CSV quoting preserves Unicode, commas, quotes, and embedded newlines', function () {
    $member = array( 'MemberFullName' => "Zoë, \"Agent\"\nO’Con", 'MemberEmail' => 'zoe@example.test', 'MemberCity' => 'Reno' );
    $rows = csv_rows( Estatik_SyncPro_Member_Exporter::csv_chunk( array( $member ), true ) );
    check_same( array( 'name', 'email', 'membercity' ), $rows[0], 'CSV header must remain exact' );
    check_same( array( $member['MemberFullName'], $member['MemberEmail'], $member['MemberCity'] ), $rows[1], 'CSV did not round-trip special characters' );
} );

export_test( 'spreadsheet formula prefixes are neutralized', function () {
    $rows = csv_rows( Estatik_SyncPro_Member_Exporter::csv_chunk( array(
        array( 'MemberFullName' => '=1+1', 'MemberEmail' => '+danger@example.test', 'MemberCity' => '@SUM(1,2)' ),
    ) ) );
    foreach ( $rows[0] as $cell ) { check_true( isset( $cell[0] ) && "'" === $cell[0], 'A formula-like cell was not neutralized' ); }
} );

export_test( 'empty dataset produces a valid headers-only CSV', function () {
    check_same( array( array( 'name', 'email', 'membercity' ) ), csv_rows( Estatik_SyncPro_Member_Exporter::csv_chunk( array(), true ) ), 'Empty export must still contain headers' );
} );

export_test( 'unsafe or filtered continuation URLs are rejected before any HTTP request', function () {
    $urls = array(
        'https://attacker.example/Version/3/Reso/OData/Member?$skiptoken=2',
        'http://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=2',
        'https://replication.sparkapi.com/Version/3/Reso/OData/Property?$skiptoken=2',
        'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$filter=MemberCity%20eq%20%27Reno%27',
    );
    foreach ( $urls as $url ) {
        $api = new Export_Test_Api( array() );
        $reader = new Estatik_SyncPro_Member_Reader( $api );
        check_throws( function () use ( $reader, $url ) { $reader->fetch_page( $url ); } );
        check_same( 0, count( $api->client->requests ), 'Unsafe continuation reached the network' );
    }
} );

export_test( 'malformed and OData error responses cannot become successful empty exports', function () {
    foreach ( array( '{broken', array( 'error' => array( 'message' => 'test-private-token secret-contact@example.test' ) ), array( 'value' => 'not-an-array' ) ) as $body ) {
        $api = new Export_Test_Api( array( new Export_Test_Response( 200, $body ) ) );
        $reader = new Estatik_SyncPro_Member_Reader( $api );
        $error = check_throws( function () use ( $reader ) { $reader->fetch_page(); } );
        check_true( false === strpos( $error->getMessage(), 'test-private-token' ) && false === strpos( $error->getMessage(), 'secret-contact' ), 'Raw sensitive response body leaked into error' );
    }
} );

export_test( 'mid-export HTTP failure is an error, not a completed final page', function () {
    $next = 'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=2';
    $api = new Export_Test_Api( array(
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberKey' => '1' ) ), '@odata.nextLink' => $next ) ),
        new Export_Test_Response( 503, 'secret-contact@example.test: service temporarily unavailable', array( 'Retry-After' => '2' ) ),
    ) );
    $reader = new Estatik_SyncPro_Member_Reader( $api );
    $first = $reader->fetch_page();
    $error = check_throws( function () use ( $reader, $first ) { $reader->fetch_page( $first['next_url'] ); } );
    check_true( false === strpos( $error->getMessage(), 'secret-contact' ), 'Error must not copy member data from response' );
    check_true( $error->get_retry_after() >= 0, 'Retry delay should be available' );
} );

export_test( 'valid relative continuation links resolve to the same Member resource', function () {
    foreach ( array( '?$skiptoken=2', 'Member?$skiptoken=2', '/Version/3/Reso/OData/Member?$skiptoken=2' ) as $reference ) {
        $api = new Export_Test_Api( array( new Export_Test_Response( 200, array( 'value' => array(), '@odata.nextLink' => $reference ) ) ) );
        $reader = new Estatik_SyncPro_Member_Reader( $api );
        $page = $reader->fetch_page();
        check_same( 'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=2', $page['next_url'], 'Relative continuation was not resolved correctly' );
    }
} );

export_test( 'first-page compatibility retry never adds a record filter', function () {
    $api = new Export_Test_Api( array(
        new Export_Test_Response( 400, array( 'error' => array( 'message' => 'Optional field or page size unsupported' ) ) ),
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberKey' => '1', 'MemberCity' => 'Carson City' ) ) ) ),
    ) );
    $page = ( new Estatik_SyncPro_Member_Reader( $api ) )->fetch_page();
    check_same( true, $page['fallback'], 'Expected first-page compatibility retry' );
    check_same( 'Carson City', $page['rows'][0]['MemberCity'], 'Retry must preserve all cities' );
    check_same( 2, count( $api->client->requests ), 'Compatibility fallback should try once' );
    foreach ( $api->client->requests as $request ) {
        parse_str( (string) parse_url( $request['url'], PHP_URL_QUERY ), $query );
        check_true( ! isset( $query['$filter'] ), 'Compatibility retry added a filter' );
    }
} );

export_test( 'rate-limit errors expose a bounded retry delay without response contents', function () {
    $api = new Export_Test_Api( array( new Export_Test_Response( 429, 'test-private-token', array( 'Retry-After' => '9' ) ) ) );
    $reader = new Estatik_SyncPro_Member_Reader( $api );
    $error = check_throws( function () use ( $reader ) { $reader->fetch_page(); } );
    check_same( 429, $error->getCode(), 'Rate limit status must be retained' );
    check_same( 9, $error->get_retry_after(), 'Retry-After was not respected' );
    check_true( false === strpos( $error->getMessage(), 'test-private-token' ), 'Sensitive HTTP body leaked' );
} );

export_test( 'continuation signatures bind the state to user, connection, URL, and expiry', function () {
    $profile = '67abcf001fe23';
    $base = 'https://replication.sparkapi.com/Version/3/Reso/OData/';
    $state = array( 'url' => $base . 'Member?$skiptoken=2', 'page' => 1, 'rows' => 2, 'total' => 3, 'expires' => time() + 300 );
    $cursor = Estatik_SyncPro_Member_Exporter::encode_cursor( $state, $profile, $base, 42 );
    check_same( $state, Estatik_SyncPro_Member_Exporter::decode_cursor( $cursor, $profile, $base, 42 ), 'Valid cursor failed round-trip' );
    foreach ( array( array( $profile, $base, 99 ), array( 'different-profile', $base, 42 ), array( $profile, 'https://different.example/', 42 ) ) as $context ) {
        check_throws( function () use ( $cursor, $context ) { Estatik_SyncPro_Member_Exporter::decode_cursor( $cursor, $context[0], $context[1], $context[2] ); } );
    }
    $tampered = substr( $cursor, 0, -1 ) . ( 'a' === substr( $cursor, -1 ) ? 'b' : 'a' );
    check_throws( function () use ( $tampered, $profile, $base ) { Estatik_SyncPro_Member_Exporter::decode_cursor( $tampered, $profile, $base, 42 ); } );
    $state['expires'] = time() - 1;
    $expired = Estatik_SyncPro_Member_Exporter::encode_cursor( $state, $profile, $base, 42 );
    check_throws( function () use ( $expired, $profile, $base ) { Estatik_SyncPro_Member_Exporter::decode_cursor( $expired, $profile, $base, 42 ); } );
} );

export_test( 'endpoint blocks unauthorized, stale, or non-POST requests before fetching Members', function () {
    $api = endpoint_setup( array() );
    $GLOBALS['export_test_can_manage'] = false;
    check_same( 403, endpoint_page()->status, 'Unauthorized user was not blocked' );
    $GLOBALS['export_test_can_manage'] = true;
    check_same( 403, endpoint_page( array( 'nonce' => 'bad-nonce' ) )->status, 'Invalid nonce was not blocked' );
    $_SERVER['REQUEST_METHOD'] = 'GET';
    check_same( 405, endpoint_page()->status, 'GET export was not blocked' );
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $stale_profile = 'different-profile';
    check_same( 409, endpoint_page( array( 'profile_id' => $stale_profile, 'nonce' => 'valid-' . Estatik_SyncPro_Member_Exporter::ACTION . '|' . $stale_profile ) )->status, 'Stale connection was not blocked' );
    $api->get_profile()->is_valid_connection = false;
    check_same( 409, endpoint_page()->status, 'Disconnected profile reached API construction' );
    check_same( array(), $GLOBALS['export_test_factory_calls'], 'Blocked request should not construct native API' );
    check_same( 0, count( $api->client->requests ), 'Blocked request reached the network' );
} );

export_test( 'authenticated two-page endpoint export keeps string profile IDs and ignores preview filters', function () {
    $next = 'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=last';
    $api = endpoint_setup( array(
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberFullName' => 'Agent A', 'MemberEmail' => 'a@example.test', 'MemberCity' => 'Sparks' ) ), '@odata.count' => 2, '@odata.nextLink' => $next ) ),
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberFullName' => 'Agent B', 'MemberEmail' => '', 'MemberCity' => '' ) ), '@odata.count' => 2 ) ),
    ) );
    $first = endpoint_page( array( 'filter' => "MemberCity eq 'Reno'", 'resource' => 'Property' ) );
    check_same( true, $first->success, 'First export page failed' );
    check_same( false, $first->data['done'], 'Export completed before its final page' );
    $last = endpoint_page( array( 'cursor' => $first->data['cursor'] ) );
    check_same( true, $last->success, 'Final export page failed' );
    check_same( true, $last->data['done'], 'Final page should finish the export' );
    check_same( 2, $last->data['rows'], 'Final row count is wrong' );
    check_same( '', $last->data['cursor'], 'Finished export should not issue another cursor' );
    check_same( array( '67abcf001fe23', '67abcf001fe23' ), $GLOBALS['export_test_factory_calls'], 'Profile ID was changed or converted to an integer' );
    check_same( array(
        array( 'name', 'email', 'membercity' ),
        array( 'Agent A', 'a@example.test', 'Sparks' ),
        array( 'Agent B', '', '' ),
    ), csv_rows( $first->data['csv'] . $last->data['csv'] ), 'Endpoint did not export all unfiltered records' );
    check_same( 2, count( $api->client->requests ), 'Unexpected extra HTTP request' );
} );

export_test( 'incomplete or changing result counts cannot finish with a plausible partial CSV', function () {
    endpoint_setup( array( new Export_Test_Response( 200, array( 'value' => array( array( 'MemberKey' => '1' ) ), '@odata.count' => 2 ) ) ) );
    $incomplete = endpoint_page();
    check_same( false, $incomplete->success, 'Incomplete first/last page was accepted' );
    check_same( 409, $incomplete->status, 'Incomplete result should be a conflict' );
    check_true( ! isset( $incomplete->data['csv'] ), 'Failure returned a downloadable partial CSV' );

    $next = 'https://replication.sparkapi.com/Version/3/Reso/OData/Member?$skiptoken=last';
    endpoint_setup( array(
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberKey' => '1' ) ), '@odata.count' => 2, '@odata.nextLink' => $next ) ),
        new Export_Test_Response( 200, array( 'value' => array( array( 'MemberKey' => '2' ) ), '@odata.count' => 3 ) ),
    ) );
    $first = endpoint_page();
    $changed = endpoint_page( array( 'cursor' => $first->data['cursor'] ) );
    check_same( false, $changed->success, 'Changing MLS result count was silently accepted' );
    check_same( 409, $changed->status, 'Changed count should request a fresh export' );
    check_true( ! isset( $changed->data['csv'] ), 'Failure returned a downloadable partial CSV' );
} );

export_test( 'exporter registers an authenticated AJAX action only', function () {
    $GLOBALS['export_test_hooks'] = array();
    ( new Estatik_SyncPro_Member_Exporter() )->register_hooks();
    check_true( in_array( 'wp_ajax_' . Estatik_SyncPro_Member_Exporter::ACTION, $GLOBALS['export_test_hooks'], true ), 'Authenticated action is missing' );
    foreach ( $GLOBALS['export_test_hooks'] as $hook ) { check_true( false === strpos( $hook, 'nopriv' ), 'Public exporter endpoint was registered' ); }
} );

echo "\n" . $checks . ' checks, ' . count( $failures ) . " failures\n";
exit( $failures ? 1 : 0 );
