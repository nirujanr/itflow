<?php

/*
 * NiroGEN - Admin > Settings > Warranty Lookup: the Lenovo and Dell keys the warranty lookup asks
 * with (kept encrypted), trying them, a lookup now, and how the lookups stand. The lookup itself
 * is nirogen/warranty/warranty.php; it runs each night (Maintenance > Cron).
 *
 * Posts come back to this page: admin/post.php only loads admin/post/, which upstream owns.
 */

// The admin pages' includes are relative to admin/
chdir(__DIR__ . '/..');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_once $_SERVER['DOCUMENT_ROOT'] . '/config.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/functions.php';
    require_once $_SERVER['DOCUMENT_ROOT'] . '/includes/check_login.php';
    enforceAdminPermission();
    validateCSRFToken();
    $back = '/admin/custom/nirogen_warranty.php';

    if (isset($_POST['nirogen_warranty_save'])) {
        $labels = [
            'warranty_lenovo_client_id' => 'Lenovo ClientID',
            'warranty_dell_client_id' => 'Dell client ID',
            'warranty_dell_client_secret' => 'Dell client secret',
        ];
        $lines = [];
        foreach ($labels as $key => $label) {
            $typed = trim((string) ($_POST[$key] ?? ''));
            $clear = !empty($_POST["{$key}_clear"]);
            if ($clear && nirogenSetting($key) !== '') {
                nirogenSecretSet($key, '');
                $lines[] = "$label removed";
            } elseif ($typed !== '' && $typed !== nirogenSecret($key)) {
                if (!nirogenSecretSet($key, $typed)) {
                    flashAlert('Nothing saved - this ITFlow has no key to encrypt secrets with (config.php).', 'error');
                    redirect($back);
                }
                $lines[] = "$label set";
            }
        }
        settingsSaid('nirogen_warranty', $lines);
        redirect($back);
    }

    if (isset($_POST['nirogen_warranty_test'])) {
        $maker = (string) $_POST['nirogen_warranty_test'];
        if (isset(nirogenWarrantyMakers()[$maker])) {
            $test = nirogenWarrantyTest($maker);
            flashAlert(escapeHtml($test['text']), $test['ok'] ? 'success' : 'error');
        }
        redirect($back);
    }

    if (isset($_POST['nirogen_warranty_run'])) {
        set_time_limit(150);
        $run = nirogenWarrantyRun(90);
        logAudit('Settings', 'Edit', escapeSql("$session_name ran the warranty lookup: " . $run['note']));
        flashAlert(escapeHtml($run['note']), $run['ok'] ? 'success' : 'error');
        redirect($back);
    }

    redirect($back);
}

require_once "includes/inc_all_admin.php";

echo settingsPageStart('nirogen_warranty');

$warranty_summary = nirogenWarrantySummary();
$warranty_recent = nirogenWarrantyRecent(50);
$warranty_set = fn ($key) => nirogenSetting($key) !== '';
$warranty_any_ready = (bool) array_filter(array_column($warranty_summary, 'ready'));

/** A key's field - blank keeps what is saved, with a box to remove it. */
$warranty_key_field = function (string $key, string $label, string $icon, string $help) use ($warranty_set) {
    $saved = $warranty_set($key);
    ob_start(); ?>
    <div class="mb-3">
        <label class="form-label" for="<?= escapeHtml($key) ?>"><?= escapeHtml($label) ?></label>
        <div class="input-group">
            <span class="input-group-text"><i class="fas fa-fw <?= escapeHtml($icon) ?>"></i></span>
            <input type="password" class="form-control" id="<?= escapeHtml($key) ?>" name="<?= escapeHtml($key) ?>" autocomplete="new-password"
                placeholder="<?= $saved ? 'Saved - type a new one to replace it' : 'Not set' ?>">
            <?php if ($saved) { ?>
                <span class="input-group-text">
                    <input class="form-check-input mt-0 me-2" type="checkbox" name="<?= escapeHtml($key) ?>_clear" value="1" id="<?= escapeHtml($key) ?>_clear">
                    <label class="small mb-0" for="<?= escapeHtml($key) ?>_clear">Remove</label>
                </span>
            <?php } ?>
        </div>
        <div class="form-text"><?= $help ?></div>
    </div>
    <?php return ob_get_clean();
};

?>

<form action="/admin/custom/nirogen_warranty.php" method="post" autocomplete="off" data-settings-form>
    <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">

    <div class="card itflow-settings-card">
        <div class="card-body">

            <?= settingsSectionStart('lenovo', 'Lenovo', 'Lenovo\'s warranty API, with a ClientID Lenovo gives you - ask your Lenovo partner representative or Lenovo support for warranty API access. Lenovo\'s support website turns automated lookups away, so a ClientID is needed.') ?>
                <?= $warranty_key_field('warranty_lenovo_client_id', 'ClientID', 'fa-id-badge', 'Kept encrypted with this ITFlow\'s own key.') ?>
                <?php if ($warranty_set('warranty_lenovo_client_id')) { ?>
                    <button type="submit" name="nirogen_warranty_test" value="lenovo" class="btn btn-outline-secondary btn-sm" formnovalidate><i class="fas fa-plug me-2"></i>Try the ClientID</button>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('dell', 'Dell', 'Dell\'s Warranty API, with a client ID and secret from <a href="https://tdm.dell.com/portal" target="_blank" rel="noopener">Dell TechDirect</a> - sign up, then request API access for Warranty. Dell usually approves it within a few days.') ?>
                <?= $warranty_key_field('warranty_dell_client_id', 'Client ID', 'fa-id-badge', '') ?>
                <?= $warranty_key_field('warranty_dell_client_secret', 'Client secret', 'fa-key', 'Both kept encrypted with this ITFlow\'s own key.') ?>
                <?php if ($warranty_set('warranty_dell_client_id') && $warranty_set('warranty_dell_client_secret')) { ?>
                    <button type="submit" name="nirogen_warranty_test" value="dell" class="btn btn-outline-secondary btn-sm" formnovalidate><i class="fas fa-plug me-2"></i>Try the keys</button>
                <?php } ?>
            <?= settingsSectionEnd() ?>

            <?= settingsSectionStart('how', 'How it works', 'Each night, every Lenovo and Dell asset with a serial number is looked up, and its warranty date filled in. A date typed in by hand is never changed. Each asset is asked again every ' . NIROGEN_WARRANTY_RECHECK_DAYS . ' days, so bought extensions show up.') ?>
                <p class="small mb-2">The date shows on the asset, flags warranties running out, and feeds the Renewals report and each client's overview. The asset's history says when it was filled in, and from which maker.</p>
                <p class="small mb-0 text-body-secondary">Virtual machines and other makes are left out - their dates stay for you to fill in.</p>
            <?= settingsSectionEnd() ?>

            <?= settingsSaveBar('nirogen_warranty_save') ?>
        </div>
    </div>
</form>

<div class="card mt-3">
    <div class="card-header d-flex align-items-center">
        <h2 class="h6 mb-0 me-auto"><i class="fas fa-fw fa-chart-bar me-2"></i>Lookups</h2>
        <?php if ($warranty_any_ready) { ?>
            <form action="/admin/custom/nirogen_warranty.php" method="post" class="mb-0">
                <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
                <button type="submit" name="nirogen_warranty_run" value="1" class="btn btn-primary btn-sm" data-loading-text="Looking up...">
                    <i class="fas fa-sync me-2"></i>Look up now
                </button>
            </form>
        <?php } ?>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <?php foreach ($warranty_summary as $warranty_maker) { ?>
                <div class="col-md-6">
                    <div class="border rounded p-3 h-100">
                        <div class="d-flex align-items-center mb-2">
                            <strong class="me-auto"><?= escapeHtml($warranty_maker['name']) ?></strong>
                            <?php if ($warranty_maker['ready']) { ?>
                                <span class="badge text-bg-success">Keys set</span>
                            <?php } else { ?>
                                <span class="badge text-bg-secondary">No keys yet</span>
                            <?php } ?>
                        </div>
                        <div class="small">
                            <?= intval($warranty_maker['assets']) ?> asset<?= $warranty_maker['assets'] === 1 ? '' : 's' ?> with a serial number<br>
                            <?php if ($warranty_maker['found']) { ?>
                                <span class="text-success-emphasis"><?= intval($warranty_maker['active']) ?> covered</span>,
                                <span class="text-danger-emphasis"><?= intval($warranty_maker['expired']) ?> expired</span><br>
                            <?php } ?>
                            <?php if ($warranty_maker['not_found']) { ?><?= intval($warranty_maker['not_found']) ?> not known to <?= escapeHtml($warranty_maker['name']) ?><br><?php } ?>
                            <?php if ($warranty_maker['error']) { ?><span class="text-danger-emphasis"><?= intval($warranty_maker['error']) ?> failed - tried again tomorrow</span><br><?php } ?>
                            <?php if ($warranty_maker['never']) { ?><span class="text-body-secondary"><?= intval($warranty_maker['never']) ?> not looked up yet</span><?php } ?>
                        </div>
                    </div>
                </div>
            <?php } ?>
        </div>
    </div>
    <?php if ($warranty_recent) { ?>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="text-nowrap">
                    <tr><th>Asset</th><th>Client</th><th>Serial</th><th>Answer</th><th>Warranty until</th><th>On the asset</th><th>Looked up</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($warranty_recent as $row) {
                        $on_asset = $row['asset_warranty_expire'] ? substr($row['asset_warranty_expire'], 0, 10) : '';
                        $by_hand = $row['nw_status'] === 'found' && $on_asset !== '' && $on_asset !== (string) $row['nw_end']; ?>
                        <tr>
                            <td><a href="/agent/asset.php?client_id=<?= intval($row['asset_client_id']) ?>&asset_id=<?= intval($row['nw_asset_id']) ?>"><?= escapeHtml($row['asset_name']) ?></a></td>
                            <td><?= escapeHtml((string) $row['client_name']) ?></td>
                            <td><code><?= escapeHtml($row['nw_serial']) ?></code> <span class="text-body-secondary small"><?= escapeHtml(nirogenWarrantyMakers()[$row['nw_maker']]['name'] ?? '') ?></span></td>
                            <td>
                                <?php if ($row['nw_status'] === 'found') { ?>
                                    <span title="<?= escapeHtml($row['nw_description']) ?>"><?= escapeHtml($row['nw_description'] !== '' ? $row['nw_description'] : 'Found') ?></span>
                                <?php } elseif ($row['nw_status'] === 'not_found') { ?>
                                    <span class="text-body-secondary" title="<?= escapeHtml($row['nw_error']) ?>">Not known to the maker</span>
                                <?php } else { ?>
                                    <span class="text-danger-emphasis"><?= escapeHtml($row['nw_error'] !== '' ? $row['nw_error'] : 'Failed') ?></span>
                                <?php } ?>
                            </td>
                            <td class="text-nowrap"><?= $row['nw_end'] ? escapeHtml($row['nw_end']) : '-' ?></td>
                            <td class="text-nowrap"><?= $on_asset !== '' ? escapeHtml($on_asset) : '-' ?><?php if ($by_hand) { ?> <span class="badge text-bg-light border" title="Typed in by hand - the lookup leaves it">by hand</span><?php } ?></td>
                            <td class="text-nowrap text-body-secondary small"><?= escapeHtml((string) $row['nw_checked_at']) ?></td>
                        </tr>
                    <?php } ?>
                </tbody>
            </table>
        </div>
    <?php } elseif ($warranty_any_ready) { ?>
        <div class="card-footer small text-body-secondary">Nothing looked up yet - press Look up now, or wait for tonight's run.</div>
    <?php } else { ?>
        <div class="card-footer small text-body-secondary">Add Lenovo's or Dell's keys above to start.</div>
    <?php } ?>
</div>

<?php
require_once "../includes/footer.php";
