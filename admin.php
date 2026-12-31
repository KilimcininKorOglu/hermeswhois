<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/page-parts.php';

const ADMIN_DEFAULT_COOKIE_NAME = 'hermes_admin';
const ADMIN_DEFAULT_COOKIE_TTL = 31536000;
const WHOIS_CACHE_HOURS = 12;
const SSL_CACHE_HOURS = 6;
const CACHE_CLEAR_CONFIRMATION = 'TEMİZLE';
const LOGIN_IP_LIMIT = 5;
const LOGIN_IP_WINDOW_SECONDS = 900;
// The limit for all addresses together is short, so that an attacker cannot keep the administrator out.
const LOGIN_TOTAL_LIMIT = 20;
const LOGIN_TOTAL_WINDOW_SECONDS = 60;
// Up to this many names are looked up by index. A part that more names hold is common, so the newest rows show it soon.
const ADMIN_DOMAIN_MATCHES = 200;
// Both queries filter, sort and limit each log alone, so that its index is used. They take the same values.
const ADMIN_LOGS_SQL = "SELECT * FROM ((SELECT 'whois' AS type, log_id, log.domain, ip, useragent, created_at FROM whois_log log WHERE ? <> 'ssl' AND (? = '' OR log.domain LIKE CONCAT('%', ?, '%')) AND created_at BETWEEN ? AND ? AND (? = '' OR ip_masked = ?) AND (? = '' OR ip_masked LIKE CONCAT('%', ?, '%')) ORDER BY created_at DESC LIMIT ?) UNION ALL (SELECT 'ssl' AS type, log_id, log.domain, ip, useragent, created_at FROM ssl_log log WHERE ? <> 'whois' AND (? = '' OR log.domain LIKE CONCAT('%', ?, '%')) AND created_at BETWEEN ? AND ? AND (? = '' OR ip_masked = ?) AND (? = '' OR ip_masked LIKE CONCAT('%', ?, '%')) ORDER BY created_at DESC LIMIT ?)) logs ORDER BY created_at DESC LIMIT ?";
// This one starts from the few matching names, because the search for a part of a name cannot use an index in the logs.
const ADMIN_LOGS_BY_NAME_SQL = "SELECT * FROM ((SELECT 'whois' AS type, log_id, log.domain, ip, useragent, created_at FROM lookup_domains names STRAIGHT_JOIN whois_log log ON log.domain = names.domain WHERE ? <> 'ssl' AND (? = '' OR names.domain LIKE CONCAT('%', ?, '%')) AND created_at BETWEEN ? AND ? AND (? = '' OR ip_masked = ?) AND (? = '' OR ip_masked LIKE CONCAT('%', ?, '%')) ORDER BY created_at DESC LIMIT ?) UNION ALL (SELECT 'ssl' AS type, log_id, log.domain, ip, useragent, created_at FROM lookup_domains names STRAIGHT_JOIN ssl_log log ON log.domain = names.domain WHERE ? <> 'whois' AND (? = '' OR names.domain LIKE CONCAT('%', ?, '%')) AND created_at BETWEEN ? AND ? AND (? = '' OR ip_masked = ?) AND (? = '' OR ip_masked LIKE CONCAT('%', ?, '%')) ORDER BY created_at DESC LIMIT ?)) logs ORDER BY created_at DESC LIMIT ?";

/**
 * A refused admin action. The message is for the administrator.
 */
final class AdminError extends Exception
{
    public function __construct(string $message, public readonly int $status)
    {
        parent::__construct($message);
    }
}

// The admin MCP server loads this file only for the data functions.
if (!is_requested_page(__FILE__)) {
    return;
}

header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
// With no-referrer, a browser can send "Origin: null", and is_foreign_origin() would refuse the panel itself.
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        handle_admin_action();
    } catch (AdminError $e) {
        admin_json(['ok' => false, 'error' => $e->getMessage()], $e->status);
    } catch (mysqli_sql_exception $e) {
        error_log((string) $e);
        admin_json(['ok' => false, 'error' => 'Veritabanı sorgusu başarısız oldu. Ayrıntılar PHP hata kaydında.'], 500);
    }
}

$currentAdmin = admin_current_user();
render_admin_page($currentAdmin);

function admin_env(string $key, string $default = ''): string
{
    $value = getenv($key);

    return $value === false ? $default : $value;
}

function admin_config(): array
{
    global $site_url, $debug;

    return [
        'username' => admin_env('ADMIN_USERNAME'),
        'password_hash' => admin_env('ADMIN_PASSWORD_HASH'),
        // The cookie key depends on this value, so the sessions of this password also end when DEBUG goes off.
        'password' => $debug ? admin_env('ADMIN_PASSWORD') : '',
        'cookie_secret' => admin_env('ADMIN_COOKIE_SECRET'),
        'cookie_name' => admin_env('ADMIN_COOKIE_NAME', ADMIN_DEFAULT_COOKIE_NAME),
        'cookie_ttl' => max(60, (int) admin_env('ADMIN_COOKIE_TTL', (string) ADMIN_DEFAULT_COOKIE_TTL)),
        'cookie_secure' => admin_cookie_secure($site_url),
    ];
}

function admin_cookie_secure(string $siteUrl): bool
{
    $forced = admin_env('ADMIN_COOKIE_SECURE');

    if ($forced !== '') {
        return filter_var($forced, FILTER_VALIDATE_BOOLEAN);
    }

    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }

    return str_starts_with($siteUrl, 'https://');
}

function admin_json(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function admin_base64url_encode(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function admin_base64url_decode(string $value): string|false
{
    $padding = strlen($value) % 4;

    if ($padding > 0) {
        $value .= str_repeat('=', 4 - $padding);
    }

    return base64_decode(strtr($value, '-_', '+/'), true);
}

function admin_sign(string $payload, string $secret): string
{
    return hash_hmac('sha256', $payload, $secret);
}

/**
 * The key depends on the password setting, so a new password ends every session.
 */
function admin_cookie_key(array $config): string
{
    return admin_sign($config['password_hash'] !== '' ? $config['password_hash'] : $config['password'], $config['cookie_secret']);
}

function admin_issue_cookie(string $username): void
{
    $config = admin_config();
    $now = time();
    $payload = admin_base64url_encode(json_encode([
        'u' => $username,
        'iat' => $now,
        'exp' => $now + $config['cookie_ttl'],
        'nonce' => bin2hex(random_bytes(16)),
    ], JSON_UNESCAPED_SLASHES));
    $signature = admin_base64url_encode(admin_sign($payload, admin_cookie_key($config)));

    setcookie($config['cookie_name'], $payload . '.' . $signature, [
        'expires' => $now + $config['cookie_ttl'],
        'path' => '/admin.php',
        'secure' => $config['cookie_secure'],
        'httponly' => true,
        // With Strict, a panel opened from a link on another site shows the login page again, in Firefox even after a login.
        // Lax sends no cookie with a POST of another site, and every action is a POST.
        'samesite' => 'Lax',
    ]);
}

function admin_clear_cookie(): void
{
    $config = admin_config();

    setcookie($config['cookie_name'], '', [
        'expires' => time() - 3600,
        'path' => '/admin.php',
        'secure' => $config['cookie_secure'],
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function admin_current_user(): ?string
{
    $session = admin_cookie_session();

    return $session === [] || admin_session_ended($session['nonce']) ? null : $session['u'];
}

/**
 * Returns the content of a genuine cookie that has not expired, or an empty array. It does not know about a logout.
 */
function admin_cookie_session(): array
{
    $config = admin_config();

    // Without a password nobody can log in, so no cookie is genuine.
    if ($config['username'] === '' || $config['cookie_secret'] === '' || $config['password_hash'] . $config['password'] === '') {
        return [];
    }

    $data = admin_cookie_payload((string) ($_COOKIE[$config['cookie_name']] ?? ''), admin_cookie_key($config));

    if (empty($data['u']) || empty($data['nonce']) || (int) ($data['exp'] ?? 0) < time()) {
        return [];
    }

    return hash_equals($config['username'], (string) $data['u']) ? $data : [];
}

/**
 * Tells if the session has a logout record. A session that cannot be checked counts as ended.
 */
function admin_session_ended(string $nonce): bool
{
    $details = admin_logout_details($nonce);
    $conn = admin_connect();
    $stmt = $conn?->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE action = 'logout' AND details = ?");

    if (!$stmt) {
        return true;
    }

    $stmt->bind_param('s', $details);

    return !$stmt->execute() || $stmt->get_result()->fetch_row()[0] > 0;
}

function admin_logout_details(string $nonce): string
{
    return json_encode(['session' => $nonce]);
}

/**
 * Returns the payload of a cookie with a valid signature, or an empty array.
 */
function admin_cookie_payload(string $cookie, string $secret): array
{
    $parts = explode('.', $cookie, 2);

    if (count($parts) !== 2) {
        return [];
    }

    [$payload, $signature] = $parts;

    if (!hash_equals(admin_base64url_encode(admin_sign($payload, $secret)), $signature)) {
        return [];
    }

    $data = json_decode((string) admin_base64url_decode($payload), true);

    return is_array($data) ? $data : [];
}

function admin_require_auth(): string
{
    $user = admin_current_user();

    if ($user === null) {
        admin_json(['ok' => false, 'error' => 'Oturumun süresi doldu. Tekrar giriş yap.'], 401);
    }

    return $user;
}

/**
 * Derives the CSRF token from the login cookie, so that a token works only with the login that it was made for.
 *
 * Without a login the token is empty, and admin_require_csrf() refuses it.
 */
function admin_csrf_token(): string
{
    $session = admin_cookie_session();

    return $session === [] ? '' : admin_sign('csrf:' . $session['nonce'], admin_cookie_key(admin_config()));
}

function admin_require_csrf(): void
{
    $csrfToken = $_POST['csrf_token'] ?? '';
    $expected = admin_csrf_token();

    if ($expected === '' || !hash_equals($expected, $csrfToken)) {
        admin_json(['ok' => false, 'error' => 'Sayfanın süresi doldu. Yenileyip tekrar dene.'], 403);
    }
}

/**
 * Opens the connection of an admin action. A failed query throws, and the action then answers with an error.
 */
function admin_db(): mysqli
{
    $conn = admin_connect();

    if ($conn === null) {
        throw new AdminError('Veritabanına bağlanılamadı.', 500);
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    return $conn;
}

function admin_connect(): ?mysqli
{
    mysqli_report(MYSQLI_REPORT_OFF);
    // The statistics and a complete cache clearing read whole tables, so they get more time than a lookup.
    $conn = db_connect(60);

    if ($conn->connect_error) {
        error_log('Admin database connection failed: ' . $conn->connect_error);
        return null;
    }

    $conn->set_charset('utf8mb4');

    return $conn;
}

function admin_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT COUNT(*) AS found FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    return (int) ($row['found'] ?? 0) > 0;
}

function admin_single_value(mysqli $conn, string $sql): int
{
    $row = $conn->query($sql)->fetch_row();

    return (int) ($row[0] ?? 0);
}

function admin_rows(mysqli $conn, string $sql): array
{
    return $conn->query($sql)->fetch_all(MYSQLI_ASSOC);
}

/**
 * Replaces the full address of a row with the masked one, so that it never reaches the browser.
 */
function admin_hide_ip(array $row): array
{
    $row['ip_masked'] = admin_mask_ip((string) $row['ip']);
    unset($row['ip']);

    return $row;
}

function admin_mask_ip(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $parts = explode('.', $ip);
        $parts[3] = '0';
        return implode('.', $parts);
    }

    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        // The bytes have no short form, so the first 64 bits are always the first 8 bytes.
        return inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8));
    }

    return $ip;
}

function admin_truncate(string $value, int $length = 120): string
{
    return mb_strlen($value) > $length ? mb_substr($value, 0, $length) . '…' : $value;
}

function admin_handle_login(): void
{
    $config = admin_config();
    $username = trim($_POST['username'] ?? '');
    $password = (string) ($_POST['password'] ?? '');

    if ($config['username'] === '' || $config['cookie_secret'] === '') {
        admin_json(['ok' => false, 'error' => 'Yönetici hesabı ayarlanmamış. ADMIN_USERNAME ve ADMIN_COOKIE_SECRET değişkenlerini tanımla.'], 500);
    }

    $conn = admin_db();
    $attemptId = admin_record_login_attempt($conn, $config['username'], $username);
    admin_enforce_login_limit($conn, $attemptId);

    if (!admin_credentials_match($config, $username, $password)) {
        admin_json(['ok' => false, 'error' => 'Kullanıcı adı veya şifre yanlış.'], 401);
    }

    $stmt = $conn->prepare("UPDATE admin_audit_log SET action = 'login_success' WHERE audit_id = ?");
    $stmt->bind_param('i', $attemptId);
    $stmt->execute();
    $conn->close();

    admin_issue_cookie($config['username']);
    admin_json(['ok' => true]);
}

function admin_credentials_match(array $config, string $username, string $password): bool
{
    $validPassword = false;

    if ($config['password_hash'] !== '') {
        $validPassword = password_verify($password, $config['password_hash']);
    } elseif ($config['password'] !== '') {
        $validPassword = hash_equals($config['password'], $password);
    }

    return hash_equals($config['username'], $username) && $validPassword;
}

/**
 * Writes the attempt as failed before the password check, so that parallel attempts cannot pass the limit.
 * An attempt that cannot be counted is refused.
 */
function admin_record_login_attempt(mysqli $conn, string $adminUsername, string $username): int
{
    if (!admin_table_exists($conn, 'admin_audit_log')) {
        admin_json(['ok' => false, 'error' => 'admin_audit_log tablosu yok. Sunucuda php migrate.php komutunu çalıştır.'], 500);
    }

    $target = $username === '' ? null : mb_substr(valid_utf8($username), 0, 255);
    $ip = client_ip();
    $userAgent = client_user_agent();
    $stmt = $conn->prepare("INSERT INTO admin_audit_log (admin_username, action, target, ip, useragent) VALUES (?, 'login_failed', ?, ?, ?)");
    $stmt->bind_param('ssss', $adminUsername, $target, $ip, $userAgent);
    $stmt->execute();

    return $stmt->insert_id;
}

/**
 * Refuses the attempt when too many attempts failed before it. A refused attempt is deleted, so it does not extend the wait.
 */
function admin_enforce_login_limit(mysqli $conn, int $attemptId): void
{
    $limits = [[client_network(client_ip()), LOGIN_IP_LIMIT, LOGIN_IP_WINDOW_SECONDS], ['', LOGIN_TOTAL_LIMIT, LOGIN_TOTAL_WINDOW_SECONDS]];

    foreach ($limits as [$network, $limit, $seconds]) {
        $stmt = $conn->prepare("SELECT COUNT(*) FROM admin_audit_log WHERE action = 'login_failed' AND audit_id < ? AND created_at > DATE_SUB(NOW(), INTERVAL ? SECOND) AND (? = '' OR " . CLIENT_NETWORK_SQL . ' = ?)');
        $stmt->bind_param('iiss', $attemptId, $seconds, $network, $network);
        $stmt->execute();

        if ($stmt->get_result()->fetch_row()[0] >= $limit) {
            $stmt = $conn->prepare('DELETE FROM admin_audit_log WHERE audit_id = ?');
            $stmt->bind_param('i', $attemptId);
            $stmt->execute();
            header('Retry-After: ' . $seconds);
            admin_json(['ok' => false, 'error' => 'Çok fazla yanlış deneme oldu. ' . $seconds / 60 . ' dakika sonra tekrar dene.'], 429);
        }
    }
}

/**
 * Writes one audit row and tells if it was written.
 */
function admin_audit(string $action, string $target, string $details): bool
{
    $conn = admin_connect();
    $stmt = $conn?->prepare('INSERT INTO admin_audit_log (admin_username, action, target, details, ip, useragent) VALUES (?, ?, ?, ?, ?, ?)');

    if (!$stmt) {
        error_log("Audit event $action not recorded: " . ($conn?->error ?? 'no database'));
        return false;
    }

    $username = admin_env('ADMIN_USERNAME');
    $ip = client_ip();
    $userAgent = client_user_agent();
    $stmt->bind_param('ssssss', $username, $action, $target, $details, $ip, $userAgent);

    if (!$stmt->execute()) {
        error_log("Audit event $action not recorded: " . $stmt->error);
        return false;
    }

    return true;
}

function handle_admin_action(): void
{
    // Before the login, or another site could use up the login attempts of the administrator.
    if (is_foreign_origin()) {
        admin_json(['ok' => false, 'error' => 'Panel yalnızca ' . site_origin() . ' adresinden kullanılabilir.'], 403);
    }

    // A field such as domain[]=x arrives as an array, and no action expects one.
    if (array_filter($_POST, 'is_array') !== []) {
        admin_json(['ok' => false, 'error' => 'Geçersiz istek.'], 400);
    }

    $action = $_POST['action'] ?? '';

    if ($action === 'login') {
        admin_handle_login();
    }

    if ($action === 'logout') {
        admin_require_csrf();
        admin_handle_logout();
    }

    $user = admin_require_auth();
    admin_require_csrf();

    match ($action) {
        'dashboard' => admin_json(['ok' => true, 'data' => admin_dashboard_data()]),
        'logs' => admin_json(['ok' => true, 'data' => admin_logs_data($_POST)]),
        'audit_logs' => admin_json(['ok' => true, 'data' => admin_audit_logs_data()]),
        'clear_cache' => admin_json(['ok' => true, 'data' => admin_clear_cache($_POST, ['user' => $user])]),
        'rate_limits' => admin_json(['ok' => true, 'data' => admin_rate_limits_data()]),
        'settings' => admin_json(['ok' => true, 'data' => admin_settings_data() + admin_address_data()]),
        'mcp_token' => admin_json(['ok' => true, 'data' => admin_mcp_token_data()]),
        'create_mcp_token' => admin_json(['ok' => true, 'data' => admin_create_mcp_token()]),
        'revoke_mcp_token' => admin_json(['ok' => true, 'data' => admin_revoke_mcp_token()]),
        default => admin_json(['ok' => false, 'error' => 'Bilinmeyen işlem.'], 400),
    };
}

/**
 * The browser loses its cookie first, so a logout works there without a database. The audit row then ends every copy of the cookie.
 */
function admin_handle_logout(): void
{
    $session = admin_cookie_session();
    admin_clear_cookie();

    if ($session !== [] && !admin_audit('logout', $session['u'], admin_logout_details($session['nonce']))) {
        admin_json(['ok' => false, 'error' => 'Bu tarayıcıdan çıkıldı, ama oturum sunucuda kapatılamadı. Bütün oturumları kapatmak için şifreyi değiştir.'], 500);
    }

    admin_json(['ok' => true]);
}

function admin_dashboard_data(): array
{
    global $debug;

    $conn = admin_db();
    $now = $conn->query('SELECT NOW()')->fetch_row()[0];
    $hourly = admin_fill_series(admin_rows($conn, "SELECT hour AS bucket, SUM(IF(query_type = 'whois', requests, 0)) AS whois_count, SUM(IF(query_type = 'ssl', requests, 0)) AS ssl_count FROM lookup_hours WHERE hour > DATE_SUB(NOW(), INTERVAL 24 HOUR) GROUP BY bucket"), 'hour', $now);
    $daily = admin_fill_series(admin_rows($conn, "SELECT DATE(hour) AS bucket, SUM(IF(query_type = 'whois', requests, 0)) AS whois_count, SUM(IF(query_type = 'ssl', requests, 0)) AS ssl_count FROM lookup_hours WHERE hour >= DATE_SUB(CURDATE(), INTERVAL 6 DAY) GROUP BY bucket"), 'day', $now);
    $counts = [
        'whois_total' => admin_single_value($conn, "SELECT SUM(requests) FROM lookup_hours WHERE query_type = 'whois'"),
        'ssl_total' => admin_single_value($conn, "SELECT SUM(requests) FROM lookup_hours WHERE query_type = 'ssl'"),
        'whois_24h' => array_sum(array_column($hourly, 'whois_count')),
        'ssl_24h' => array_sum(array_column($hourly, 'ssl_count')),
        'whois_7d' => admin_single_value($conn, "SELECT SUM(requests) FROM lookup_hours WHERE query_type = 'whois' AND hour > DATE_SUB(NOW(), INTERVAL 7 DAY)"),
        'ssl_7d' => admin_single_value($conn, "SELECT SUM(requests) FROM lookup_hours WHERE query_type = 'ssl' AND hour > DATE_SUB(NOW(), INTERVAL 7 DAY)"),
    ];

    $cache = [
        'whois_fresh' => admin_single_value($conn, "SELECT COUNT(*) FROM whois_response WHERE created_at > DATE_SUB(NOW(), INTERVAL 12 HOUR) AND ExpiryDate NOT IN ('', '404')"),
        'whois_stale' => admin_single_value($conn, 'SELECT COUNT(*) FROM whois_response WHERE created_at <= DATE_SUB(NOW(), INTERVAL 12 HOUR)'),
        'ssl_fresh' => admin_single_value($conn, 'SELECT COUNT(*) FROM ssl_response WHERE created_at > DATE_SUB(NOW(), INTERVAL 6 HOUR)'),
        'ssl_stale' => admin_single_value($conn, 'SELECT COUNT(*) FROM ssl_response WHERE created_at <= DATE_SUB(NOW(), INTERVAL 6 HOUR)'),
    ];

    $topDomains = admin_rows($conn, 'SELECT domain, requests, latest_at FROM lookup_domains ORDER BY requests DESC, latest_at DESC LIMIT 20');
    $recentLogs = admin_log_rows($conn, 20);
    $tableSizes = admin_table_sizes($conn);
    $invalid = admin_invalid_counts($conn);
    $health = [
        'db_server' => $conn->server_info,
        'php_version' => PHP_VERSION,
        'debug' => (bool) $debug,
        'extensions' => [
            'mysqli' => extension_loaded('mysqli'),
            'curl' => extension_loaded('curl'),
            'intl' => extension_loaded('intl'),
            'openssl' => extension_loaded('openssl'),
            'mbstring' => extension_loaded('mbstring'),
        ],
    ];
    $exactMetrics = admin_table_exists($conn, 'query_event_log') ? admin_exact_metrics($conn) : null;

    $conn->close();

    return compact('counts', 'cache', 'hourly', 'daily', 'topDomains', 'recentLogs', 'tableSizes', 'invalid', 'health', 'exactMetrics');
}

/**
 * Adds the hours or days without a lookup. $now is the database time, because PHP can run in another time zone.
 */
function admin_fill_series(array $rows, string $unit, string $now): array
{
    // The time has no zone here. UTC has no clock change that could skip an hour.
    $now = new DateTimeImmutable($now, new DateTimeZone('UTC'));
    $map = [];

    foreach ($rows as $row) {
        $map[$row['bucket']] = [
            'bucket' => $row['bucket'],
            'whois_count' => (int) $row['whois_count'],
            'ssl_count' => (int) $row['ssl_count'],
        ];
    }

    $items = [];
    $count = $unit === 'hour' ? 24 : 7;

    for ($i = $count - 1; $i >= 0; $i--) {
        $bucket = $now->modify("-$i $unit")->format($unit === 'hour' ? 'Y-m-d H:00:00' : 'Y-m-d');
        $items[] = $map[$bucket] ?? ['bucket' => $bucket, 'whois_count' => 0, 'ssl_count' => 0];
    }

    return $items;
}

/**
 * Counts the cached rows with a missing field. One query reads each table once.
 */
function admin_invalid_counts(mysqli $conn): array
{
    $whois = admin_rows($conn, "SELECT SUM(COALESCE(ExpiryDate, '') IN ('', '404')) AS whois_expiry_missing, SUM(COALESCE(CreationDate, '') IN ('', '404')) AS whois_creation_missing, SUM(COALESCE(SponsoringRegistrar, '') IN ('', '404')) AS whois_registrar_missing FROM whois_response")[0];
    $ssl = admin_rows($conn, "SELECT SUM(COALESCE(valid_to_timestamp, '') = '' OR valid_to_timestamp REGEXP '[^0-9]') AS ssl_valid_to_missing, SUM(COALESCE(issuer, '') = '') AS ssl_issuer_missing FROM ssl_response")[0];

    return array_map('intval', $whois + $ssl);
}

/**
 * Returns the newest rows of one or both lookup logs. An empty domain or IP address matches every row.
 */
function admin_log_rows(mysqli $conn, int $limit, string $type = 'all', string $domain = '', string $ip = '', string $dateFrom = '1000-01-01 00:00:00', string $dateTo = '9999-12-31 23:59:59'): array
{
    $names = $domain === '' ? null : admin_count_names($conn, $domain);

    if ($names === 0) {
        return [];
    }

    // The filter sees only masked addresses. Otherwise a caller could find the hidden part by trying all its values.
    [$fullIp, $ipPart] = filter_var($ip, FILTER_VALIDATE_IP) ? [admin_mask_ip($ip), ''] : ['', $ip];
    $values = [$type, $domain, $domain, $dateFrom, $dateTo, $fullIp, $fullIp, $ipPart, $ipPart, $limit];

    $stmt = $conn->prepare($names !== null && $names <= ADMIN_DOMAIN_MATCHES ? ADMIN_LOGS_BY_NAME_SQL : ADMIN_LOGS_SQL);
    $stmt->bind_param('sssssssssisssssssssii', ...[...$values, ...$values, $limit]);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    foreach ($rows as &$row) {
        $row = admin_hide_ip($row);
        $row['useragent'] = admin_truncate((string) $row['useragent']);
    }

    return $rows;
}

function admin_table_sizes(mysqli $conn): array
{
    // MySQL returns the names of these columns in capitals, so each one needs its alias.
    return admin_rows($conn, 'SELECT table_name AS table_name, table_rows AS table_rows, ROUND((data_length + index_length) / 1024 / 1024, 2) AS size_mb, ROUND(index_length / 1024 / 1024, 2) AS index_mb, auto_increment AS auto_increment FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name');
}

function admin_exact_metrics(mysqli $conn): array
{
    return [
        'cache_hit_24h' => admin_rows($conn, "SELECT query_type, COUNT(*) AS total FROM query_event_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND cache_status = 'hit' GROUP BY query_type"),
        'fresh_24h' => admin_rows($conn, "SELECT query_type, COUNT(*) AS total FROM query_event_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND cache_status = 'fresh' GROUP BY query_type"),
        'errors_24h' => admin_rows($conn, "SELECT query_type, result_status, COUNT(*) AS total FROM query_event_log WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND result_status NOT IN ('success', 'pending') GROUP BY query_type, result_status ORDER BY total DESC"),
    ];
}

/**
 * Searches the lookup logs. $filters can hold type, limit, domain, ip, date_from and date_to.
 */
function admin_logs_data(array $filters): array
{
    $conn = admin_db();
    $type = $filters['type'] ?? 'all';
    $limit = max(1, min(100, (int) ($filters['limit'] ?? 50)));

    if (!in_array($type, ['all', 'whois', 'ssl'], true)) {
        throw new AdminError('Geçersiz sorgu türü.', 400);
    }

    $dateFrom = admin_filter_date($filters['date_from'] ?? '', '1000-01-01') . ' 00:00:00';
    $dateTo = admin_filter_date($filters['date_to'] ?? '', '9999-12-31') . ' 23:59:59';

    $rows = admin_log_rows($conn, $limit, $type, trim($filters['domain'] ?? ''), trim($filters['ip'] ?? ''), $dateFrom, $dateTo);
    $conn->close();

    return ['rows' => $rows];
}

/**
 * Counts the names that hold $part. It stops at one more than ADMIN_DOMAIN_MATCHES.
 */
function admin_count_names(mysqli $conn, string $part): int
{
    $limit = ADMIN_DOMAIN_MATCHES + 1;
    $stmt = $conn->prepare("SELECT domain FROM lookup_domains WHERE domain LIKE CONCAT('%', ?, '%') LIMIT ?");
    $stmt->bind_param('si', $part, $limit);
    $stmt->execute();

    return $stmt->get_result()->num_rows;
}

/**
 * Returns the date of a filter, or the default when the filter is empty.
 */
function admin_filter_date(string $date, string $default): string
{
    $date = trim($date);

    if ($date === '') {
        return $default;
    }

    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $part) || !checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
        throw new AdminError('Geçersiz tarih. Örnek: 2026-01-31.', 400);
    }

    return $date;
}

function admin_audit_logs_data(): array
{
    $conn = admin_db();

    if (!admin_table_exists($conn, 'admin_audit_log')) {
        $conn->close();
        return ['rows' => [], 'enabled' => false];
    }

    $rows = admin_rows($conn, 'SELECT audit_id, admin_username, action, target, details, ip, useragent, created_at FROM admin_audit_log ORDER BY audit_id DESC LIMIT 100');
    $conn->close();

    foreach ($rows as &$row) {
        $row = admin_hide_ip($row);
        $row['useragent'] = admin_truncate((string) $row['useragent']);
    }

    return ['rows' => $rows, 'enabled' => true];
}

/**
 * Moves the WHOIS rows to the archive.
 */
function admin_clear_whois_cache(mysqli $conn, string $mode, string $domain): int
{
    [$condition, $params] = [
        'stale' => ['created_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)', [WHOIS_CACHE_HOURS]],
        'domain' => ['domainCode = ?', [$domain]],
        'all' => ['1 = 1', []],
    ][$mode];
    $cleared = 0;

    do {
        $moved = archive_whois_rows($conn, $condition, $params);
        $cleared += $moved;
    } while ($moved === CLEANUP_BATCH);

    return $cleared;
}

function admin_clear_ssl_cache(mysqli $conn, string $mode, string $domain): int
{
    [$sql, $params] = [
        'stale' => ['DELETE FROM ssl_response WHERE created_at <= DATE_SUB(NOW(), INTERVAL ? HOUR)', [SSL_CACHE_HOURS]],
        'domain' => ['DELETE FROM ssl_response WHERE domain = ?', [$domain]],
        'all' => ['DELETE FROM ssl_response', []],
    ][$mode];
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);

    return $stmt->affected_rows;
}

function admin_validate_cache_request(string $mode, string $type, string $domain, string $confirmation): void
{
    if (!in_array($mode, ['stale', 'domain', 'all'], true) || !in_array($type, ['whois', 'ssl', 'both'], true)) {
        throw new AdminError('Geçersiz cache seçimi.', 400);
    }

    if ($mode === 'all' && $confirmation !== CACHE_CLEAR_CONFIRMATION) {
        throw new AdminError('Hepsini temizlemek için onay kutusuna ' . CACHE_CLEAR_CONFIRMATION . ' yaz.', 400);
    }

    if ($mode === 'domain' && !preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9][a-z0-9-]{0,61}[a-z0-9]$/', $domain)) {
        throw new AdminError('Alan adı geçersiz. Örneğin example.com yaz.', 400);
    }
}

/**
 * Clears the cache. $request can hold mode, cache_type, domain and confirmation; $source goes into the audit row.
 */
function admin_clear_cache(array $request, array $source): array
{
    $mode = $request['mode'] ?? '';
    $type = $request['cache_type'] ?? 'both';
    $domain = trim($request['domain'] ?? '');
    // Both spellings of an international name have the same ASCII form.
    $domain = $domain === '' ? '' : (string) idn_to_ascii($domain);
    admin_validate_cache_request($mode, $type, $domain, $request['confirmation'] ?? '');

    $conn = admin_db();

    // Both tables or none, so that an error answer means that nothing was cleared.
    $conn->begin_transaction();
    $cleared = [
        'whois' => $type === 'ssl' ? 0 : admin_clear_whois_cache($conn, $mode, $domain),
        'ssl' => $type === 'whois' ? 0 : admin_clear_ssl_cache($conn, $mode, $domain),
    ];
    $conn->commit();
    $conn->close();
    admin_audit('clear_cache', $mode, json_encode(['type' => $type, 'domain' => $domain, 'cleared' => $cleared] + $source, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return ['cleared' => $cleared];
}

function admin_rate_limits_data(): array
{
    $conn = admin_db();
    $windows = ['10m' => 10, '1h' => 60, '24h' => 1440];
    $data = [];

    if (!admin_table_exists($conn, 'query_event_log')) {
        return ['windows' => [], 'enabled' => false];
    }

    // Only this table also holds the lookups that failed or found no record.
    $stmt = $conn->prepare("SELECT ip, COUNT(*) AS requests, COUNT(DISTINCT domain) AS domains FROM query_event_log WHERE query_type IN ('whois', 'ssl') AND created_at >= DATE_SUB(NOW(), INTERVAL ? MINUTE) GROUP BY ip ORDER BY requests DESC LIMIT 20");

    foreach ($windows as $key => $minutes) {
        $stmt->bind_param('i', $minutes);
        $stmt->execute();
        $data[$key] = array_map('admin_hide_ip', $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
    }

    $conn->close();

    return ['windows' => $data, 'enabled' => true];
}

function admin_settings_data(): array
{
    global $site_url, $db_host, $db_user, $db_name, $debug, $trusted_proxies;

    $config = admin_config();

    return [
        'site_url' => $site_url,
        'debug' => (bool) $debug,
        'db_host' => $db_host,
        'db_user' => $db_user,
        'db_name' => $db_name,
        'php_version' => PHP_VERSION,
        'whois_cache_hours' => WHOIS_CACHE_HOURS,
        'ssl_cache_hours' => SSL_CACHE_HOURS,
        'admin_cookie_ttl_days' => round($config['cookie_ttl'] / 86400, 2),
        'admin_password_hash_configured' => $config['password_hash'] !== '',
        'admin_password_debug_fallback_configured' => $config['password'] !== '',
        'admin_cookie_secret_configured' => $config['cookie_secret'] !== '',
        'trusted_proxies_configured' => $trusted_proxies !== [],
        'extensions' => [
            'mysqli' => extension_loaded('mysqli'),
            'curl' => extension_loaded('curl'),
            'intl' => extension_loaded('intl'),
            'openssl' => extension_loaded('openssl'),
            'mbstring' => extension_loaded('mbstring'),
        ],
    ];
}

/**
 * Shows how the server sees the administrator, so that a wrong TRUSTED_PROXIES is visible. Not for the MCP server, which masks addresses.
 */
function admin_address_data(): array
{
    global $trusted_proxies;

    return [
        'trusted_proxies' => array_values($trusted_proxies),
        'connection_ip' => $_SERVER['REMOTE_ADDR'] ?? '',
        'visitor_ip' => client_ip(),
    ];
}

/**
 * Returns the stored token record of the admin MCP server, or null when there is no token.
 */
function admin_mcp_token_record(mysqli $conn): ?array
{
    return admin_table_exists($conn, 'admin_mcp_token') ? $conn->query('SELECT token_hash, created_at FROM admin_mcp_token')->fetch_assoc() : null;
}

function admin_mcp_token_data(): array
{
    global $site_url;

    $conn = admin_db();
    $record = admin_mcp_token_record($conn);

    return ['address' => $site_url . '/mcp/admin', 'enabled' => admin_table_exists($conn, 'admin_mcp_token'), 'created_at' => $record['created_at'] ?? null];
}

/**
 * Makes a new token, which replaces the old one. This answer is the only place that ever holds the token.
 */
function admin_create_mcp_token(): array
{
    $token = bin2hex(random_bytes(32));
    $hash = hash('sha256', $token);
    $conn = admin_db();
    $conn->begin_transaction();
    $stmt = $conn->prepare('INSERT INTO admin_mcp_token (token_id, token_hash) VALUES (1, ?) ON DUPLICATE KEY UPDATE token_hash = VALUES(token_hash), created_at = NOW()');
    $stmt->bind_param('s', $hash);
    $stmt->execute();
    // MariaDB counts a replaced row as 2.
    admin_commit_mcp_token($conn, $stmt->affected_rows > 1 ? 'renew_mcp_token' : 'create_mcp_token');

    return ['token' => $token];
}

function admin_revoke_mcp_token(): array
{
    $conn = admin_db();
    $conn->begin_transaction();
    $conn->query('DELETE FROM admin_mcp_token');

    if ($conn->affected_rows === 0) {
        throw new AdminError('İptal edilecek token yok.', 404);
    }

    admin_commit_mcp_token($conn, 'revoke_mcp_token');

    return [];
}

/**
 * Keeps a token change only when the audit log has it.
 */
function admin_commit_mcp_token(mysqli $conn, string $action): void
{
    if (!admin_audit($action, '', '{}') || !$conn->commit()) {
        throw new AdminError('Değişiklik kaydedilemedi, token aynı kaldı.', 500);
    }
}

/**
 * Returns the address of a static file. It changes with the file, so a browser never shows an old version.
 */
function admin_asset_url(string $path): string
{
    global $site_url;

    return e($site_url . $path . '?v=' . filemtime(__DIR__ . $path));
}

function render_admin_menu(): void
{
    ?>
        <ul>
          <li><a href="#ozet">Özet</a></li>
          <li><a href="#kayitlar">Sorgu kayıtları</a></li>
          <li><a href="#islemler">Yönetici işlemleri</a></li>
          <li><a href="#cache">Cache</a></li>
          <li><a href="#yogunluk">IP yoğunluğu</a></li>
          <li><a href="#mcp">MCP</a></li>
          <li><a href="#ayarlar">Ayarlar</a></li>
        </ul>
    <?php
}

function render_admin_page(?string $currentAdmin): void
{
    $isAuthenticated = $currentAdmin !== null;
    $csrfToken = $isAuthenticated ? admin_csrf_token() : '';
    // The ticker and the footer say the same as on the public pages.
    $texts = require __DIR__ . '/lang-tr.php';
    ?>
<!DOCTYPE html>
<html lang="tr"<?php echo theme_attribute(); ?>>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Hermes Admin</title>
  <meta name="robots" content="noindex,nofollow">
<?php render_theme_colors(); ?>
  <link rel="apple-touch-icon" sizes="180x180" href="<?php echo admin_asset_url('/images/apple-touch-icon.png'); ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo admin_asset_url('/images/favicon-32x32.png'); ?>">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo admin_asset_url('/images/favicon-16x16.png'); ?>">
  <link rel="shortcut icon" href="<?php echo admin_asset_url('/images/favicon.ico'); ?>">
  <link rel="stylesheet" href="<?php echo admin_asset_url('/css/retro.css'); ?>">
  <script src="<?php echo admin_asset_url('/js/theme.js'); ?>" defer></script>
</head>
<body>
<div class="portal">
  <header class="site-head">
    <a class="logo" href="/admin.php">Hermes Admin</a>
<?php render_theme_button($texts['theme_button']); ?>
    <?php if ($isAuthenticated): ?>
      <button id="logout-btn" class="btn" type="button">Çıkış yap</button>
      <details class="menu">
        <summary class="btn">Menü</summary>
        <nav aria-label="Mobil menü"><?php render_admin_menu(); ?></nav>
      </details>
    <?php endif; ?>
  </header>
<?php render_ticker($texts['ticker'], $texts['ticker_items']); ?>

  <?php if (!$isAuthenticated): ?>
    <main class="inner">
      <form id="login-form" class="card narrow" method="post">
        <h1 class="card-head on-blue">Yönetici girişi</h1>
        <div class="form-table">
          <div><label for="username">Kullanıcı adı</label><div class="cell"><input class="input" id="username" name="username" autocomplete="username" required></div></div>
          <div><label for="password">Şifre</label><div class="cell"><input class="input" id="password" name="password" type="password" autocomplete="current-password" required></div></div>
        </div>
        <div class="form-actions">
          <button class="btn btn-primary" type="submit">Giriş yap</button>
          <p id="login-message" class="error" role="alert"></p>
        </div>
      </form>
    </main>
  <?php else: ?>
    <nav class="site-nav" aria-label="Ana menü"><?php render_admin_menu(); ?></nav>
    <main class="inner stack">
      <p id="status-message" class="error" role="alert"></p>
      <section id="panel-ozet" class="panel"><h1 class="visually-hidden">Özet</h1><div id="dashboard-content" class="stack"><p class="muted">Yükleniyor...</p></div></section>
      <section id="panel-kayitlar" class="panel stack" hidden>
        <form id="logs-form" class="card">
          <h1 class="card-head on-blue">Sorgu kayıtlarında ara</h1>
          <div class="form-table">
            <div><label for="log-type">Sorgu türü</label><div class="cell"><select class="input" id="log-type" name="type"><option value="all">Hepsi</option><option value="whois">WHOIS</option><option value="ssl">SSL</option></select></div></div>
            <div><label for="log-domain">Alan adı</label><div class="cell"><input class="input" id="log-domain" name="domain"></div></div>
            <div><label for="log-ip">IP adresi</label><div class="cell"><input class="input" id="log-ip" name="ip"></div></div>
            <div><label for="log-from">Başlangıç tarihi</label><div class="cell"><input class="input" id="log-from" name="date_from" type="date"></div></div>
            <div><label for="log-to">Bitiş tarihi</label><div class="cell"><input class="input" id="log-to" name="date_to" type="date"></div></div>
            <div><label for="log-limit">En çok satır</label><div class="cell"><select class="input" id="log-limit" name="limit"><option>25</option><option selected>50</option><option>100</option></select></div></div>
          </div>
          <div class="form-actions"><button class="btn btn-primary" type="submit">Kayıtlarda ara</button></div>
        </form>
        <div id="logs-content"></div>
      </section>
      <section id="panel-islemler" class="panel" hidden><h1 class="visually-hidden">Yönetici işlemleri</h1><div id="audit-content"><p class="muted">Yükleniyor...</p></div></section>
      <section id="panel-cache" class="panel" hidden>
        <form id="cache-form" class="card">
          <h1 class="card-head on-blue">Cache temizleme</h1>
          <div class="form-table">
            <div><label for="cache-mode">Temizlenecek kayıtlar</label><div class="cell"><select class="input" id="cache-mode" name="mode"><option value="stale">Süresi dolanlar</option><option value="domain">Tek alan adı</option><option value="all">Hepsi</option></select></div></div>
            <div><label for="cache-type">Sorgu türü</label><div class="cell"><select class="input" id="cache-type" name="cache_type"><option value="both">WHOIS ve SSL</option><option value="whois">WHOIS</option><option value="ssl">SSL</option></select></div></div>
            <div data-mode="domain" hidden><label for="cache-domain">Alan adı</label><div class="cell"><input class="input" id="cache-domain" name="domain" placeholder="example.com"></div></div>
            <div data-mode="all" hidden><label for="cache-confirmation">Onay için <?php echo e(CACHE_CLEAR_CONFIRMATION); ?> yaz</label><div class="cell"><input class="input" id="cache-confirmation" name="confirmation" autocomplete="off"></div></div>
          </div>
          <div class="form-actions">
            <button class="btn btn-danger" type="submit">Cache'i temizle</button>
            <p id="cache-content" role="status"></p>
          </div>
        </form>
      </section>
      <section id="panel-yogunluk" class="panel" hidden><h1 class="visually-hidden">IP yoğunluğu</h1><div id="rates-content" class="split"><p class="muted">Yükleniyor...</p></div></section>
      <section id="panel-mcp" class="panel narrow" hidden><h1 class="visually-hidden">MCP</h1><div id="mcp-content"><p class="muted">Yükleniyor...</p></div></section>
      <section id="panel-ayarlar" class="panel" hidden><h1 class="visually-hidden">Ayarlar</h1><div id="settings-content"><p class="muted">Yükleniyor...</p></div></section>
    </main>
  <?php endif; ?>

  <footer class="site-foot">
    <p><?php echo e($texts['credit']); ?></p>
    <p><?php echo e($texts['version'] . ' ' . APP_VERSION); ?></p>
  </footer>
</div>

<script>
const ADMIN_CSRF = <?php echo json_encode($csrfToken, JSON_UNESCAPED_SLASHES); ?>;
const IS_AUTHENTICATED = <?php echo $isAuthenticated ? 'true' : 'false'; ?>;
const escapeHtml = (value) => String(value ?? '').replace(/[&<>'"]/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' }[char]));

async function api(action, data = {}) {
  const body = new URLSearchParams({ action, csrf_token: ADMIN_CSRF, ...data });
  const payload = await fetch('/admin.php', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body })
    .then((response) => response.json())
    .catch(() => { throw new Error('Sunucudan yanıt alınamadı. Biraz sonra tekrar dene.'); });
  if (!payload.ok) throw new Error(payload.error);
  return payload.data ?? payload;
}

function showError(error) {
  document.getElementById('status-message').textContent = error.message;
}

const formatDate = (value) => String(value ?? '').replace(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}:\d{2}):\d{2}$/, '$3.$2.$1 $4');
const formatNumber = (value) => Number(value ?? 0).toLocaleString('tr-TR');
const formatFlag = (value) => (value ? 'Var' : 'Yok');
const formatType = (value) => value.toUpperCase();

const text = (label, value) => ({ label, value });
const number = (label, value) => ({ label, value: (row) => formatNumber(value(row)), kind: 'num' });
const time = (label, value) => ({ label, value: (row) => formatDate(value(row)), kind: 'time' });
const minor = (column) => ({ ...column, kind: `${column.kind ?? ''} is-minor` });

function card(title, body, isFlush = true) {
  return `<section class="card"><h2 class="card-head">${escapeHtml(title)}</h2><div class="card-body${isFlush ? ' is-flush' : ''}">${body}</div></section>`;
}

function table(title, columns, rows) {
  if (rows.length === 0) return card(title, '<p class="muted">Kayıt yok.</p>', false);
  const cells = (tag, content) => columns.map((column) => `<${tag} class="${column.kind ?? ''}">${escapeHtml(content(column))}</${tag}>`).join('');
  return card(title, `<div class="table-wrap" tabindex="0"><table><thead><tr>${cells('th', (column) => column.label)}</tr></thead><tbody>${rows.map((row) => `<tr>${cells('td', (column) => column.value(row))}</tr>`).join('')}</tbody></table></div>`);
}

function details(title, rows) {
  return card(title, `<dl class="form-table">${rows.map(([label, value]) => `<div><dt>${escapeHtml(label)}</dt><dd>${escapeHtml(value)}</dd></div>`).join('')}</dl>`);
}

function stats(title, items) {
  return card(title, `<ul class="stat-list">${items.map(([label, value]) => `<li>${escapeHtml(label)}: <b>${formatNumber(value)}</b></li>`).join('')}</ul>`, false);
}

function bars(title, series, formatBucket) {
  const total = (item) => Number(item.whois_count) + Number(item.ssl_count);
  const max = Math.max(1, ...series.map(total));
  return card(title, `<ul class="bar-list">${series.map((item) => `<li><span>${escapeHtml(formatBucket(item.bucket))}</span><span class="bar-track"><span class="bar-fill" style="width:${(total(item) / max) * 100}%"></span></span><span class="bar-value">${formatNumber(total(item))}</span></li>`).join('')}</ul>`, false);
}

const NO_EVENT_TABLE = '<p class="error">query_event_log tablosu yok. Sunucuda php migrate.php komutunu çalıştır.</p>';
const RESULT_LABELS = { unregistered: 'boşta', invalid_domain: 'geçersiz alan adı', upstream_error: 'sunucu hatası', ssl_error: 'bağlantı hatası', rate_limited: 'sınır aşıldı' };

function results(metrics) {
  const title = 'Sorgu sonuçları, son 24 saat';
  if (!metrics) return card(title, NO_EVENT_TABLE, false);
  const rows = (items, label) => items.map((item) => [`${formatType(item.query_type)}, ${label(item)}`, item.total]);
  return stats(title, [
    ...rows(metrics.fresh_24h, () => 'yeni sorgu'),
    ...rows(metrics.cache_hit_24h, () => 'cache\'ten'),
    ...rows(metrics.errors_24h, (item) => RESULT_LABELS[item.result_status])
  ]);
}

async function loadDashboard() {
  const { counts, cache, invalid, health, hourly, daily, topDomains, recentLogs, tableSizes, exactMetrics } = await api('dashboard');
  document.getElementById('dashboard-content').innerHTML = `
    <div class="split">
      <div class="stack">
        ${stats('Sorgu sayısı', [['WHOIS, son 24 saat', counts.whois_24h], ['SSL, son 24 saat', counts.ssl_24h], ['WHOIS, son 7 gün', counts.whois_7d], ['SSL, son 7 gün', counts.ssl_7d], ['WHOIS, toplam', counts.whois_total], ['SSL, toplam', counts.ssl_total]])}
        ${results(exactMetrics)}
        ${bars('Son 24 saat', hourly, (bucket) => bucket.slice(11, 16))}
      </div>
      <div class="stack">
        ${stats('Cache kayıtları', [['WHOIS, geçerli', cache.whois_fresh], ['WHOIS, süresi dolmuş', cache.whois_stale], ['SSL, geçerli', cache.ssl_fresh], ['SSL, süresi dolmuş', cache.ssl_stale]])}
        ${bars('Son 7 gün', daily, (bucket) => `${bucket.slice(8, 10)}.${bucket.slice(5, 7)}`)}
        ${stats('Eksik alanı olan cache kayıtları', [['WHOIS, bitiş tarihi yok', invalid.whois_expiry_missing], ['WHOIS, kayıt tarihi yok', invalid.whois_creation_missing], ['WHOIS, kayıt firması yok', invalid.whois_registrar_missing], ['SSL, bitiş tarihi yok', invalid.ssl_valid_to_missing], ['SSL, veren yok', invalid.ssl_issuer_missing]])}
      </div>
    </div>
    <div class="split">
      ${table('En çok sorgulanan alan adları', [text('Alan adı', (row) => row.domain), number('Sorgu', (row) => row.requests), minor(time('Son sorgu', (row) => row.latest_at))], topDomains)}
      ${table('Son sorgular', [text('Tür', (row) => formatType(row.type)), text('Alan adı', (row) => row.domain), minor(text('IP', (row) => row.ip_masked)), time('Zaman', (row) => row.created_at)], recentLogs)}
    </div>
    ${details('Sistem durumu', [['Veritabanı', health.db_server], ['PHP', health.php_version], ['DEBUG', health.debug ? 'Açık' : 'Kapalı'], ...Object.entries(health.extensions).map(([name, isLoaded]) => [name, formatFlag(isLoaded)])])}
    ${table('Tablo boyutları', [text('Tablo', (row) => row.table_name), number('Satır', (row) => row.table_rows), number('Boyut (MB)', (row) => row.size_mb), minor(number('Index (MB)', (row) => row.index_mb)), minor(number('Sıradaki ID', (row) => row.auto_increment))], tableSizes)}`;
}

async function loadLogs() {
  const form = document.getElementById('logs-form');
  const result = await api('logs', Object.fromEntries(new FormData(form).entries()));
  document.getElementById('logs-content').innerHTML = table('Bulunan kayıtlar', [text('Tür', (row) => formatType(row.type)), text('Alan adı', (row) => row.domain), text('IP', (row) => row.ip_masked), minor(text('Tarayıcı', (row) => row.useragent)), time('Zaman', (row) => row.created_at)], result.rows);
}

const AUDIT_ACTIONS = { login_success: 'Giriş yaptı', login_failed: 'Giriş başarısız', logout: 'Çıkış yaptı', clear_cache: 'Cache temizledi', create_mcp_token: 'MCP token\'ı oluşturdu', renew_mcp_token: 'MCP token\'ını yeniledi', revoke_mcp_token: 'MCP token\'ını iptal etti' };

const CLEAR_MODES = { stale: 'Süresi dolanlar', all: 'Hepsi' };

function auditTarget(row) {
  if (row.action !== 'clear_cache') return row.target;
  const details = JSON.parse(row.details);
  // Older rows hold the counts under another name.
  const counts = details.cleared ?? details.deleted;
  const types = details.type === 'both' ? ['whois', 'ssl'] : [details.type];
  const source = details.source === 'mcp' ? ' (MCP ile)' : '';
  return `${CLEAR_MODES[row.target] ?? details.domain}: ${types.map((type) => `${formatNumber(counts[type])} ${formatType(type)}`).join(', ')}${source}`;
}

async function loadAudit() {
  const result = await api('audit_logs');
  document.getElementById('audit-content').innerHTML = result.enabled
    ? table('Yönetici işlemleri', [text('Kullanıcı', (row) => row.admin_username), text('İşlem', (row) => AUDIT_ACTIONS[row.action] ?? row.action), minor(text('Hedef', auditTarget)), minor(text('IP', (row) => row.ip_masked)), time('Zaman', (row) => row.created_at)], result.rows)
    : '<p class="error">admin_audit_log tablosu yok. Sunucuda php migrate.php komutunu çalıştır.</p>';
}

const RATE_WINDOWS = { '10m': 'Son 10 dakika', '1h': 'Son 1 saat', '24h': 'Son 24 saat' };

async function loadRates() {
  const result = await api('rate_limits');
  document.getElementById('rates-content').innerHTML = result.enabled
    ? Object.entries(result.windows).map(([key, rows]) =>
      table(RATE_WINDOWS[key], [text('IP', (row) => row.ip_masked), number('Sorgu', (row) => row.requests), number('Alan adı', (row) => row.domains)], rows)).join('')
    : NO_EVENT_TABLE;
}

// The token exists only in the answer of its creation, so a reload hides it for good.
function showMcpToken({ address, enabled, created_at: createdAt }, token = '') {
  const body = enabled
    ? `<dl class="form-table">
        <div><dt>Adres</dt><dd>${escapeHtml(address)}</dd></div>
        <div><dt>Token</dt><dd>${createdAt ? `Var, ${escapeHtml(formatDate(createdAt))} tarihinde oluşturuldu` : 'Yok, sunucu kapalı'}</dd></div>
      </dl>
      ${token ? `<div class="card-body stack"><p><b>Token'ı şimdi kopyala. Bu sayfadan çıkınca bir daha gösterilmez.</b></p><div class="code"><pre tabindex="0" id="mcp-token">${escapeHtml(token)}</pre><button class="btn" type="button" data-mcp="copy">Kopyala</button></div></div>` : ''}
      <div class="form-actions">
        <button class="btn btn-primary" type="button" data-mcp="${createdAt ? 'renew' : 'create'}">${createdAt ? 'Token\'ı yenile' : 'Token oluştur'}</button>
        ${createdAt ? '<button class="btn btn-danger" type="button" data-mcp="revoke">Token\'ı iptal et</button>' : ''}
      </div>`
    : '<p class="card-body error">admin_mcp_token tablosu yok. Sunucuda php migrate.php komutunu çalıştır.</p>';
  document.getElementById('mcp-content').innerHTML = `<section class="card"><h2 class="card-head on-blue">Admin MCP sunucusu</h2>${body}</section>`;
}

async function loadMcp() {
  showMcpToken(await api('mcp_token'));
}

const MCP_ACTIONS = {
  async renew() {
    if (window.confirm('Eski token hemen geçersiz olur. Yenilensin mi?')) await MCP_ACTIONS.create();
  },
  async create() {
    const { token } = await api('create_mcp_token');
    showMcpToken(await api('mcp_token'), token);
  },
  async revoke() {
    if (!window.confirm('Bu token\'ı kullanan istemcilerin bağlantısı kesilir. İptal edilsin mi?')) return;
    await api('revoke_mcp_token');
    await loadMcp();
  },
  async copy(button) {
    const token = document.getElementById('mcp-token');
    try {
      await navigator.clipboard.writeText(token.textContent);
      button.textContent = 'Kopyalandı';
    } catch (error) {
      // The browser refused the clipboard, so the administrator only has to press the copy keys.
      window.getSelection().selectAllChildren(token);
      button.textContent = 'Seçildi';
    }
  }
};

async function loadSettings() {
  const settings = await api('settings');
  document.getElementById('settings-content').innerHTML = details('Ayarlar', [
    ['Site adresi', settings.site_url],
    ['DEBUG', settings.debug ? 'Açık' : 'Kapalı'],
    ['Veritabanı sunucusu', settings.db_host],
    ['Veritabanı kullanıcısı', settings.db_user],
    ['Veritabanı adı', settings.db_name],
    ['PHP', settings.php_version],
    ['WHOIS cache süresi', `${settings.whois_cache_hours} saat`],
    ['SSL cache süresi', `${settings.ssl_cache_hours} saat`],
    ['Oturum süresi', `${formatNumber(settings.admin_cookie_ttl_days)} gün`],
    ['ADMIN_PASSWORD_HASH', formatFlag(settings.admin_password_hash_configured)],
    ['ADMIN_PASSWORD', formatFlag(settings.admin_password_debug_fallback_configured)],
    ['ADMIN_COOKIE_SECRET', formatFlag(settings.admin_cookie_secret_configured)],
    ['TRUSTED_PROXIES', settings.trusted_proxies.join(', ') || 'Yok'],
    ['Sunucuya bağlanan adres', settings.connection_ip],
    ['Senin IP adresin', settings.visitor_ip],
    ...Object.entries(settings.extensions).map(([name, isLoaded]) => [name, formatFlag(isLoaded)]),
  ]);
}

const PANELS = { ozet: loadDashboard, kayitlar: loadLogs, islemler: loadAudit, cache: null, yogunluk: loadRates, mcp: loadMcp, ayarlar: loadSettings };

// The panel name is in the URL hash, so a panel survives a reload and can be bookmarked.
async function openPanel() {
  const hash = window.location.hash.slice(1);
  const name = Object.hasOwn(PANELS, hash) ? hash : 'ozet';
  document.getElementById('status-message').textContent = '';
  document.querySelector('.menu').open = false;
  document.querySelectorAll('.panel').forEach((panel) => { panel.hidden = panel.id !== `panel-${name}`; });
  document.querySelectorAll('.site-nav a, .menu a').forEach((link) => {
    if (link.hash === `#${name}`) link.setAttribute('aria-current', 'page');
    else link.removeAttribute('aria-current');
  });
  try {
    await PANELS[name]?.();
  } catch (error) {
    showError(error);
  }
}

function updateCacheForm() {
  const mode = document.getElementById('cache-mode').value;
  document.querySelectorAll('[data-mode]').forEach((row) => { row.hidden = row.dataset.mode !== mode; });
}

if (document.getElementById('login-form')) {
  document.getElementById('login-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const message = document.getElementById('login-message');
    try {
      const form = new FormData(event.target);
      await api('login', Object.fromEntries(form.entries()));
      window.location.reload();
    } catch (error) {
      message.textContent = error.message;
    }
  });
}

if (IS_AUTHENTICATED) {
  document.getElementById('logout-btn').addEventListener('click', () => {
    api('logout').then(() => window.location.reload()).catch(showError);
  });
  document.getElementById('logs-form').addEventListener('submit', (event) => {
    event.preventDefault();
    openPanel();
  });
  document.getElementById('cache-mode').addEventListener('change', updateCacheForm);
  document.getElementById('cache-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const message = document.getElementById('cache-content');
    message.textContent = '';
    document.getElementById('status-message').textContent = '';
    try {
      const { cleared } = await api('clear_cache', Object.fromEntries(new FormData(event.target).entries()));
      message.textContent = `${formatNumber(cleared.whois)} WHOIS kaydı arşive taşındı, ${formatNumber(cleared.ssl)} SSL kaydı silindi.`;
    } catch (error) {
      showError(error);
    }
  });
  document.getElementById('mcp-content').addEventListener('click', (event) => {
    const button = event.target.closest('[data-mcp]');
    if (!button) return;
    document.getElementById('status-message').textContent = '';
    MCP_ACTIONS[button.dataset.mcp](button).catch(showError);
  });
  window.addEventListener('hashchange', openPanel);
  updateCacheForm();
  openPanel();
}
</script>
</body>
</html>
    <?php
}
