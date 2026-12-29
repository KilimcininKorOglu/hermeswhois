<?php

// The release number. The page footer shows it and the MCP servers report it.
const APP_VERSION = '1.0.0';

$debug = filter_var(getenv('DEBUG'), FILTER_VALIDATE_BOOLEAN);

// DEBUG only shows the errors to the visitor. The PHP error log always gets them.
error_reporting(E_ALL);
ini_set('log_errors', 1);
ini_set('display_errors', $debug ? 1 : 0);

// Hosting platforms give a managed database under the MYSQL_* names. A DB_* value comes first.
$db_host = getenv('DB_HOST') ?: getenv('MYSQL_HOST');
$db_port = (int) (getenv('DB_PORT') ?: getenv('MYSQL_PORT') ?: 3306);
$db_user = getenv('DB_USER') ?: getenv('MYSQL_USER');
$db_pass = getenv('DB_PASS') ?: getenv('MYSQL_PASSWORD');
$db_name = getenv('DB_NAME') ?: getenv('MYSQL_DATABASE');
$site_url = getenv('SITE_URL');
$trusted_proxies = array_filter(array_map('trim', explode(',', (string) getenv('TRUSTED_PROXIES'))));

/**
 * Exception handler of the lookup APIs: a database failure gives a JSON error, and the log gets the details.
 */
function answer_database_failure(Throwable $e): void
{
    if (!$e instanceof mysqli_sql_exception) {
        throw $e;
    }

    error_log((string) $e);
    http_response_code(503);
    echo json_encode(['error' => 'Database Connection failed']);
}

/**
 * Tells if a PHP file is the requested page, and not a library of another page.
 */
function is_requested_page(string $file): bool
{
    return realpath($_SERVER['SCRIPT_FILENAME']) === $file;
}

/**
 * Ends a lookup early with its final answer.
 */
final class LookupStop extends Exception
{
    public function __construct(public readonly array $answer, public readonly int $status = 200)
    {
        parent::__construct('Lookup stopped');
    }
}

/**
 * Prints the answer of whois_lookup() or ssl_lookup() as the response of the API.
 */
function print_lookup_answer(callable $lookup, string $domain): void
{
    try {
        $answer = $lookup($domain);
    } catch (LookupStop $stop) {
        $answer = $stop->answer;
        http_response_code($stop->status);

        if ($stop->status === 429) {
            header('Retry-After: ' . LOOKUP_WINDOW_SECONDS);
        }
    }

    echo json_encode($answer);
}

/**
 * Writes the outcome of a lookup into query_event_log.
 */
function save_query_event(string $queryType, string $domain, string $resultStatus, string $cacheStatus, string $errorMessage = ''): void
{
    save_without_stopping(fn (mysqli $conn) => insert_query_event($conn, $queryType, $domain, $resultStatus, $cacheStatus, $errorMessage));
}

function insert_query_event(mysqli $conn, string $queryType, string $domain, string $resultStatus, string $cacheStatus, string $errorMessage): void
{
    $durationMs = (int) round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000);

    if (finish_lookup($conn, $resultStatus, $cacheStatus, $errorMessage, $durationMs)) {
        return;
    }

    // A refused domain is raw visitor text, which the column cannot always hold.
    $domain = mb_substr(valid_utf8($domain), 0, 253);
    $ip = client_ip();
    $userAgent = client_user_agent();
    $stmt = $conn->prepare("INSERT INTO query_event_log (query_type, domain, ip, useragent, result_status, cache_status, error_message, duration_ms) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssssssi", $queryType, $domain, $ip, $userAgent, $resultStatus, $cacheStatus, $errorMessage, $durationMs);
    $stmt->execute();
}

/**
 * Writes an answered lookup into its log and into the two summary tables, which the panel reads instead of the log.
 */
function save_lookup_log(string $queryType, string $domain): void
{
    save_without_stopping(function (mysqli $conn) use ($queryType, $domain) {
        // One time for all three rows, so that the summaries match the log exactly.
        $now = $conn->query('SELECT NOW()')->fetch_row()[0];
        $insertLog = $queryType === 'ssl'
            ? 'INSERT INTO ssl_log (domain, ip, useragent, created_at) VALUES (?, ?, ?, ?)'
            : 'INSERT INTO whois_log (domain, ip, useragent, created_at) VALUES (?, ?, ?, ?)';

        $conn->begin_transaction();
        $conn->prepare($insertLog)->execute([$domain, client_ip(), client_user_agent(), $now]);
        $conn->prepare('INSERT INTO lookup_domains (domain, requests, latest_at) VALUES (?, 1, ?) ON DUPLICATE KEY UPDATE requests = requests + 1, latest_at = VALUES(latest_at)')->execute([$domain, $now]);
        $conn->prepare('INSERT INTO lookup_hours (hour, query_type, requests) VALUES (?, ?, 1) ON DUPLICATE KEY UPDATE requests = requests + 1')->execute([substr($now, 0, 13) . ':00:00', $queryType]);
        $conn->commit();
    });
}

/**
 * Returns the origin of SITE_URL, which is its address without a path.
 */
function site_origin(): string
{
    global $site_url;

    return preg_replace('~^(https?://[^/]+).*$~i', '$1', (string) $site_url);
}

/**
 * Tells if a page of another site sent the request. A browser always sends the Origin header with a POST request.
 */
function is_foreign_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';

    return $origin !== '' && $origin !== site_origin();
}

/**
 * Starts the visitor session, which holds the CSRF token. Scripts and other sites cannot use its cookie.
 */
function start_visitor_session(): void
{
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure' => str_starts_with(site_origin(), 'https://'),
    ]);
}

/**
 * Opens a database connection. A database that sends nothing for $readTimeout seconds is an error, because PHP waits a day.
 */
function db_connect(int $readTimeout = 5): mysqli
{
    global $db_host, $db_port, $db_user, $db_pass, $db_name;

    $conn = mysqli_init();
    $conn->options(MYSQLI_OPT_CONNECT_TIMEOUT, 3);
    $conn->options(MYSQLI_OPT_READ_TIMEOUT, $readTimeout);
    // The warning would break the JSON when DEBUG is on; the exception holds the same details.
    @$conn->real_connect($db_host, $db_user, $db_pass, $db_name, $db_port);

    return $conn;
}

/**
 * Runs a log or cache write of a lookup API. The visitor still gets the answer when the write fails.
 */
function save_without_stopping(callable $write): void
{
    try {
        $conn = db_connect();
        $write($conn);
        $conn->close();
    } catch (mysqli_sql_exception $e) {
        error_log((string) $e);
    }
}

// One cleanup handles at most this many rows, so that it does not slow down the lookup that runs it.
const CLEANUP_BATCH = 500;

/**
 * Moves one batch of WHOIS rows to whois_archive and returns its size. WHOIS records are never deleted.
 *
 * The caller owns the transaction and must have exceptions on, so that a failure leaves the rows where they are.
 * $condition is SQL text: never put a value from outside in it.
 */
function archive_whois_rows(mysqli $conn, string $condition, array $params): int
{
    $stmt = $conn->prepare("SELECT response_id FROM whois_response WHERE $condition LIMIT " . CLEANUP_BATCH . ' FOR UPDATE');
    $stmt->execute($params);
    $ids = array_column($stmt->get_result()->fetch_all(), 0);

    if ($ids === []) {
        return 0;
    }

    $marks = implode(',', array_fill(0, count($ids), '?'));
    $conn->prepare("INSERT INTO whois_archive SELECT * FROM whois_response WHERE response_id IN ($marks)")->execute($ids);
    $conn->prepare("DELETE FROM whois_response WHERE response_id IN ($marks)")->execute($ids);

    return count($ids);
}

// A client may start this many lookups of one type in the window. Cached answers do not count.
const LOOKUP_LIMIT = 30;
const LOOKUP_WINDOW_SECONDS = 60;

// The SQL form of client_network() for the column ip.
const CLIENT_NETWORK_SQL = "IF(ip LIKE '%:%' AND ip NOT LIKE '::%', LEFT(HEX(INET6_ATON(ip)), 16), ip)";

/**
 * Returns the value that the limits count: an IPv4 address, or the first 64 bits of an IPv6 address.
 *
 * One IPv6 user gets a whole /64 network, so a limit per address would be no limit.
 * An address that starts with "::" stays complete, because it can hold an IPv4 address.
 */
function client_network(string $ip): string
{
    return str_contains($ip, ':') && !str_starts_with($ip, '::') ? strtoupper(substr(bin2hex(inet_pton($ip)), 0, 16)) : $ip;
}

/**
 * Records a lookup that needs an outbound connection, or refuses it when the client is over the limit.
 *
 * The row is written before the count, so parallel requests cannot pass the limit together.
 *
 * @throws mysqli_sql_exception when the lookup cannot be counted, because it would then have no limit
 */
function start_lookup(string $queryType, string $domain): void
{
    global $startedLookupId;

    $conn = db_connect();
    $ip = client_ip();
    $userAgent = client_user_agent();
    $stmt = $conn->prepare("INSERT INTO query_event_log (query_type, domain, ip, useragent, result_status, cache_status) VALUES (?, ?, ?, ?, 'pending', 'none')");
    $stmt->bind_param('ssss', $queryType, $domain, $ip, $userAgent);
    $stmt->execute();
    $startedLookupId = $conn->insert_id;

    $window = LOOKUP_WINDOW_SECONDS;
    $network = client_network($ip);
    $stmt = $conn->prepare("SELECT COUNT(*) FROM query_event_log WHERE query_type = ? AND ip_network = ? AND event_id <= ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND) AND cache_status <> 'hit' AND result_status <> 'rate_limited'");
    $stmt->bind_param('ssii', $queryType, $network, $startedLookupId, $window);
    $stmt->execute();

    if ($stmt->get_result()->fetch_row()[0] > LOOKUP_LIMIT) {
        // The row stays for the administrator, but it does not count, so a refusal does not extend the wait.
        $stmt = $conn->prepare("UPDATE query_event_log SET result_status = 'rate_limited' WHERE event_id = ?");
        $stmt->bind_param('i', $startedLookupId);
        $stmt->execute();
        throw new LookupStop(['error' => 'Too Many Requests'], 429);
    }
}

/**
 * Writes the result into the row of start_lookup(), and tells if there was such a row.
 */
function finish_lookup(mysqli $conn, string $resultStatus, string $cacheStatus, string $errorMessage, int $durationMs): bool
{
    global $startedLookupId;

    if (empty($startedLookupId)) {
        return false;
    }

    $stmt = $conn->prepare('UPDATE query_event_log SET result_status = ?, cache_status = ?, error_message = ?, duration_ms = ? WHERE event_id = ?');
    $stmt->bind_param('sssii', $resultStatus, $cacheStatus, $errorMessage, $durationMs, $startedLookupId);
    $stmt->execute();

    return true;
}

/**
 * Replaces bytes that are not valid UTF-8, because the database refuses a row that holds them.
 */
function valid_utf8(string $text): string
{
    return UConverter::transcode($text, 'UTF-8', 'UTF-8');
}

/**
 * Returns the start of the browser details. The logs are permanent, so a long header must not fill the disk.
 */
function client_user_agent(): string
{
    return mb_substr(valid_utf8($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
}

/**
 * Returns the address of the visitor.
 *
 * X-Forwarded-For counts only when a trusted proxy sent the request. The last address that is not a
 * trusted proxy is the visitor; the addresses before it can be forged by the visitor.
 */
function client_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';

    if (!is_trusted_proxy($remote)) {
        return $remote;
    }

    foreach (array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '')) as $hop) {
        $hop = trim($hop);

        if (!filter_var($hop, FILTER_VALIDATE_IP)) {
            return $remote;
        }

        if (!is_trusted_proxy($hop)) {
            return $hop;
        }
    }

    return $remote;
}

function is_trusted_proxy(string $ip): bool
{
    global $trusted_proxies;

    foreach ($trusted_proxies as $range) {
        if (ip_in_range($ip, $range)) {
            return true;
        }
    }

    return false;
}

/**
 * Tells if an address is in a range such as "10.0.0.0/8", or equal to a single address.
 */
function ip_in_range(string $ip, string $range): bool
{
    [$network, $prefix] = array_pad(explode('/', $range, 2), 2, null);
    $ipBytes = @inet_pton($ip);
    $networkBytes = @inet_pton($network);

    if ($ipBytes === false || $networkBytes === false || strlen($ipBytes) !== strlen($networkBytes)) {
        return false;
    }

    $maxBits = strlen($ipBytes) * 8;
    $bits = filter_var($prefix ?? $maxBits, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => $maxBits]]);

    if ($bits === false) {
        return false;
    }

    $mask = str_pad(str_repeat("\xff", intdiv($bits, 8)) . ($bits % 8 ? chr(0xff << (8 - $bits % 8) & 0xff) : ''), strlen($ipBytes), "\0");

    return ($ipBytes & $mask) === ($networkBytes & $mask);
}
