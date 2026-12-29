<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/whois.php';
require_once __DIR__ . '/share-image.php';

$pageType = ($_GET['type'] ?? '') === 'ssl' ? 'ssl' : 'whois';
$pageDomain = clean_page_domain($_GET['domain'] ?? '', $pageType);
$pagePaths = ['tr' => lookup_path('tr', $pageType, $pageDomain), 'en' => lookup_path('en', $pageType, $pageDomain)];
redirect_to_page_path($pagePaths[LANGUAGE]);

start_visitor_session();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$pageHeading = t($pageType . '_heading');
$pageTitle = ($pageDomain !== '' ? $pageDomain . ' - ' : '') . $pageHeading . ' - Hermes WHOIS';

/**
 * Reduces a typed address to its host name, by the same rules as cleanDomain() in js/app.js.
 */
function clean_page_domain(mixed $value, string $type): string
{
    if (!is_string($value)) {
        return '';
    }

    $domain = preg_replace('~^[a-z]+://~', '', mb_strtolower(trim($value)));

    $host = preg_split('~[/?#:]~', $domain)[0];

    // The host with "www." can have another certificate, so only a WHOIS lookup removes it.
    return $type === 'ssl' ? $host : preg_replace('/^www\.(?=[^.]+\.)/', '', $host);
}

/**
 * Builds the same address as pagePath() in js/app.js.
 */
function lookup_path(string $language, string $type, string $domain): string
{
    $prefix = $language === 'en' ? '/en' : '';

    if ($domain !== '') {
        return "$prefix/$type/" . rawurlencode($domain);
    }

    return $type === 'ssl' ? "$prefix/ssl" : ($prefix ?: '/');
}

/**
 * Returns the address of the cover image that share-image.php draws, or null when the common image fits.
 */
function share_image_path(string $type, string $domain): ?string
{
    $prefix = LANGUAGE === 'en' ? '/en/share' : '/share';

    if ($domain !== '') {
        return shown_domain($domain) !== null ? "$prefix/$type/" . rawurlencode($domain) . '.png' : null;
    }

    return $type === 'whois' ? "$prefix/home.png" : null;
}

function render_terms(array $terms): void
{
    echo '<dl class="terms">';

    foreach ($terms as $term => $text) {
        echo '<dt>', e($term), '</dt><dd>', e($text), '</dd>';
    }

    echo '</dl>';
}

/**
 * Returns the last 10 different records that visitors looked up, newest first.
 *
 * Only registered domains are public. A free name that somebody looks up could be bought by another visitor.
 */
function recent_lookups(): array
{
    $recent = [];

    // A page without the list is better than no page when the database is down.
    save_without_stopping(function (mysqli $conn) use (&$recent) {
        $latest = $conn->query("SELECT query_type, domain FROM query_event_log WHERE result_status = 'success' ORDER BY event_id DESC LIMIT 200");
        // Cached answers have no limit, so one domain can fill all these rows. New lookups then complete the list.
        $fresh = $conn->query("SELECT query_type, domain FROM query_event_log WHERE cache_status = 'fresh' AND result_status = 'success' ORDER BY created_at DESC LIMIT 200");

        foreach ([...$latest, ...$fresh] as $row) {
            $domain = mb_strtolower($row['domain']);
            $recent[$row['query_type'] . '/' . $domain] ??= ['type' => $row['query_type'], 'domain' => $domain];
        }
    });

    return array_slice(array_values(array_filter($recent, 'is_public_lookup')), 0, 10);
}

/**
 * Tells if the list may show a lookup. A host such as staging.example.com can be a name that only its owner knows.
 */
function is_public_lookup(array $lookup): bool
{
    if ($lookup['type'] === 'whois') {
        return true;
    }

    $registrable = idn_to_ascii(registrable_domain($lookup['domain']));

    return in_array($lookup['domain'], [$registrable, "www.$registrable"], true);
}

$recentLookups = recent_lookups();

// The result pages are endless and differ only by the domain, so search engines get only the lookup pages.
render_page_start($pageTitle, t($pageType . '_description'), $pagePaths, $pageDomain === '', share_image_path($pageType, $pageDomain));
?>
  <div class="ticker" id="ticker" tabindex="0" role="region" aria-label="<?php echo e(t('ticker')); ?>">
    <ul class="ticker-track">
<?php foreach (t('ticker_items') as $item): ?>
      <li><?php echo e($item); ?></li>
<?php endforeach; ?>
    </ul>
  </div>

<?php render_site_nav($pagePaths[LANGUAGE]); ?>

  <div class="columns">
    <main class="col-main stack">

      <section class="action-box">
        <h1><?php echo e($pageHeading); ?></h1>
        <nav class="segmented" aria-label="<?php echo e(t('lookup_type')); ?>">
          <a class="btn" data-type="whois" href="<?php echo home_path(); ?>"<?php echo $pageType === 'whois' ? ' aria-current="page"' : ''; ?>>WHOIS</a>
          <a class="btn" data-type="ssl" href="<?php echo e(lookup_path(LANGUAGE, 'ssl', '')); ?>"<?php echo $pageType === 'ssl' ? ' aria-current="page"' : ''; ?>>SSL</a>
        </nav>
        <form class="search" id="search-form" action="<?php echo home_path(); ?>" method="get">
          <input type="hidden" name="type" value="<?php echo e($pageType); ?>">
          <label for="search-input"><?php echo e(t('domain')); ?></label>
          <input class="input" type="text" id="search-input" name="domain" placeholder="example.com"
                 value="<?php echo e($pageDomain); ?>" inputmode="url" autocapitalize="none" autocorrect="off" spellcheck="false" aria-describedby="search-error">
          <button class="btn" type="submit" id="search-btn"><?php echo e(t('search')); ?></button>
        </form>
        <p class="error" id="search-error" role="alert"></p>
      </section>

<?php if ($pageDomain !== ''): ?>
      <div id="results" class="is-loading" aria-live="polite">
        <noscript><p class="notice"><?php echo e(t('no_script')); ?></p></noscript>
        <section class="card">
          <h2 class="card-head"><?php echo e(t('script')[$pageType]['loading']); ?></h2>
          <div class="card-body"><p><?php echo e(t('script')['connecting']); ?></p><div class="progress" aria-hidden="true"></div></div>
        </section>
      </div>
<?php else: ?>
      <div id="results" aria-live="polite" hidden></div>
<?php endif; ?>

      <section id="<?php echo e(t('glossary_id')); ?>" class="card">
        <h2 class="card-head"><?php echo e(t('glossary')); ?></h2>
        <div class="card-body">
          <?php render_terms(t('glossary_items')); ?>

        </div>
      </section>
    </main>

    <aside class="col-side col-left" aria-label="<?php echo e(t('usage')); ?>">
      <section class="card">
        <h2 class="card-head"><?php echo e(t('how_to')); ?></h2>
        <div class="card-body">
          <ol class="steps">
<?php foreach (t('how_to_steps') as $item): ?>
            <li><?php echo e($item); ?></li>
<?php endforeach; ?>
          </ol>
        </div>
      </section>
      <section class="card">
        <h2 class="card-head"><?php echo e(t('freshness')); ?></h2>
        <div class="card-body">
          <ul class="stat-list">
            <li>WHOIS: <?php echo e(t('freshness_before')); ?> <b>12</b> <?php echo e(t('hours')); ?></li>
            <li>SSL: <?php echo e(t('freshness_before')); ?> <b>6</b> <?php echo e(t('hours')); ?></li>
          </ul>
        </div>
      </section>
<?php if ($recentLookups): ?>
      <section class="card">
        <h2 class="card-head"><?php echo e(t('recent')); ?></h2>
        <ul class="link-list">
<?php foreach ($recentLookups as $recent): ?>
          <li><a href="<?php echo e(lookup_path(LANGUAGE, $recent['type'], $recent['domain'])); ?>"><span><?php echo e($recent['domain']); ?></span> <small><?php echo e(strtoupper($recent['type'])); ?></small></a></li>
<?php endforeach; ?>
        </ul>
      </section>
<?php endif; ?>
    </aside>

    <aside class="col-side col-right" aria-label="<?php echo e(t('extras')); ?>">
      <section class="promo" id="api">
        <h2><?php echo e(t('api_heading')); ?></h2>
        <p><?php echo e(t('api_text')); ?></p>
        <a class="btn btn-white" href="/api/v1/<?php echo $pageType; ?>?domain=example.com"><?php echo e(t('api_button')); ?></a>
      </section>
      <section class="card">
        <h2 class="card-head"><?php echo e(t('mcp_heading')); ?></h2>
        <div class="card-body">
          <p><?php echo e(t('mcp_text')); ?></p>
          <p><a href="<?php echo GUIDE_PATHS[LANGUAGE]; ?>"><?php echo e(t('mcp_link')); ?></a></p>
        </div>
      </section>
      <section class="card" id="<?php echo e(t('status_codes_id')); ?>">
        <h2 class="card-head"><?php echo e(t('status_codes')); ?></h2>
        <div class="card-body">
          <?php render_terms(t('status_items')); ?>

        </div>
      </section>
    </aside>
  </div>

  <footer class="site-foot">
    <p><?php echo e(t('credit')); ?></p>
<?php render_privacy_link(); ?>
    <button class="btn ticker-switch" type="button" id="ticker-switch"><?php echo e(t('script')['stopTicker']); ?></button>
  </footer>
</div>

<?php if ($pagePaths[LANGUAGE] === home_path()): ?>
<script type="application/ld+json"><?php echo json_encode(['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'Hermes WHOIS', 'url' => $site_url . '/'], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES); ?></script>
<?php endif; ?>
<script>
  window.HERMES_INITIAL_QUERY = <?php echo json_encode(['domain' => $pageDomain, 'type' => $pageType, 'siteUrl' => $site_url, 'heading' => $pageHeading, 'language' => LANGUAGE, 'texts' => t('script'), 'csrfToken' => $_SESSION['csrf_token']], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
</script>
<script src="<?php echo asset_url('/js/app.js'); ?>"></script>
</body>
</html>
