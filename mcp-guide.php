<?php
/**
 * Explains the public MCP server and its setup in common clients.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/layout.php';

redirect_to_page_path(GUIDE_PATHS[LANGUAGE]);
ob_start();

$serverUrl = $site_url . '/mcp';
// Two spaces per level keep the lines whole on a phone.
$json = fn (array $value): string => str_replace('    ', '  ', json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$clients = [
    ['Claude Code', t('guide_terminal'), "claude mcp add --transport http hermeswhois $serverUrl"],
    [t('guide_claude'), t('guide_claude_step'), $serverUrl],
    ['ChatGPT', t('guide_chatgpt_step'), $serverUrl],
    ['Cursor', sprintf(t('guide_file'), '~/.cursor/mcp.json'), $json(['mcpServers' => ['hermeswhois' => ['url' => $serverUrl]]])],
    ['VS Code', sprintf(t('guide_project_file'), '.vscode/mcp.json'), $json(['servers' => ['hermeswhois' => ['type' => 'http', 'url' => $serverUrl]]])],
    ['Codex CLI', t('guide_terminal'), "codex mcp add hermeswhois --url $serverUrl"],
    ['Gemini CLI', sprintf(t('guide_file'), '~/.gemini/settings.json'), $json(['mcpServers' => ['hermeswhois' => ['httpUrl' => $serverUrl]]])],
];

function render_code(string $code): void
{
    ?>
          <div class="code">
            <pre tabindex="0"><?php echo e($code); ?></pre>
            <button class="btn" type="button" data-copy><?php echo e(t('copy')); ?></button>
          </div>
    <?php
}

render_page_start(t('guide_heading') . ' - Hermes WHOIS', t('guide_description'), GUIDE_PATHS);
render_site_nav(GUIDE_PATHS[LANGUAGE]);
?>

  <main class="inner stack guide">
    <section class="action-box">
      <h1><?php echo e(t('guide_heading')); ?></h1>
      <p><?php echo e(t('guide_intro')); ?></p>
<?php render_code($serverUrl); ?>
    </section>

<?php foreach ($clients as [$name, $step, $code]): ?>
    <section class="card">
      <h2 class="card-head"><?php echo e($name); ?></h2>
      <div class="card-body stack">
        <p><?php echo e($step); ?></p>
<?php render_code($code); ?>
      </div>
    </section>
<?php endforeach; ?>

    <section class="card">
      <h2 class="card-head"><?php echo e(t('guide_questions')); ?></h2>
      <div class="card-body">
        <ul class="steps">
<?php foreach (t('guide_question_items') as $item): ?>
          <li><?php echo e($item); ?></li>
<?php endforeach; ?>
        </ul>
      </div>
    </section>

    <section class="card">
      <h2 class="card-head"><?php echo e(t('guide_notes')); ?></h2>
      <div class="card-body">
        <ul class="steps">
<?php foreach (t('guide_note_items') as $item): ?>
          <li><?php echo e($item); ?></li>
<?php endforeach; ?>
        </ul>
      </div>
    </section>
  </main>

  <footer class="site-foot">
    <p><?php echo e(t('credit')); ?></p>
<?php render_privacy_link(); ?>
  </footer>
</div>

<script>
  const texts = <?php echo json_encode(['copy' => t('copy'), 'copied' => t('copied'), 'selected' => t('selected')], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE); ?>;

  document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-copy]');
    if (!button) return;

    const code = button.previousElementSibling;
    try {
      await navigator.clipboard.writeText(code.textContent);
      button.textContent = texts.copied;
    } catch (error) {
      // The browser refused the clipboard, so the visitor only has to press the copy keys.
      window.getSelection().selectAllChildren(code);
      button.textContent = texts.selected;
    }
    setTimeout(() => { button.textContent = texts.copy; }, 2000);
  });
</script>
</body>
</html>
<?php
send_cacheable_page(ob_get_clean());
