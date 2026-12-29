<?php
/**
 * Tells visitors what the site stores. Change the texts when the code stores something else.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

redirect_to_page_path(PRIVACY_PATHS[LANGUAGE]);
ob_start();

render_page_start(t('privacy_heading') . ' - Hermes WHOIS', t('privacy_description'), PRIVACY_PATHS);
render_site_nav(PRIVACY_PATHS[LANGUAGE]);
?>

  <main class="inner stack guide">
    <h1><?php echo e(t('privacy_heading')); ?></h1>
    <p><?php echo e(t('privacy_intro')); ?></p>

<?php foreach (t('privacy_sections') as $heading => $items): ?>
    <section class="card">
      <h2 class="card-head"><?php echo e($heading); ?></h2>
      <div class="card-body">
        <ul class="steps">
<?php foreach ($items as $item): ?>
          <li><?php echo e($item); ?></li>
<?php endforeach; ?>
        </ul>
      </div>
    </section>
<?php endforeach; ?>
  </main>

  <footer class="site-foot">
    <p><?php echo e(t('credit')); ?></p>
  </footer>
</div>
</body>
</html>
<?php
send_cacheable_page(ob_get_clean());
