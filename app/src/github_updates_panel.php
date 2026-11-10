<?php
// Included only from the permission-protected Package Manager page.
$githubRelease = setting_value('updates.github_release', null);
$githubTokenSaved = (string) setting_value('updates.github_token', '') !== '';
?>
<section class="panel">
    <div class="panel-header"><div><h2>Update from GitHub</h2><p>Get stable PrintPilot releases from <?= e(PRINTPILOT_GITHUB_REPOSITORY) ?>.</p></div><span class="badge badge-success">Installed <?= e(app_version()) ?></span></div>
    <form method="post" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="github_check_update">
        <button class="button primary" type="submit">Check for updates</button>
    </form>
    <?php if (is_array($githubRelease)): $githubNewer = version_compare((string) $githubRelease['version'], app_version(), '>'); ?>
        <div class="callout"><strong><?= $githubNewer ? 'Update available: ' . e((string) $githubRelease['version']) : 'You are up to date' ?></strong><p>Last checked <?= e((string) $githubRelease['checked_at']) ?> UTC. Downloaded updates must pass validation before installation.</p></div>
        <?php if ($githubNewer): ?>
            <?php if (!empty($githubRelease['notes'])): ?><details><summary>Release notes</summary><p style="white-space:pre-wrap"><?= e((string) $githubRelease['notes']) ?></p></details><?php endif; ?>
            <form method="post" class="inline-form" onsubmit="this.querySelector('button').disabled=true; this.querySelector('button').textContent='Downloading…';">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="github_download_update">
                <input type="hidden" name="release_version" value="<?= e((string) $githubRelease['version']) ?>">
                <button class="button primary" type="submit">Download update (<?= e(human_bytes($githubRelease['size'])) ?>)</button>
            </form>
        <?php endif; ?>
    <?php else: ?><p class="muted">Check for updates to see the latest published release.</p><?php endif; ?>
    <details<?= $githubTokenSaved ? '' : ' open' ?>><summary>Private repository access — <?= $githubTokenSaved ? 'token saved' : 'not configured' ?></summary>
        <p>For this private repository, use a fine-grained GitHub token with access only to Comtech8080/PrintPilot and Contents: Read-only. The token is encrypted on this server. Public repositories do not need a token.</p>
        <form method="post" class="form-stack" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="action" value="github_save_access">
            <label>GitHub access token<input type="password" name="github_token" autocomplete="new-password" maxlength="255" placeholder="<?= $githubTokenSaved ? 'Leave blank to keep the saved token' : 'Paste your read-only token' ?>"></label>
            <label><input type="checkbox" name="remove_github_token" value="1"> Remove saved token</label>
            <button class="button secondary" type="submit">Save GitHub access</button>
        </form>
    </details>
</section>
