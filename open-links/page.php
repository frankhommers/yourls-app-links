<?php if (!defined('YOURLS_ABSPATH')) exit; ?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>App Links</title>
    <link rel="stylesheet" href="<?= hmm_open_escape(rtrim(YOURLS_SITE, '/') . '/css/style.css?v=' . (defined('YOURLS_VERSION') ? YOURLS_VERSION : '1')) ?>">
    <style nonce="<?= hmm_open_escape($nonce) ?>">
        .open-links #wrap,.open-links #footer {box-sizing:border-box;width:100%;max-width:950px;margin-left:auto;margin-right:auto}
        .open-links #footer p {box-sizing:border-box;width:100%}
        .open-links main {clear:both;padding:10px 0 20px}
        .open-links p {line-height:1.6}
        .open-links code {overflow-wrap:anywhere}
        .open-links a.button {display:inline-block;font: bold 10px Verdana,Arial;color:#595441;background:#fafafe;border:2px solid #2a85b3;border-radius:3px;padding:5px 10px;text-decoration:none}
        .open-links a.button:hover {background:#e3f3ff}
        .open-links section {margin-top:24px;padding-top:16px;border-top:1px solid #88c0eb}
        .open-links label {display:block;font-weight:bold;margin-bottom:6px}
        .open-links input.text {box-sizing:border-box;width:100%;max-width:560px;padding:6px;font-size:12px}
        .open-links input.button {padding:5px 10px;margin-top:8px}
        .open-links a:focus-visible,.open-links input:focus-visible {outline:2px solid #2a85b3;outline-offset:3px}
        .open-links .error {color:#a00}
        #copy-status {min-height:1.6em}
        .open-links ul.targets {list-style:none;margin:16px 0 0;padding:0}
        .open-links ul.targets li {margin:0 0 14px}
        .open-links ul.targets a.button {font-size:13px;padding:10px 16px;margin-bottom:4px}
        .open-links .values {color:#595441}
    </style>
</head>
<body class="open-links">
<div id="wrap">
    <main>
    <?php if (count($targets) > 1): ?>
        <h2><?= hmm_open_escape($appLabel) ?></h2>
        <p class="values"><?= hmm_open_escape(implode(' · ', array_map(static fn($k, $v) => $k . ' ' . $v, array_keys($values), $values))) ?></p>
        <ul class="targets">
        <?php foreach ($targets as $t): ?>
            <li><a class="button" href="<?= hmm_open_escape($t['uri']) ?>"><?= hmm_open_escape($t['label']) ?></a><br><code><?= hmm_open_escape($t['uri']) ?></code></li>
        <?php endforeach; ?>
        </ul>
    <?php elseif ($target): ?>
        <p>Your browser may ask for permission. If nothing happens, use the button below.</p>
        <a class="button" id="launch" href="<?= hmm_open_escape($target) ?>">Open in app</a>
        <?php if ($autoOpen && $delay > 0): ?>
        <p id="countdown" data-delay="<?= $delay ?>" role="status" aria-live="polite">Opening in <span id="seconds"><?= $delay ?></span> s… <a href="#" id="stay">Stay on this page</a></p>
        <?php endif; ?>
        <p><code id="destination"><?= hmm_open_escape($target) ?></code></p>
    <?php else: ?>
        <h2>Link unavailable</h2>
        <p class="error" role="alert"><?= hmm_open_escape($error) ?></p>
    <?php endif; ?>
    <?php if (($target || count($targets) > 1) && $shortUrl !== ''): ?>
        <section aria-label="Short link">
            <label for="short-url">Short link</label>
            <input class="text" id="short-url" readonly value="<?= hmm_open_escape($shortUrl) ?>" spellcheck="false">
            <br><input class="button" type="button" id="copy-short-url" value="Copy link">
            <p id="copy-status" role="status" aria-live="polite"></p>
        </section>
    <?php endif; ?>
    <?php if ($canCreate && ($target || count($targets) > 1)): ?>
        <section aria-label="Short link">
            <?php if ($notice !== ''): ?><p class="error" role="alert"><?= hmm_open_escape($notice) ?></p><?php endif; ?>
            <?php if (count($existing) > 1): ?>
            <p>Several short links already point to this destination: <?= hmm_open_escape(implode(', ', $existing)) ?>. Choose which one counts under <a href="<?= hmm_open_escape(hmm_open_admin_url()) ?>">App Links → Linked short URLs</a>.</p>
            <?php else: ?>
            <p><?= $existing ? 'The short link <strong>' . hmm_open_escape($existing[0]) . '</strong> already points to this destination but is not linked to this page yet.' : 'This link has no short link yet.' ?> Only you see this because you are signed in to YOURLS.</p>
            <form method="post">
                <?php yourls_nonce_field('hmm-open-create'); ?>
                <input type="hidden" name="hmm_open" value="create">
                <input class="button" type="submit" id="create-short-url" value="<?= $existing ? 'Use this short link' : 'Create short link' ?>">
            </form>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</main>
</div>
<footer id="footer"><p>App Links for YOURLS · <?= hmm_open_escape(parse_url(YOURLS_SITE, PHP_URL_HOST)) ?></p></footer>
<script nonce="<?= hmm_open_escape($nonce) ?>">
const copy = document.getElementById('copy-short-url');
if (copy) copy.addEventListener('click', async () => {
    const field = document.getElementById('short-url');
    try {
        await navigator.clipboard.writeText(field.value);
        document.getElementById('copy-status').textContent = 'Link copied.';
    } catch {
        field.focus(); field.select();
        document.getElementById('copy-status').textContent = 'Copy the selected link with Ctrl+C or ⌘C.';
    }
});
<?php if ($autoOpen): ?>
const launch = document.getElementById('launch');
const countdown = document.getElementById('countdown');
if (launch && !countdown) location.replace(launch.href);
if (launch && countdown) {
    let left = Number(countdown.dataset.delay);
    const timer = setInterval(() => {
        left -= 1;
        document.getElementById('seconds').textContent = String(left);
        if (left <= 0) { clearInterval(timer); location.replace(launch.href); }
    }, 1000);
    const stop = () => { clearInterval(timer); countdown.textContent = 'Opening stopped.'; };
    document.getElementById('stay').addEventListener('click', (event) => { event.preventDefault(); stop(); });
    const create = document.getElementById('create-short-url');
    if (create) create.form.addEventListener('submit', () => clearInterval(timer));
}
<?php endif; ?>
</script>
</body></html>
