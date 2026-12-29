<?php
/**
 * The Model Context Protocol over HTTP, for mcp.php and admin-mcp.php.
 *
 * Every request is one POST with one JSON answer. There is no session and no event stream.
 */

require_once __DIR__ . '/config.php';

const MCP_VERSION = '2026-07-28';
// Clients of these versions start with "initialize" and send no metadata in the request body.
const MCP_OLD_VERSIONS = ['2025-11-25', '2025-06-18'];
const MCP_MAX_BODY_BYTES = 65536;
const MCP_LIST_TTL_MS = 3600000;

/**
 * A request that the protocol does not allow.
 */
final class McpError extends Exception
{
    public function __construct(string $message, public readonly int $rpcCode, public readonly int $status = 400, public readonly array $data = [])
    {
        parent::__construct($message);
    }
}

/**
 * A tool that could not do its work. The model gets the message, so it must tell what to do next.
 */
final class McpToolError extends Exception
{
}

/**
 * Answers one request.
 *
 * $server holds name, title, instructions, cacheScope and tools. A tool holds title, description,
 * inputSchema, annotations and run, a function that gets the checked arguments and returns an array.
 */
function mcp_serve(array $server): void
{
    $id = null;

    try {
        mcp_check_request();
        $message = mcp_read_message();

        if (!array_key_exists('id', $message)) {
            http_response_code(202);
            return;
        }

        $id = $message['id'];
        mcp_send(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => mcp_result($server, $message)]);
    } catch (McpError $e) {
        mcp_send_error($e, $id);
    } catch (Throwable $e) {
        error_log((string) $e);
        mcp_send_error(new McpError('Internal error. Try again later.', -32603, 200), $id);
    }
}

function mcp_send(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo mcp_json($payload);
}

function mcp_json(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
}

function mcp_send_error(McpError $error, string|int|null $id): void
{
    $payload = ['jsonrpc' => '2.0'];

    if ($id !== null) {
        $payload['id'] = $id;
    }

    $payload['error'] = ['code' => $error->rpcCode, 'message' => $error->getMessage()];

    if ($error->data !== []) {
        $payload['error']['data'] = $error->data;
    }

    mcp_send($error->status, $payload);
}

function mcp_check_request(): void
{
    // Another site must not use the visitor's network position.
    if (is_foreign_origin()) {
        throw new McpError('Origin not allowed', -32600, 403);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        throw new McpError('This is an MCP server. Add this address to an MCP client, which sends POST requests.', -32600, 405);
    }

    if (!preg_match('~^application/json\s*(;|$)~i', $_SERVER['CONTENT_TYPE'] ?? '')) {
        throw new McpError('Content-Type must be application/json', -32600, 415);
    }
}

function mcp_read_message(): array
{
    $body = file_get_contents('php://input', false, null, 0, MCP_MAX_BODY_BYTES + 1);

    if (strlen($body) > MCP_MAX_BODY_BYTES) {
        throw new McpError('Request body too large', -32600, 413);
    }

    $message = json_decode($body, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new McpError('Parse error', -32700);
    }

    if (!mcp_is_message($message)) {
        throw new McpError('Invalid request: send one JSON-RPC 2.0 request or notification', -32600);
    }

    return $message;
}

function mcp_is_message(mixed $message): bool
{
    return is_array($message)
        && ($message['jsonrpc'] ?? null) === '2.0'
        && is_string($message['method'] ?? null)
        && is_array($message['params'] ?? [])
        && (!array_key_exists('id', $message) || is_string($message['id']) || is_int($message['id']));
}

function mcp_result(array $server, array $message): array
{
    $params = $message['params'] ?? [];

    if ($message['method'] === 'initialize') {
        return mcp_initialize($server, $params);
    }

    return mcp_uses_old_version($message['method'], $params)
        ? mcp_old_result($server, $message['method'], $params)
        : mcp_current_result($server, $message['method'], $params);
}

/**
 * Checks the version and the metadata headers, and tells if the client uses an old version.
 */
function mcp_uses_old_version(string $method, array $params): bool
{
    $headerVersion = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? '';
    $bodyVersion = $params['_meta']['io.modelcontextprotocol/protocolVersion'] ?? null;

    if ($bodyVersion === null && in_array($headerVersion, MCP_OLD_VERSIONS, true)) {
        return true;
    }

    mcp_require_header('MCP-Protocol-Version', $headerVersion, $bodyVersion ?? '');

    if ($headerVersion !== MCP_VERSION) {
        throw new McpError('Unsupported protocol version', -32022, 400, ['supported' => [MCP_VERSION, ...MCP_OLD_VERSIONS], 'requested' => $headerVersion]);
    }

    mcp_require_header('Mcp-Method', $_SERVER['HTTP_MCP_METHOD'] ?? '', $method);

    if ($method === 'tools/call') {
        mcp_require_header('Mcp-Name', $_SERVER['HTTP_MCP_NAME'] ?? '', $params['name'] ?? '');
    }

    return false;
}

function mcp_require_header(string $name, string $header, mixed $body): void
{
    if ($header === '' || $header !== $body) {
        throw new McpError("Header mismatch: the $name header is missing or differs from the request body", -32020);
    }
}

function mcp_initialize(array $server, array $params): array
{
    $requested = $params['protocolVersion'] ?? null;

    return [
        'protocolVersion' => in_array($requested, MCP_OLD_VERSIONS, true) ? $requested : MCP_OLD_VERSIONS[0],
        'capabilities' => ['tools' => new stdClass()],
        'serverInfo' => mcp_server_info($server),
        'instructions' => $server['instructions'],
    ];
}

function mcp_server_info(array $server): array
{
    return ['name' => $server['name'], 'title' => $server['title'], 'version' => APP_VERSION];
}

function mcp_old_result(array $server, string $method, array $params): array
{
    return match ($method) {
        'ping' => ['_meta' => new stdClass()],
        'tools/list' => ['tools' => mcp_tool_list($server, $params)],
        'tools/call' => mcp_call_tool($server, $params),
        default => throw new McpError('Method not found', -32601, 200),
    };
}

function mcp_current_result(array $server, string $method, array $params): array
{
    $cache = ['ttlMs' => MCP_LIST_TTL_MS, 'cacheScope' => $server['cacheScope']];
    $result = match ($method) {
        'server/discover' => [
            'supportedVersions' => [MCP_VERSION, ...MCP_OLD_VERSIONS],
            'capabilities' => ['tools' => new stdClass()],
            'instructions' => $server['instructions'],
            '_meta' => ['io.modelcontextprotocol/serverInfo' => mcp_server_info($server)],
        ] + $cache,
        'tools/list' => ['tools' => mcp_tool_list($server, $params)] + $cache,
        'tools/call' => mcp_call_tool($server, $params),
        default => throw new McpError('Method not found', -32601, 404),
    };

    return ['resultType' => 'complete'] + $result;
}

function mcp_tool_list(array $server, array $params): array
{
    if (isset($params['cursor'])) {
        throw new McpError('Invalid cursor', -32602, 200);
    }

    $tools = [];

    foreach ($server['tools'] as $name => $tool) {
        unset($tool['run']);
        // An empty PHP array would become a JSON list.
        $tool['inputSchema']['properties'] = (object) $tool['inputSchema']['properties'];
        $tools[] = ['name' => $name] + $tool;
    }

    return $tools;
}

function mcp_call_tool(array $server, array $params): array
{
    $name = $params['name'] ?? null;
    $arguments = $params['arguments'] ?? [];

    if (!is_string($name) || !isset($server['tools'][$name])) {
        throw new McpError('Unknown tool', -32602, 200);
    }

    if (!is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
        throw new McpError("Invalid params for tools/call: 'arguments' must be an object", -32602, 200);
    }

    $tool = $server['tools'][$name];

    try {
        mcp_check_arguments($tool['inputSchema'], $arguments);
        $result = $tool['run']($arguments);
    } catch (McpToolError $e) {
        return ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true];
    }

    return ['content' => [['type' => 'text', 'text' => mcp_json($result)]], 'structuredContent' => $result, 'isError' => false];
}

/**
 * Checks the arguments against the part of JSON Schema that the tools use.
 */
function mcp_check_arguments(array $schema, array $arguments): void
{
    foreach ($schema['required'] ?? [] as $name) {
        if (!array_key_exists($name, $arguments)) {
            throw new McpToolError("The argument '$name' is required.");
        }
    }

    foreach ($arguments as $name => $value) {
        if (!isset($schema['properties'][$name])) {
            throw new McpToolError('Unknown argument. This tool accepts: ' . (implode(', ', array_keys($schema['properties'])) ?: 'no arguments') . '.');
        }

        if (!mcp_value_fits($schema['properties'][$name], $value)) {
            throw new McpToolError("The argument '$name' is not valid: " . $schema['properties'][$name]['description']);
        }
    }
}

function mcp_value_fits(array $rule, mixed $value): bool
{
    if ($rule['type'] === 'integer') {
        return is_int($value) && $value >= $rule['minimum'] && $value <= $rule['maximum'];
    }

    return is_string($value)
        && mb_strlen($value) <= ($rule['maxLength'] ?? 255)
        && (!isset($rule['enum']) || in_array($value, $rule['enum'], true))
        && (!isset($rule['pattern']) || preg_match('/' . $rule['pattern'] . '/D', $value) === 1);
}
