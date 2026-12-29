<?php
/**
 * Draws the cover image of a shared link: a ready picture with a domain written into its search box.
 *
 * It starts no lookup and stores nothing, because anybody can ask for an endless number of names.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/ssl.php';

// The Debian package fonts-dejavu-core installs this file.
const SHARE_FONT = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
// The white area of the search box in the pictures images/share-<language>-<type>.png, in pixels.
const SHARE_BOX = ['left' => 306, 'width' => 526, 'middle' => 475];
// The crawlers that make link previews send no Referer, but they tell their name.
const SHARE_CRAWLERS = [
    'Twitterbot' => 'x.com',
    'facebookexternalhit' => 'facebook.com',
    'WhatsApp' => 'whatsapp.com',
    'LinkedInBot' => 'linkedin.com',
    'TelegramBot' => 'telegram.org',
    'Discordbot' => 'discord.com',
    'Slackbot' => 'slack.com',
    'redditbot' => 'reddit.com',
    'Pinterestbot' => 'pinterest.com',
];

if (is_requested_page(__FILE__)) {
    send_share_image($_GET['type'] ?? '', $_GET['domain'] ?? '');
}

function send_share_image(mixed $type, mixed $domain): void
{
    $isHome = $type === 'home';
    $text = $isHome ? share_origin() : shown_domain($domain);

    if ($text === null || !in_array($type, ['home', 'whois', 'ssl'], true)) {
        http_response_code(404);
        return;
    }

    // The home picture depends on who asks. The others never change.
    header('Cache-Control: ' . ($isHome ? 'no-store' : 'public, max-age=604800'));
    header('Content-Type: image/png');
    imagepng(draw_share_image(__DIR__ . '/images/share-' . LANGUAGE . "-$type.png", $text));
}

/**
 * Returns the site on which the home page was shared, as far as the request tells it.
 */
function share_origin(): string
{
    global $site_url;

    $referer = parse_url($_SERVER['HTTP_REFERER'] ?? '', PHP_URL_HOST);
    $origin = is_string($referer) && $referer !== parse_url($site_url, PHP_URL_HOST) ? shown_domain($referer) : null;

    if ($origin !== null) {
        return $origin;
    }

    // Telegram calls itself "TelegramBot (like TwitterBot)".
    $agent = preg_replace('/\(like [^)]*\)/i', '', $_SERVER['HTTP_USER_AGENT'] ?? '');
    $crawlers = array_filter(SHARE_CRAWLERS, fn($name) => stripos($agent, $name) !== false, ARRAY_FILTER_USE_KEY);

    // iMessage sends the names of two crawlers, so more than one match tells nothing.
    return count($crawlers) === 1 ? reset($crawlers) : 'example.com';
}

/**
 * Returns the readable form of a public host name, or null for every other text.
 */
function shown_domain(mixed $domain): ?string
{
    $ascii = is_string($domain) ? ascii_ssl_host($domain) : false;

    if ($ascii === false) {
        return null;
    }

    $unicode = (string) idn_to_utf8($ascii);

    // The font has no letters of other scripts and would show empty boxes.
    return preg_match('/^[\p{Latin}\p{Greek}\p{Cyrillic}0-9.-]+$/u', $unicode) ? $unicode : $ascii;
}

function draw_share_image(string $picture, string $text): GdImage
{
    $image = imagecreatefrompng($picture);
    imagepalettetotruecolor($image);

    for ($size = 24; $size > 18 && share_text_width($size, $text) > SHARE_BOX['width']; $size--);

    // The end of a long name tells who owns it, so the start is cut.
    for ($cut = 1, $shown = $text; share_text_width($size, $shown) > SHARE_BOX['width']; $cut++) {
        $shown = '…' . mb_substr($text, $cut);
    }

    imagettftext($image, $size, 0, SHARE_BOX['left'], SHARE_BOX['middle'] + intdiv($size, 2), imagecolorallocate($image, 0x11, 0x11, 0x11), SHARE_FONT, $shown);

    return $image;
}

function share_text_width(int $size, string $text): int
{
    return imagettfbbox($size, 0, SHARE_FONT, $text)[2];
}
