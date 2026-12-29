<?php
/**
 * Makes robots.txt, sitemap.xml and llms.txt, because their addresses depend on SITE_URL.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

// Every page that search engines may list. The result pages are noindex, so they do not belong here.
const INDEXABLE_PAGES = [['tr' => '/', 'en' => '/en'], ['tr' => '/ssl', 'en' => '/en/ssl'], GUIDE_PATHS, PRIVACY_PATHS];

$files = [
    'robots' => ['text/plain', robots_txt(...)],
    'sitemap' => ['application/xml', sitemap_xml(...)],
    'llms' => ['text/plain', llms_txt(...)],
];
$file = $_GET['file'] ?? '';

if (!is_string($file) || !isset($files[$file])) {
    http_response_code(404);
    exit;
}

[$contentType, $make] = $files[$file];
header("Content-Type: $contentType; charset=UTF-8");
header('Cache-Control: public, max-age=3600');
echo $make($site_url);

/**
 * Closes nothing: a crawler must be able to open a result page to read its noindex.
 */
function robots_txt(string $siteUrl): string
{
    return "User-agent: *\nDisallow:\n\nSitemap: $siteUrl/sitemap.xml\n";
}

function sitemap_xml(string $siteUrl): string
{
    $urls = '';

    foreach (INDEXABLE_PAGES as $paths) {
        foreach ($paths as $path) {
            $urls .= '  <url><loc>' . e($siteUrl . $path) . "</loc></url>\n";
        }
    }

    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n$urls</urlset>\n";
}

function llms_txt(string $siteUrl): string
{
    $limit = LOOKUP_LIMIT;

    return <<<TEXT
    # Hermes WHOIS

    > Free WHOIS and SSL certificate lookup in Turkish and English, as web pages, a JSON API and an MCP server. No account and no token are needed. One IP address can start up to $limit new WHOIS lookups and $limit new SSL lookups per minute.

    ## Lookup pages

    - [WHOIS lookup]($siteUrl/en): Shows who registered a domain, the registrar, the registration and expiry dates, the name servers and the status codes, with a short glossary
    - [SSL certificate checker]($siteUrl/en/ssl): Shows who issued the certificate of a site, its start and end dates and the domains it covers

    ## For programs

    - [WHOIS API sample]($siteUrl/api/v1/whois?domain=example.com): JSON answer of a GET request; replace example.com with the domain
    - [SSL API sample]($siteUrl/api/v1/ssl?domain=example.com): JSON answer with the issuer, the dates and the covered domains
    - [MCP setup]($siteUrl/en/mcp-setup): Setup steps for Claude, ChatGPT, Cursor, VS Code, Codex CLI and Gemini CLI. The server address is $siteUrl/mcp and its tools are whois_lookup and ssl_lookup

    ## About the site

    - [Privacy]($siteUrl/en/privacy): What a lookup stores, who can see it and how long it is kept

    ## Turkish pages

    - [WHOIS sorgulama]($siteUrl/): Turkish version of the WHOIS lookup
    - [SSL sertifikası sorgulama]($siteUrl/ssl): Turkish version of the SSL certificate checker
    - [MCP kurulumu]($siteUrl/mcp-kurulumu): Turkish version of the MCP setup
    - [Gizlilik]($siteUrl/gizlilik): Turkish version of the privacy page

    TEXT;
}
