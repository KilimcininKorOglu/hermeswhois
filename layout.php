<?php
/**
 * The page frame and the language of index.php, mcp-guide.php and privacy.php.
 */

require_once __DIR__ . '/page-parts.php';

const GUIDE_PATHS = ['tr' => '/mcp-kurulumu', 'en' => '/en/mcp-setup'];
const PRIVACY_PATHS = ['tr' => '/gizlilik', 'en' => '/en/privacy'];

// The English pages are below /en, see .htaccess.
define('LANGUAGE', ($_GET['lang'] ?? '') === 'en' ? 'en' : 'tr');

/**
 * Returns a text of the page language from lang-tr.php or lang-en.php.
 */
function t(string $key): string|array
{
    static $texts = null;
    $texts ??= require __DIR__ . '/lang-' . LANGUAGE . '.php';

    return $texts[$key];
}

function asset_url(string $path): string
{
    global $site_url;

    return e($site_url . $path . '?v=' . filemtime(__DIR__ . $path));
}

/**
 * Sends every other address of a page, such as /?type=ssl&domain=example.com, to its only address.
 */
function redirect_to_page_path(string $path): void
{
    $requested = explode('?', $_SERVER['REQUEST_URI'], 2);
    parse_str($requested[1] ?? '', $query);

    if (rawurldecode($requested[0]) === rawurldecode($path) && !array_intersect_key($query, ['domain' => 1, 'type' => 1, 'lang' => 1])) {
        return;
    }

    header('Location: ' . $path, true, 301);
    exit;
}

/**
 * Prints everything before the menu of the page. $paths holds the only address of the page in each language.
 *
 * A page that is not indexable must stay open in robots.txt, or a crawler cannot read its noindex.
 * $shareImage is the address of the cover image when it is not the common one.
 */
function render_page_start(string $title, string $description, array $paths, bool $isIndexable = true, ?string $shareImage = null): void
{
    global $site_url;

    // The page holds the theme of its visitor, and a stored copy would show an old one.
    header('Cache-Control: no-store');
    $path = $paths[LANGUAGE];
    $otherLanguage = LANGUAGE === 'en' ? 'tr' : 'en';
    ?>
<!DOCTYPE html>
<html lang="<?php echo LANGUAGE; ?>"<?php echo theme_attribute(); ?>>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?php echo e($title); ?></title>
  <meta name="description" content="<?php echo e($description); ?>">
<?php if (!$isIndexable): ?>
  <meta name="robots" content="noindex">
<?php endif; ?>
  <link rel="canonical" href="<?php echo e($site_url . $path); ?>">
  <link rel="alternate" hreflang="tr" href="<?php echo e($site_url . $paths['tr']); ?>">
  <link rel="alternate" hreflang="en" href="<?php echo e($site_url . $paths['en']); ?>">
  <link rel="alternate" hreflang="x-default" href="<?php echo e($site_url . $paths['tr']); ?>">
  <meta property="og:type" content="website">
  <meta property="og:site_name" content="Hermes WHOIS">
  <meta property="og:title" content="<?php echo e($title); ?>">
  <meta property="og:description" content="<?php echo e($description); ?>">
  <meta property="og:url" content="<?php echo e($site_url . $path); ?>">
  <meta property="og:image" content="<?php echo $shareImage !== null ? e($site_url . $shareImage) : asset_url('/images/share-' . LANGUAGE . '.png'); ?>">
  <meta property="og:image:width" content="1200">
  <meta property="og:image:height" content="630">
  <meta property="og:image:alt" content="<?php echo e($title); ?>">
  <meta name="twitter:card" content="summary_large_image">
  <meta property="og:locale" content="<?php echo LANGUAGE === 'en' ? 'en_US' : 'tr_TR'; ?>">
  <meta name="apple-mobile-web-app-title" content="Hermes WHOIS">
  <meta name="application-name" content="Hermes WHOIS">
  <meta name="msapplication-TileColor" content="#D4D0C8">
<?php render_theme_colors(); ?>
  <meta name="msapplication-TileImage" content="<?php echo asset_url('/images/mstile-144x144.png'); ?>">
  <meta name="msapplication-config" content="<?php echo e($site_url); ?>/images/browserconfig.xml">

  <link rel="apple-touch-icon" sizes="120x120" href="<?php echo asset_url('/images/apple-touch-icon-120x120.png'); ?>">
  <link rel="apple-touch-icon" sizes="152x152" href="<?php echo asset_url('/images/apple-touch-icon-152x152.png'); ?>">
  <link rel="apple-touch-icon" sizes="180x180" href="<?php echo asset_url('/images/apple-touch-icon.png'); ?>">
  <link rel="mask-icon" href="<?php echo asset_url('/images/safari-pinned-tab.svg'); ?>" color="#0000CC">
  <link rel="icon" type="image/png" sizes="194x194" href="<?php echo asset_url('/images/favicon-194x194.png'); ?>">
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo asset_url('/images/favicon-32x32.png'); ?>">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo asset_url('/images/favicon-16x16.png'); ?>">
  <link rel="manifest" href="<?php echo e($site_url); ?>/images/site.webmanifest">
  <link rel="shortcut icon" href="<?php echo asset_url('/images/favicon.ico'); ?>">
  <link rel="stylesheet" href="<?php echo asset_url('/css/retro.css'); ?>">
  <script src="<?php echo asset_url('/js/theme.js'); ?>" defer></script>
</head>
<body>
<div class="portal">

  <header class="site-head">
    <div class="brand">
      <a class="logo" href="<?php echo home_path(); ?>">Hermes WHOIS</a>
      <p class="slogan"><?php echo e(t('slogan')); ?></p>
    </div>
    <p class="resolution"><?php echo e(t('resolution')); ?></p>
    <a class="btn" id="language-link" href="<?php echo e($paths[$otherLanguage]); ?>" hreflang="<?php echo $otherLanguage; ?>" lang="<?php echo $otherLanguage; ?>" aria-label="<?php echo e(t('other_language')); ?>"><?php echo strtoupper($otherLanguage); ?></a>
<?php render_theme_button(t('theme_button')); ?>
    <details class="menu">
      <summary class="btn"><?php echo e(t('menu')); ?></summary>
      <nav aria-label="<?php echo e(t('mobile_menu')); ?>"><?php render_menu_items($path); ?></nav>
    </details>
  </header>
<?php
    render_ticker(t('ticker'), t('ticker_items'));
}

function home_path(): string
{
    return LANGUAGE === 'en' ? '/en' : '/';
}

/**
 * Prints the texts that the footer of every page shows.
 */
function render_credit(): void
{
    ?>
    <p><?php echo e(t('credit')); ?></p>
    <p><?php echo e(t('version') . ' ' . APP_VERSION); ?></p>
    <?php
}

function render_privacy_link(): void
{
    ?>
    <p><a href="<?php echo PRIVACY_PATHS[LANGUAGE]; ?>"><?php echo e(t('privacy_heading')); ?></a></p>
    <?php
}

function render_site_nav(string $path): void
{
    ?>
  <nav class="site-nav" aria-label="<?php echo e(t('main_menu')); ?>"><?php render_menu_items($path); ?></nav>
    <?php
}

function render_menu_items(string $path): void
{
    // The sections are on every lookup page, so a visitor keeps the result there.
    $sections = in_array($path, [GUIDE_PATHS[LANGUAGE], PRIVACY_PATHS[LANGUAGE]], true) ? home_path() : '';
    $items = [
        home_path() => t('home'),
        $sections . '#' . t('glossary_id') => t('glossary'),
        $sections . '#' . t('status_codes_id') => t('status_codes'),
        $sections . '#api' => 'API',
        GUIDE_PATHS[LANGUAGE] => 'MCP',
    ];
    echo '<ul>';

    foreach ($items as $href => $label) {
        echo '<li><a href="', e($href), '"', $href === $path ? ' aria-current="page"' : '', '>', e($label), '</a></li>';
    }

    echo '</ul>';
}
