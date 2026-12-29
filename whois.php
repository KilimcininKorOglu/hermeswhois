<?php
require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// The MCP server loads this file only for whois_lookup().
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
// server-side whois_response cache, not by browser/proxy caches.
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

print_lookup_answer('whois_lookup', $domain);

/**
 * Returns the WHOIS record of a domain or URL from the cache or the registry.
 *
 * @throws LookupStop when the domain is not registered or the client is over the limit
 */
function whois_lookup(string $domain): array
{
    if (!empty($domain) && !preg_match("~^(?:f|ht)tps?://~i", $domain)) {
        $domain = "http://" . $domain;
    }

    $host = (parse_url($domain) ?: [])['host'] ?? '';

    // The last label of a domain holds a letter, but that of an IP address does not.
    if ($host === '' || !preg_match('/^([a-z0-9-]+\.)+(?=[0-9-]*[a-z])[a-z0-9-]+\.?$/i', (string) idn_to_ascii($host))) {
        save_query_event('whois', $domain, 'invalid_domain', 'none');
        return ['result' => "Invalid Domain"];
    }

    // A registry knows only registrable domains and calls every subdomain unregistered.
    $domain = registrable_domain($host);

    $conn = db_connect();

    // The collation of the domain column ignores some accents, so only the punycode name proves that a row belongs to this domain.
    $domainCode = idn_to_ascii($domain);

    // A row without an expiry date is not a usable cache entry, so such a domain is queried again.
    $stmt = $conn->prepare("SELECT * FROM whois_response WHERE domain = ? AND domainCode COLLATE utf8mb4_bin = ? AND created_at > DATE_SUB(NOW(), INTERVAL 12 HOUR) AND ExpiryDate NOT IN ('', '404') ORDER BY response_id DESC LIMIT 1");
    $stmt->bind_param("ss", $domain, $domainCode);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $conn->close();

    if ($row) {
        save_query_event('whois', $domain, 'success', 'hit');
        save_lookup_log('whois', $domain);
        return ['main' => whois_answer($row), 'result' => "200", 'whois' => $row['whois'], 'cache' => "true"];
    }

    start_lookup('whois', $domain);

    try {
        return (new Whois())->query($domain);
    } catch (LookupStop $stop) {
        throw $stop;
    } catch (Exception $e) {
        save_query_event('whois', $domain, 'upstream_error', 'none', $e->getMessage());
        // A RuntimeException holds connection or database details, which stay in the event log.
        return ['error' => $e instanceof RuntimeException ? 'WHOIS service unavailable' : $e->getMessage()];
    }
}

/**
 * Returns the part of a host name that a registry can hold: the public suffix and one label before it.
 *
 * Every spelling of a name gives the same lowercase Unicode text, which is the cache key.
 * A host that is itself a public suffix, such as com.tr, comes back complete.
 */
function registrable_domain(string $host): string
{
    $labels = explode('.', idn_to_utf8(idn_to_ascii(rtrim($host, '.'))));

    return implode('.', array_slice($labels, -public_suffix_length($labels) - 1));
}

/**
 * Counts the labels of the public suffix, by the rules at https://publicsuffix.org/list/.
 */
function public_suffix_length(array $labels): int
{
    // The keys are the rules, because a search in the text of the list is slow for the many names of the home page.
    static $rules = null;

    if ($rules === null) {
        $file = file_get_contents(__DIR__ . '/public_suffix_list.dat');

        if ($file === false) {
            throw new LogicException('public_suffix_list.dat is missing');
        }

        // The private section holds names such as github.io, which are normal domains for a registry.
        $rules = array_flip(explode("\n", strstr($file, '===END ICANN DOMAINS===', true)));
    }

    foreach (array_keys($labels) as $start) {
        $length = count($labels) - $start;
        $name = implode('.', array_slice($labels, $start));
        $parent = implode('.', array_slice($labels, $start + 1));

        if (isset($rules["!$name"])) {
            return $length - 1;
        }

        if (isset($rules[$name]) || isset($rules["*.$parent"])) {
            return $length;
        }
    }

    return 1;
}

/**
 * Picks the public fields, so that a cached row and a fresh lookup give the same answer.
 *
 * A timestamp is a number, or null when the record has no such date.
 */
function whois_answer(array $record): array
{
    $answer = [];

    foreach (['domain', 'domainCode', 'CreationDate', 'CreationDateTimestamp', 'ExpiryDate', 'ExpiryDateTimestamp', 'UpdatedDate', 'SponsoringRegistrar', 'RegistrarURL', 'Registrant', 'DomainStatus', 'DNS', 'DNSSEC', 'RegistrantContactEmail'] as $field) {
        $answer[$field] = $record[$field];
    }

    foreach (['CreationDateTimestamp', 'ExpiryDateTimestamp'] as $field) {
        $answer[$field] = is_numeric($answer[$field]) ? (int) $answer[$field] : null;
    }

    return $answer;
}

function save_whois_response_to_database($domain, $domainCode, $CreationDate, $CreationDateTimestamp, $ExpiryDate, $ExpiryDateTimestamp, $UpdatedDate, $SponsoringRegistrar, $RegistrarURL, $Registrant, $DomainStatus, $DNS, $DNSSEC, $RegistrantContactEmail, $whois)
{
    $values = func_get_args();

    save_without_stopping(function (mysqli $conn) use ($values) {
        $stmt = $conn->prepare("INSERT INTO whois_response (domain, domainCode, CreationDate, CreationDateTimestamp, ExpiryDate, ExpiryDateTimestamp, UpdatedDate, SponsoringRegistrar, RegistrarURL, Registrant, DomainStatus, DNS, DNSSEC, RegistrantContactEmail, whois) VALUES (?,?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param("sssssssssssssss", ...$values);
        $stmt->execute();
        $stmt->close();
    });
}

function archive_expired_whois_responses()
{
    save_without_stopping(function (mysqli $conn) {
        $conn->begin_transaction();
        archive_whois_rows($conn, 'created_at <= DATE_SUB(NOW(), INTERVAL 12 HOUR)', []);
        $conn->commit();
    });
}

/**
 * Returns the base address of the RDAP server of a suffix, or null. The longest match wins (RFC 9224).
 */
function rdap_server(string $suffix): ?string
{
    $services = json_decode((string) @file_get_contents(__DIR__ . '/rdap_servers.json'), true)['services'] ?? null;

    if ($services === null) {
        throw new RuntimeException('rdap_servers.json is missing or broken');
    }

    for ($name = strtolower(idn_to_ascii($suffix)); $name !== ''; $name = ltrim((string) strstr($name, '.'), '.')) {
        foreach ($services as [$suffixes, $servers]) {
            $secure = array_filter($servers, fn (string $server): bool => str_starts_with($server, 'https://'));

            if ($secure && in_array($name, $suffixes, true)) {
                return reset($secure);
            }
        }
    }

    return null;
}

/**
 * Returns the HTTP status and the body of an RDAP answer.
 */
function rdap_request(string $url): array
{
    $body = '';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        // A redirect can lead to an internal address, so it stays an error.
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_HTTPHEADER => ['Accept: application/rdap+json, application/json'],
        CURLOPT_USERAGENT => 'HermesWhois',
        // A short count makes curl stop, so a body over 1 MB is an error.
        CURLOPT_WRITEFUNCTION => function ($curl, string $part) use (&$body): int {
            $body .= $part;
            return strlen($body) > 1048576 ? 0 : strlen($part);
        },
    ]);

    if (!curl_exec($curl)) {
        throw new RuntimeException('RDAP error: ' . curl_error($curl));
    }

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
}

/**
 * Turns an RDAP answer (RFC 9083) into the fields of a WHOIS record, or null when the domain is not registered.
 */
function rdap_record(int $status, string $body): ?array
{
    $data = json_decode($body, true);

    // A 404 without this code can come from a broken server and says nothing about the domain.
    if ($status === 404 && is_array($data) && ($data['errorCode'] ?? null) === 404) {
        return null;
    }

    if ($status !== 200 || !is_array($data) || ($data['objectClassName'] ?? null) !== 'domain') {
        throw new RuntimeException("The RDAP server gave no record (HTTP $status)");
    }

    $registrar = rdap_entity($data, 'registrar');
    $registrant = rdap_entity($data, 'registrant');
    $created = rdap_date($data, 'registration');
    $expires = rdap_date($data, 'expiration');
    $signed = $data['secureDNS']['delegationSigned'] ?? null;

    return [
        'CreationDate' => $created['formatted'],
        'CreationDateTimestamp' => $created['timestamp'],
        'ExpiryDate' => $expires['formatted'],
        'ExpiryDateTimestamp' => $expires['timestamp'],
        'UpdatedDate' => rdap_date($data, 'last changed')['formatted'],
        'SponsoringRegistrar' => rdap_contact($registrar, 'fn', 'org'),
        'RegistrarURL' => rdap_contact($registrar, 'url'),
        'Registrant' => rdap_contact($registrant, 'org', 'fn'),
        'DomainStatus' => rdap_join(array_map('rdap_status', rdap_list($data, 'status'))),
        'DNS' => rdap_join(array_map(fn (mixed $server): string => rtrim(rdap_text($server['ldhName'] ?? null), '.'), rdap_list($data, 'nameservers'))),
        'DNSSEC' => is_bool($signed) ? ($signed ? 'signedDelegation' : 'unsigned') : '404',
        'RegistrantContactEmail' => rdap_contact($registrant, 'email'),
    ];
}

function rdap_list(array $data, string $key): array
{
    return is_array($data[$key] ?? null) ? $data[$key] : [];
}

/**
 * Returns a value on one line, or an empty string when it is no text.
 */
function rdap_text(mixed $value): string
{
    return is_string($value) ? trim(preg_replace('/\s+/u', ' ', $value)) : '';
}

function rdap_join(array $values): string
{
    return implode('<br>', array_unique(array_filter($values, fn (string $value): bool => $value !== ''))) ?: '404';
}

/**
 * Returns the EPP name of a status (RFC 8056) in the lowercase form of the WHOIS records.
 */
function rdap_status(mixed $value): string
{
    $status = str_replace(' ', '', strtolower(rdap_text($value)));

    return ['active' => 'ok', 'associated' => 'linked'][$status] ?? $status;
}

function rdap_entity(array $data, string $role): array
{
    foreach (rdap_list($data, 'entities') as $entity) {
        if (is_array($entity) && in_array($role, rdap_list($entity, 'roles'), true)) {
            return $entity;
        }
    }

    return [];
}

/**
 * Returns the first filled property of a contact card, or "404". A property is [name, parameters, type, value].
 */
function rdap_contact(array $entity, string ...$names): string
{
    $properties = rdap_list(rdap_list($entity, 'vcardArray'), 1);

    foreach ($names as $name) {
        foreach ($properties as $property) {
            $value = ($property[0] ?? null) === $name ? rdap_text($property[3] ?? null) : '';

            if ($value !== '') {
                return $value;
            }
        }
    }

    return '404';
}

function rdap_date(array $data, string $action): array
{
    foreach (rdap_list($data, 'events') as $event) {
        $value = ($event['eventAction'] ?? null) === $action ? rdap_text($event['eventDate'] ?? null) : '';
        // PHP also reads texts such as "tomorrow" as a date.
        $date = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d/', $value) ? date_create_immutable($value) : false;

        if ($date) {
            return ['formatted' => $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d'), 'timestamp' => $date->getTimestamp()];
        }
    }

    return ['formatted' => '404', 'timestamp' => ''];
}

class Whois
{
    private string $domain;
    private array $main;

    private function getWhoisAddress(string $suffix): string
    {
        $curl = curl_init();
        $url = "https://www.iana.org/whois?q=" . urlencode($suffix);
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($curl, CURLOPT_HEADER, 1);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($curl, CURLOPT_TIMEOUT, 5);
        // An error page of IANA is not an answer about the suffix.
        curl_setopt($curl, CURLOPT_FAILONERROR, true);
        $userAgent = "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3";
        curl_setopt($curl, CURLOPT_USERAGENT, $userAgent);
        $data = curl_exec($curl);
        if (curl_errno($curl)) {
            throw new RuntimeException('Curl error: ' . curl_error($curl));
        }
        return $data;
    }

    private function intercept(string $original_string): string
    {
        $noWhois = "This query returned 0 objects.";
        if (strpos($original_string, $noWhois) !== false) {
            throw new Exception("This suffix or domain name without this suffix is not supported yet!");
        }

        // The line stays empty for a suffix that has only an RDAP server.
        return preg_match('/^whois:[ \t]*(\S+)/m', $original_string, $match) ? $match[1] : '';
    }

    /**
     * Reads the record over RDAP and returns the whole JSON answer.
     */
    private function getDomainRdap(string $suffix, string $domain): string
    {
        $server = rdap_server($suffix);

        if ($server === null) {
            throw new Exception("Invalid whois response");
        }

        [$status, $body] = rdap_request($server . 'domain/' . idn_to_ascii($domain));
        $record = rdap_record($status, $body);

        if ($record === null) {
            $this->stopAsUnregistered();
        }

        $this->main = ['domain' => $domain, 'domainCode' => idn_to_ascii($domain)] + $record;
        $json = json_encode(json_decode($body), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return str_replace("\n", "\n<br>", $json) . "<br>";
    }

    private function getDomainWhois(string $whoisServiceAddress, string $domain): string
    {
        $fp = @fsockopen($whoisServiceAddress, 43, $errno, $errstr, 3);
        if (!$fp) {
            throw new RuntimeException($errstr);
        }

        $domain = idn_to_ascii($domain);
        fwrite($fp, $domain . "\r\n");

        $answer = $this->readAnswer($fp);
        fclose($fp);

        if (trim($answer) === '') {
            throw new RuntimeException('The WHOIS server sent no data');
        }

        // WHOIS has no character set. Text that is not UTF-8 breaks the database write and the JSON.
        if (!preg_match('//u', $answer)) {
            $answer = UConverter::transcode($answer, 'UTF-8', 'ISO-8859-1');
        }

        $whoisInformation = str_replace("\n", "\n<br>", $answer) . "<br>";

        $this->splitWhois($this->inlineBlocks($whoisInformation));
        return $whoisInformation;
    }

    /**
     * Reads until the server closes the connection. A server that is silent or slow must not hold the PHP worker.
     *
     * @param resource $connection
     */
    private function readAnswer($connection): string
    {
        $deadline = microtime(true) + 10;
        $answer = "";
        stream_set_timeout($connection, 5);

        while (!feof($connection)) {
            // fread() returns after each packet, but fgets() waits for a full line and can pass the deadline.
            $answer .= fread($connection, 8192);

            if (stream_get_meta_data($connection)['timed_out'] || microtime(true) > $deadline) {
                fclose($connection);
                throw new RuntimeException("The WHOIS server did not finish its answer in time");
            }
        }

        return $answer;
    }

    /**
     * Rewrites blocks that hold their values below the label, as in .tr, .nl and .eu answers, as "label: value" lines.
     */
    private function inlineBlocks(string $whoisInformation): string
    {
        $lines = '((?:(?:<br>)?+[ \t]*\S.*\n)+)';
        // The first name server of .pl stands behind the label, and the others below it.
        $continued = '(\S.*\n(?:(?:<br>)?+[ \t]+\S.*\n)+)';
        $split = fn (string $block): array => array_map('trim', explode("\n", trim(str_replace('<br>', '', $block))));

        return preg_replace_callback_array([
            "/^(?:<br>)?\*\* Registrant:[ \t]*\r?\n$lines/m" => fn (array $match): string => 'Registrant: ' . $split($match[1])[0] . "\n",
            // The block stays, because that of .it also holds the DNSSEC line.
            "/^(?:<br>)?(?:\*\* )?Registrar:?[ \t]*\r?\n$lines/mi" => fn (array $match): string => 'Registrar: ' . $this->companyName($split($match[1])) . "\n$match[1]",
            "/^(?:<br>)?(?:\*\* Domain Servers|(?:Domain )?Name ?servers)(?|:?[ \t]*\r?\n$lines|:[ \t]*$continued)/mi" => fn (array $match): string => implode('', array_map(fn (string $line): string => "Name Server: $line\n", $split($match[1]))),
        ], $whoisInformation);
    }

    /**
     * Returns the name of a company from the lines of its block. Without a labeled name, the first line is the name.
     */
    private function companyName(array $lines): string
    {
        return preg_match('/^(?:Organization(?: Name)?|Name)\s*:\s*(.+)$/mi', implode("\n", $lines), $match) ? $match[1] : $lines[0];
    }

    private function splitWhois(string $whoisInformation): void
    {
        $data = json_decode(file_get_contents(__DIR__ . '/data.json'), true);
        $freePhrases = $data["unregistered"];
        unset($data["unregistered"]);

        $main = ['domain' => $this->domain, 'domainCode' => idn_to_ascii($this->domain)];

        foreach ($data as $key => $labels) {
            $field = $this->formatDate($this->readField($key, $labels, $whoisInformation));
            $main[$key] = $field['formatted'];
            $main[$key . 'Timestamp'] = $field['timestamp'];
        }

        // An owner can have a name such as "NOT FOUND Ltd", so a phrase counts only when the answer holds no record.
        if ([$main['CreationDate'], $main['ExpiryDate'], $main['SponsoringRegistrar'], $main['DNS']] === ['404', '404', '404', '404']) {
            $this->stopWithoutRecord($whoisInformation, $freePhrases, $main);
        }

        $this->main = $main;
    }

    /**
     * Ends the lookup when the answer says that the name is free, or when it says nothing about the name.
     */
    private function stopWithoutRecord(string $whoisInformation, array $freePhrases, array $main): void
    {
        foreach ($freePhrases as $phrase) {
            if (stripos($whoisInformation, str_replace('{domain}', $main['domainCode'], $phrase)) !== false) {
                $this->stopAsUnregistered();
            }
        }

        if (in_array($main['DomainStatus'], ['free', 'available'], true)) {
            $this->stopAsUnregistered();
        }

        // A record in an unknown form, such as that of .jp, names the domain. An answer without the name can be a refusal.
        if (stripos($whoisInformation, $main['domainCode']) === false) {
            throw new RuntimeException('The WHOIS answer holds no record');
        }
    }

    /**
     * A public suffix without a record is not free, because nobody can register a name such as com.tr.
     */
    private function stopAsUnregistered(): never
    {
        $labels = explode('.', $this->domain);

        if (count($labels) <= public_suffix_length($labels)) {
            throw new Exception('This is a domain ending');
        }

        save_query_event('whois', $this->domain, 'unregistered', 'none');
        throw new LookupStop(["unregistered" => "unregistered", "domain" => $this->domain]);
    }

    /**
     * Returns the value of one field, or "404" when no label matches.
     */
    private function readField(string $key, array $labels, string $whoisInformation): string
    {
        // Labels hold regex characters such as "**" and "....", so quote them.
        $pattern = implode('|', array_map(fn (string $label): string => preg_quote($label, '/'), $labels));
        // Status labels must start the line, because .tr answers also hold "Frozen Status" and "Transfer Status".
        $lineStart = $key === "DomainStatus" ? '^(?:<br>)?\s*' : '';

        if (!preg_match_all('/' . $lineStart . '(?:' . $pattern . '):(.*?)(?:\n|\z)/im', $whoisInformation, $matches)) {
            return "404";
        }

        $values = array_map('trim', $matches[1]);

        return match ($key) {
            // A name server line can also hold its IP addresses.
            "DNS" => rdap_join(array_map(fn (string $value): string => rtrim((string) strtok($value, " \t"), '.'), $values)),
            "DomainStatus" => implode('<br>', array_unique(array_map(fn (string $value): string => explode(" ", strtolower($value))[0], $values))),
            default => $values[0],
        };
    }

    private function formatDate(string $rowData): array
    {
        // The "|" sets the time to midnight. Without it, PHP fills in the current time.
        $formats = [
            'Y-m-d\TH:i:s\Z',      // Example: 2023-08-06T12:45:00Z
            'Y-m-d\TH:i:s.u\Z',    // Example: 2023-08-06T12:45:00.123456Z
            'Y-m-d H:i:s',         // Example: 2023-08-06 12:45:00
            'Y-m-d|',              // Example: 2023-08-06
            'Y-M-d|',              // Example: 2023-Aug-06
            'Y-M-d.|',             // Example: 2023-Aug-06.
            'Y.M.d\TH:i:s',        // Example: 2023.Aug.06T12:45:00
            'D M j H:i:s Y',       // Example: Sun Aug 6 12:45:00 2023
            'Y.m.d H:i:s',         // Example: 2023.08.06 12:45:00
            'd-M-Y|'               // Example: 06-Aug-2023
        ];

        $outputFormat = 'Y-m-d';
        $timestamp = '';

        foreach ($formats as $format) {
            $date = DateTime::createFromFormat($format, $rowData);
            if ($date !== false) {
                $timestamp = $date->getTimestamp();
                return ['formatted' => $date->format($outputFormat), 'timestamp' => $timestamp];
            }
        }

        return ['formatted' => $rowData, 'timestamp' => $timestamp];
    }

    public function query(string $domain): array
    {
        $this->domain = $domain;

        $suffix = ltrim(strstr($domain, '.'), ".");

        $data = $this->getWhoisAddress($suffix);

        $whoisServiceAddress = $this->intercept($data);

        $whois = $whoisServiceAddress === ''
            ? $this->getDomainRdap($suffix, $domain)
            : $this->getDomainWhois($whoisServiceAddress, $domain);

        save_lookup_log('whois', $domain);

        save_whois_response_to_database($this->main['domain'], $this->main['domainCode'], $this->main['CreationDate'], $this->main['CreationDateTimestamp'], $this->main['ExpiryDate'], $this->main['ExpiryDateTimestamp'], $this->main['UpdatedDate'], $this->main['SponsoringRegistrar'], $this->main['RegistrarURL'], $this->main['Registrant'], $this->main['DomainStatus'],$this->main['DNS'], $this->main['DNSSEC'], $this->main['RegistrantContactEmail'], $whois);
        archive_expired_whois_responses();

        save_query_event('whois', $this->domain, 'success', 'fresh');

        return ['main' => whois_answer($this->main), 'result' => "200", 'whois' => $whois, 'cache' => "false"];
    }
}
