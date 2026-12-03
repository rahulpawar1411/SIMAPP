<?php
/**
 * Technician Home (field).
 *
 * Shows: greeting, KPI cards (installs / AMC due / unused QR / scan), My tasks, AMC list.
 * Nav gated by Access master chip menu_home_view (see User::accessFeatureDefs).
 *
 * Related:
 * @see tasks.php                 Admin assigns store + SIM targets
 * @see app/Models/FieldTask.php  openForUser() progress
 * @see app/Models/AssetTag.php   getStats($zone) → unused QR KPI
 * @see blank_qr.php              QR inventory (link from unused KPI)
 * @see includes/header.php       Sidebar Home link
 * @see includes/footer.php       Mobile bottom-nav Home tab
 */
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;
use App\Config\AppConfig;
use App\Models\Freezer;
use App\Models\FreezerLifecycle;
use App\Models\FieldTask;
use App\Models\AssetTag;
use App\Services\KycScanGate;

AuthService::requireLogin();
$currentUser = AuthService::currentUser();
$isTech = (($currentUser['role'] ?? '') === AppConfig::ROLE_TECHNICIAN);
// Home is technician-only (admins → dashboard)
if (!$isTech) {
    if (($currentUser['role'] ?? '') === AppConfig::ROLE_SUPER_ADMIN) {
        header('Location: index.php');
    } else {
        header('Location: profiles.php');
    }
    exit;
}
if (!AuthService::canFeature('menu_home_view')) {
    header('Location: profiles.php');
    exit;
}
$uid = (int)($currentUser['id'] ?? 0);
$areaScope = AuthService::areaScope();
$areaLabel = trim(
    ($areaScope['zone'] !== '' ? $areaScope['zone'] : '')
    . ($areaScope['city'] !== '' ? ($areaScope['zone'] !== '' ? ' · ' : '') . $areaScope['city'] : '')
);
if ($areaLabel === '') {
    $areaLabel = 'All areas';
}

// Home = totals only (no lists)
$myInstallCount = 0;

try {
    $myInstallCount = Freezer::countFiltered(AuthService::applyAreaToFilters([
        'created_by' => $uid,
    ]));
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'field_home.install_count');
    $myInstallCount = 0;
}

$amcDueCount = 0;
$amcDueList = [];
$amcGapMonths = (int)FreezerLifecycle::KYC_GAP_MONTHS;
try {
    $amcStats = FreezerLifecycle::dashboardKycStats(8, [
        'zone' => $areaScope['zone'] ?? '',
        'city' => $areaScope['city'] ?? '',
    ]);
    $amcDueCount = (int)($amcStats['pending'] ?? 0);
    $amcDueList = is_array($amcStats['pending_list'] ?? null) ? $amcStats['pending_list'] : [];
    $amcGapMonths = (int)($amcStats['gap_months'] ?? $amcGapMonths);
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'field_home.amc_due');
}

$myTasks = [];
try {
    FieldTask::ensureTable();
    $myTasks = FieldTask::openForUser($uid);
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'field_home.tasks');
    $myTasks = [];
}

// Unused blank QR tags for technician zone (all zones if unscoped)
$unusedQrCount = 0;
try {
    AssetTag::ensureTable();
    $qrZone = strtoupper(trim((string)($areaScope['zone'] ?? '')));
    $qrStats = AssetTag::getStats($qrZone);
    $unusedQrCount = (int)($qrStats['unused'] ?? 0);
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'field_home.unused_qr');
    $unusedQrCount = 0;
}
$unusedQrHref = AuthService::canFeature('menu_qr_view') || AuthService::canFeature('menu_qr_create')
    ? ('blank_qr.php' . ($areaScope['zone'] !== '' ? ('?zone=' . urlencode($areaScope['zone']) . '&status=unused') : '?status=unused'))
    : 'qr_scanner.php';

$hour = (int)date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$firstName = trim(explode(' ', (string)($currentUser['name'] ?? 'there'))[0]);

$pageTitle = 'Home';
$bodyClass = 'field-app-page field-home-page';
require_once __DIR__ . '/includes/header.php';
?>

<div class="mapp mapp-dash mapp-home-totals">
    <header class="mapp-hero adash-welcome">
        <div class="mapp-hero-text">
            <p class="mapp-greet"><?= htmlspecialchars($greeting) ?>,</p>
            <h1 class="mapp-name adash-welcome-title"><?= htmlspecialchars($firstName) ?></h1>
            <p class="mapp-role adash-welcome-sub">Technician · <?= htmlspecialchars($areaLabel) ?></p>
        </div>
        <div class="mapp-hero-av mapp-hero-av-alert" aria-hidden="true">
            <?= strtoupper(substr($firstName, 0, 1)) ?>
        </div>
    </header>

    <div class="mapp-kpi mapp-kpi-totals">
        <a class="mapp-kpi-card" href="profiles.php?mine=1">
            <span class="mapp-kpi-label">Total installations</span>
            <strong><?= number_format($myInstallCount) ?></strong>
        </a>
        <a class="mapp-kpi-card" href="profiles.php?kyc=pending">
            <span class="mapp-kpi-label">AMC due</span>
            <strong><?= number_format($amcDueCount) ?></strong>
        </a>
        <a class="mapp-kpi-card" href="<?= htmlspecialchars($unusedQrHref) ?>">
            <span class="mapp-kpi-label">Unused QR<?= $areaScope['zone'] !== '' ? ' · ' . htmlspecialchars($areaScope['zone']) : '' ?></span>
            <strong><?= number_format($unusedQrCount) ?></strong>
        </a>
        <a class="mapp-kpi-card" href="qr_scanner.php">
            <span class="mapp-kpi-label">Add new</span>
            <strong>Scan</strong>
        </a>
    </div>

    <?php if ($myTasks): ?>
    <section class="mapp-edit-req-card mapp-tasks-card" id="my-tasks" aria-label="My tasks">
        <div class="mapp-edit-req-head">
            <h2>My tasks</h2>
            <span class="badge badge-primary"><?= count($myTasks) ?></span>
        </div>
        <p class="mapp-task-hint">Your target: store profile + freezer SIM. Counts update here as you complete work.</p>
        <ul class="mapp-task-list">
            <?php foreach ($myTasks as $task): ?>
                <?php
                $tp = $task['progress'] ?? [];
                $zoneLbl = ucfirst(strtolower((string)($task['zone'] ?? '')));
                $stDone = (int)($tp['stores_done'] ?? 0);
                $stTarget = (int)($task['store_target'] ?? 0);
                $fzDone = (int)($tp['freezers_done'] ?? 0);
                $fzTarget = (int)($task['freezer_target'] ?? 0);
                ?>
                <li class="mapp-task-item">
                    <div class="mapp-task-top">
                        <strong><?= htmlspecialchars($zoneLbl) ?> · Profile + SIM</strong>
                    </div>
                    <div class="mapp-task-meta">
                        <?php if ($stTarget > 0): ?>
                            <span>Stores <strong><?= $stDone ?>/<?= $stTarget ?></strong></span>
                        <?php endif; ?>
                        <?php if ($fzTarget > 0): ?>
                            <span>SIM <strong><?= $fzDone ?>/<?= $fzTarget ?></strong></span>
                        <?php endif; ?>
                    </div>
                    <?php if (!empty($task['notes'])): ?>
                        <p class="mapp-task-note"><?= htmlspecialchars((string)$task['notes']) ?></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <a href="qr_scanner.php" class="btn btn-primary mapp-btn" style="margin-top:0.75rem;width:100%;">Scan QR — profile + SIM</a>
    </section>
    <?php endif; ?>

    <?php if ($amcDueCount > 0): ?>
    <a href="profiles.php?kyc=pending" class="mapp-kyc-alert">
        <span class="mapp-alert-dot" aria-hidden="true"></span>
        <div>
            <strong>AMC alert</strong>
            <span><?= (int)$amcDueCount ?> freezer<?= $amcDueCount === 1 ? '' : 's' ?> — alert <?= (int)FreezerLifecycle::KYC_ALERT_LEAD_MONTHS ?> month before due (cycle <?= (int)$amcGapMonths ?> mo) · <?= htmlspecialchars($areaLabel) ?></span>
        </div>
        <span class="mapp-banner-cta">Open list</span>
    </a>
    <?php if (!empty($amcDueList)): ?>
    <section class="mapp-edit-req-card" aria-label="AMC due list">
        <div class="mapp-edit-req-head">
            <h2>Due for AMC</h2>
            <span class="badge badge-warning"><?= (int)$amcDueCount ?></span>
        </div>
        <ul class="mapp-due-list">
            <?php foreach ($amcDueList as $dueRow):
                $dueFid = (int)($dueRow['id'] ?? 0);
                $dueUid = (string)($dueRow['unique_freezer_id'] ?? '');
                $dueStore = trim((string)($dueRow['store_name'] ?? ''));
                $dueCity = trim((string)($dueRow['city'] ?? ''));
                $dueWhen = (string)($dueRow['next_kyc_due'] ?? '');
                $dueWhenLabel = ($dueWhen !== '' && strtotime($dueWhen)) ? date('d M Y', strtotime($dueWhen)) : '—';
                $isOverdueNow = ($dueWhen !== '' && strtotime($dueWhen) !== false && strtotime($dueWhen) <= strtotime(date('Y-m-d')));
                $dueTag = $isOverdueNow ? 'Overdue' : 'Due soon';
                $doAmcHref = KycScanGate::scannerUrl([
                    'id' => $dueFid,
                    'unique_freezer_id' => $dueUid,
                ]);
                ?>
                <li>
                    <a href="profile_view.php?id=<?= urlencode($dueUid !== '' ? $dueUid : (string)$dueFid) ?>&tab=amc">
                        <strong><?= htmlspecialchars($dueStore !== '' ? $dueStore : 'Store') ?></strong>
                        <span class="mapp-due-id"><?= htmlspecialchars($dueUid !== '' ? $dueUid : ('#' . $dueFid)) ?></span>
                        <span class="mapp-due-meta"><?= htmlspecialchars(trim($dueCity . ' · ' . $dueTag . ' ' . $dueWhenLabel, ' ·')) ?></span>
                    </a>
                    <a class="mapp-due-go" href="<?= htmlspecialchars($doAmcHref) ?>">Do AMC</a>
                </li>
            <?php endforeach; ?>
        </ul>
    </section>
    <?php endif; ?>
    <?php endif; ?>

    <div class="mapp-actions mapp-actions-row">
        <a href="qr_scanner.php" class="btn btn-primary mapp-btn">Scan QR — fill data</a>
        <a href="profiles.php" class="btn btn-secondary mapp-btn">Freezer Assets</a>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
