<?php
require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// The MCP server loads this file only for ssl_lookup().
if (!is_requested_page(__FILE__)) {
    return;
}

set_exception_handler('answer_database_failure');

header('Content-Type: application/json');

$siteUrlParts = parse_url($site_url ?: '');
$trustedOrigin = '';

if (!empty($siteUrlParts['scheme']) && !empty($siteUrlParts['host'])) {
    $trustedOrigin = $siteUrlParts['scheme'] . '://' . $siteUrlParts['host'];

    if (!empty($siteUrlParts['port'])) {
        $trustedOrigin .= ':' . $siteUrlParts['port'];
    }
}

$requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';

if ($trustedOrigin !== '' && $requestOrigin !== '' && hash_equals($trustedOrigin, $requestOrigin)) {
    header('Access-Control-Allow-Origin: ' . $trustedOrigin);
    header('Vary: Origin');
}

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

start_visitor_session();

// Keep the HTTP layer uncacheable on purpose; freshness is governed by the
// server-side ssl_response cache, not by browser/proxy caches.
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';

    if (empty($_SESSION['csrf_token']) || !is_string($csrfToken) || !hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        // The page repeats the request with this token. Another site cannot read it, because CORS allows only SITE_URL.
        $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
        echo json_encode(['error' => 'Invalid CSRF token', 'csrf_token' => $_SESSION['csrf_token']]);
        die();
    }

    $domain = $_POST['domain'] ?? '';
} else {
    $domain = $_GET['domain'] ?? '';
}

// A parameter such as domain[]=x arrives as an array.
$domain = is_string($domain) ? $domain : '';

// The open session would block the other pages of the visitor until the lookup ends.
session_write_close();

print_lookup_answer('ssl_lookup', $domain);

/**
 * Returns the certificate of a domain or URL from the cache or from the host itself.
 *
 * @throws LookupStop when the DNS query fails or the client is over the limit
 */
function ssl_lookup(string $domain): array
{
    if (!empty($domain) && !preg_match("~^(?:f|ht)tps?://~i", $domain)) {
        $domain = "http://" . $domain;
    }

    $host = (parse_url($domain) ?: [])['host'] ?? '';
    $asciiHost = $host === '' ? false : ascii_ssl_host($host);

    if ($asciiHost === false) {
        save_query_event('ssl', $host === '' ? $domain : $host, 'invalid_domain', 'none');
        return ['result' => "Invalid Domain"];
    }

    $domain = $asciiHost;

    $conn = db_connect();

    $stmt = $conn->prepare("SELECT * FROM ssl_response WHERE domain = ? AND created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR) ORDER BY response_id DESC LIMIT 1");
    $stmt->bind_param("s", $domain);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $conn->close();

    if ($row) {
        save_query_event('ssl', $domain, 'success', 'hit');
        save_lookup_log('ssl', $domain);
        return ['main' => ssl_answer($row), 'result' => "200", 'cache' => "true"];
    }

    start_lookup('ssl', $domain);

    return get_ssl_expiry($domain);
}

/**
 * Returns the ASCII form of a host name that can be public, or false.
 *
 * This is the first part of the SSRF guard. It makes no DNS query, so it can run before the lookup limit.
 */
function ascii_ssl_host(string $host): string|false
{
    $host = strtolower(rtrim(trim($host), '.'));

    if ($host === '' || preg_match('/[\s\x00-\x1F\x7F\/\\\\?#@:\[\]]/', $host) || filter_var($host, FILTER_VALIDATE_IP)) {
        return false;
    }

    $asciiHost = strtolower(rtrim((string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46), '.'));

    return is_public_hostname($asciiHost) ? $asciiHost : false;
}

function is_public_hostname(string $host): bool
{
    $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';

    if (strlen($host) > 253 || !preg_match("/^(?:$label\\.)+$label\\z/", $host)) {
        return false;
    }

    $tld = substr($host, strrpos($host, '.') + 1);
    $reservedTlds = ['localhost', 'local', 'internal', 'intranet', 'home', 'lan', 'corp', 'test', 'example', 'invalid'];

    return !ctype_digit($tld) && !in_array($tld, $reservedTlds, true);
}

/**
 * Tells if an address is global unicast. The filters of PHP miss ranges such as 100.64.0.0/10.
 *
 * The ranges come from the special-purpose address registries (RFC 6890) and the multicast block.
 */
function is_public_ip(string $ip): bool
{
    $ranges = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
    ];

    // IANA allocates global unicast IPv6 addresses only from this block.
    if (str_contains($ip, ':') && !ip_in_range($ip, '2000::/3')) {
        return false;
    }

    foreach ($ranges as $range) {
        if (ip_in_range($ip, $range)) {
            return false;
        }
    }

    return filter_var($ip, FILTER_VALIDATE_IP) !== false;
}

/**
 * Returns the addresses of a host, or an empty list when one of them is not public.
 *
 * This is the second part of the SSRF guard. A later DNS answer can differ, so connect only to these addresses.
 */
function public_ips(string $host): array
{
    $ips = [];
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);

    if ($records === false) {
        answer_dns_failure($host);
    }

    foreach ($records as $record) {
        $ip = $record['ip'] ?? $record['ipv6'] ?? '';

        if (!is_public_ip($ip)) {
            return [];
        }

        $ips[] = $ip;
    }

    return $ips;
}

/**
 * Ends the lookup when the DNS query itself failed, which says nothing about the domain.
 */
function answer_dns_failure(string $host): never
{
    save_query_event('ssl', $host, 'ssl_error', 'none', 'DNS Lookup Failed');
    throw new LookupStop(['error' => 'DNS Lookup Failed']);
}

/**
 * Opens a TLS connection to one of the addresses, and verifies the certificate for the host name.
 *
 * $causes gets the PHP warnings, because only they tell why a TLS connection failed.
 *
 * @return resource|false
 */
function connect_to_ips(array $ips, string $host, $context, array &$causes)
{
    $deadline = microtime(true) + 5;
    stream_context_set_option($context, 'ssl', 'peer_name', $host);
    set_error_handler(function (int $level, string $message) use (&$causes): bool {
        $causes[] = $message;
        return true;
    });

    foreach ($ips as $ip) {
        $target = str_contains($ip, ':') ? "[$ip]" : $ip;
        $timeout = $deadline - microtime(true);
        $stream = $timeout > 0 ? stream_socket_client("ssl://$target:443", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $context) : false;

        if ($stream) {
            break;
        }
    }

    restore_error_handler();

    return $stream;
}

/**
 * Picks the public fields, so that a cached row and a fresh lookup give the same answer.
 */
function ssl_answer(array $record): array
{
    $answer = [];

    foreach (['domain', 'ssl_domain', 'issuer', 'issuer_organization', 'valid_from_timestamp', 'valid_to_timestamp', 'serial_number', 'hash', 'version', 'alt_names', 'valid_from_date', 'valid_to_date'] as $field) {
        $answer[$field] = $record[$field];
    }

    foreach (['valid_from_timestamp', 'valid_to_timestamp', 'version'] as $field) {
        $answer[$field] = (int) $answer[$field];
    }

    return $answer;
}

function save_ssl_response_to_database($domain, $ssl_domain, $issuer, $issuer_organization, $valid_from_timestamp, $valid_to_timestamp, $serial_number, $hash, $version, $alt_names, $valid_from_date, $valid_to_date)
{
    $values = func_get_args();

    save_without_stopping(function (mysqli $conn) use ($values) {
        $stmt = $conn->prepare("INSERT INTO ssl_response (domain, ssl_domain, issuer, issuer_organization, valid_from_timestamp, valid_to_timestamp, serial_number, hash, version, alt_names, valid_from_date, valid_to_date) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("ssssssssssss", ...$values);
        $stmt->execute();
        $stmt->close();
    });
}

function delete_old_ssl_responses()
{
    save_without_stopping(function (mysqli $conn) {
        $conn->query('DELETE FROM ssl_response WHERE created_at <= DATE_SUB(NOW(), INTERVAL 30 DAY) LIMIT ' . CLEANUP_BATCH);
    });
}

function get_ssl_expiry($domain)
{
    $ips = public_ips($domain);

    if ($ips === []) {
        save_query_event('ssl', $domain, 'invalid_domain', 'none');
        return ['result' => "Invalid Domain"];
    }

    $ssl = @stream_context_create(array("ssl" => array("capture_peer_cert" => TRUE)));
    $causes = [];
    $resource = connect_to_ips($ips, $domain, $ssl, $causes);

    if (!$resource) {

        save_query_event('ssl', $domain, 'ssl_error', 'none', implode("\n", $causes));
        return ['error' => "SSL Connection Failed"];
    }

    $cont = @stream_context_get_params($resource);
    $cert = @openssl_x509_parse($cont["options"]["ssl"]["peer_certificate"]);

    // check if the certificate is valid
    if ($cert === false) {

        save_query_event('ssl', $domain, 'ssl_error', 'none', 'Invalid SSL Certificate');
        return ['error' => "Invalid SSL Certificate"];
    } else {

        // get ssl domain
        $ssl_domain = $cert['subject']['CN'] ?? '';
        // get ssl issuer
        $ssl_issuer = $cert['issuer']['CN'] ?? '';
        // get ssl issuer organization
        $ssl_issuer_organization = $cert['issuer']['O'] ?? '';
        // get ssl valid timestamp from
        $ssl_validFrom = $cert['validFrom_time_t'] ?? 0;
        // get ssl valid timestamp to
        $ssl_validTo = $cert['validTo_time_t'] ?? 0;
        // "serialNumber" is decimal for a short number and hexadecimal for a long one.
        $ssl_serialNumber = $cert['serialNumberHex'] ?? '';
        // convert valid from timestamp to date
        $ssl_validFrom_Date = $ssl_validFrom ? date('Y-m-d H:i:s', $ssl_validFrom) : '';
        // convert valid to timestamp to date
        $ssl_validTo_Date = $ssl_validTo ? date('Y-m-d H:i:s', $ssl_validTo) : '';
        // get ssl hash
        $ssl_hash = $cert['hash'] ?? '';
        //get ssl version
        $ssl_version = $cert['version'] ?? '';
        // get ssl alt names
        $ssl_altNames = $cert['extensions']['subjectAltName'] ?? '';

        // convert to json
        $ssl = [
            'domain' => $domain,
            'ssl_domain' => $ssl_domain,
            'issuer' => $ssl_issuer,
            'issuer_organization' => $ssl_issuer_organization,
            'valid_from_timestamp' => $ssl_validFrom,
            'valid_to_timestamp' => $ssl_validTo,
            'serial_number' => $ssl_serialNumber,
            'hash' => $ssl_hash,
            'version' => $ssl_version,
            'alt_names' => $ssl_altNames,
            'valid_from_date' => $ssl_validFrom_Date,
            'valid_to_date' => $ssl_validTo_Date
        ];

        save_lookup_log('ssl', $domain);

        save_ssl_response_to_database($domain, $ssl_domain, $ssl_issuer, $ssl_issuer_organization, $ssl_validFrom, $ssl_validTo, $ssl_serialNumber, $ssl_hash, $ssl_version, $ssl_altNames, $ssl_validFrom_Date, $ssl_validTo_Date);
        delete_old_ssl_responses();

        save_query_event('ssl', $domain, 'success', 'fresh');

        return ['main' => ssl_answer($ssl), 'result' => "200", 'cache' => "false"];
    }
}
