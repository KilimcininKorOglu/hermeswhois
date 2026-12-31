<?php
/**
 * The page parts that the public pages and the admin panel share: the theme and the ticker.
 */

// The color of the browser bar in each theme, the same as --color-surface-high in css/retro.css.
const THEME_COLORS = ['light' => '#D4D0C8', 'dark' => '#45423C'];

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * Returns the theme that the visitor chose, or null when the page follows the device.
 */
function page_theme(): ?string
{
    $theme = $_COOKIE['theme'] ?? null;

    return is_string($theme) && isset(THEME_COLORS[$theme]) ? $theme : null;
}

/**
 * Returns the theme attribute of the html element. The server writes it, so no page flashes in the wrong theme.
 */
function theme_attribute(): string
{
    $theme = page_theme();

    return $theme === null ? '' : ' data-theme="' . $theme . '"';
}

function render_theme_colors(): void
{
    $theme = page_theme();

    if ($theme !== null) {
        echo '  <meta name="theme-color" content="', THEME_COLORS[$theme], '">', "\n";
        return;
    }

    foreach (THEME_COLORS as $scheme => $color) {
        echo '  <meta name="theme-color" media="(prefers-color-scheme: ', $scheme, ')" content="', $color, '">', "\n";
    }
}

/**
 * Prints the button that js/theme.js handles.
 */
function render_theme_button(string $label): void
{
    ?>
    <button class="btn theme-button" id="theme-button" type="button" aria-label="<?php echo e($label); ?>" title="<?php echo e($label); ?>">
      <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true"><circle cx="8" cy="8" r="6.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M8 1.5a6.5 6.5 0 0 1 0 13z" fill="currentColor"/></svg>
    </button>
    <?php
}

/**
 * Prints the ticker. The second copy of the items closes the gap at the end of a pass.
 */
function render_ticker(string $label, array $items): void
{
    $list = '<li>' . implode('</li><li>', array_map('e', $items)) . '</li>';
    ?>
  <div class="ticker on-blue" tabindex="0" role="region" aria-label="<?php echo e($label); ?>">
    <div class="ticker-track">
      <ul><?php echo $list; ?></ul>
      <ul aria-hidden="true" inert><?php echo $list; ?></ul>
    </div>
  </div>
    <?php
}
