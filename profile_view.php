<?php
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;
use App\Config\AppConfig;
use App\Models\Freezer;
use App\Models\FreezerLifecycle;
use App\Models\AssetTag;
use App\Models\IoTDevice;
use App\Services\QRCodeService;
use App\Services\KycScanGate;

AuthService::requireLogin();
AuthService::requirePermission('view');
$currentUser = AuthService::currentUser();
$csrfToken = AuthService::generateCsrfToken();
Freezer::ensureSimColumns();

$idParam = $_GET['id'] ?? null;
if (!$idParam) {
    header("Location: profiles.php");
    exit;
}

// Find freezer either by numeric ID or unique ID string
if (is_numeric($idParam)) {
    $freezer = Freezer::findById((int)$idParam);
} else {
    $freezer = Freezer::findByUniqueId($idParam);
}

if (!$freezer) {
    http_response_code(404);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Not found</title></head><body>'
        . '<h1>Profile not found</h1>'
        . '<p>The requested freezer profile could not be found.</p>'
        . '<p><a href="profiles.php">Back to Assets</a></p></body></html>';
    exit;
}

// Technicians with zone/city assignment cannot open out-of-area profiles
AuthService::requireAreaAccess(
    $freezer['store_zone'] ?? $freezer['zone'] ?? null,
    $freezer['store_city'] ?? null,
    'profiles.php'
);

// Generate QR Code if file doesn't exist
$qrPath = $freezer['qr_code_path'];
if (!$qrPath || !file_exists(__DIR__ . '/' . $qrPath)) {
    $qrGen = QRCodeService::generateAndSave($freezer['unique_freezer_id']);
    $qrPath = $qrGen['file_path'];
}

// Fetch IoT telemetry (when enabled)
$telemetryHistory = [];
$latestTelemetry = null;
if (AppConfig::IOT_ENABLED) {
    $telemetryHistory = IoTDevice::getRecentTelemetry($freezer['id'], 15);
    $latestTelemetry = IoTDevice::getLatestTelemetry($freezer['id']);
}

FreezerLifecycle::ensureOpenPlacement($freezer);
$placementHistory = FreezerLifecycle::placementHistory((int)$freezer['id']);
$lifecycleTimeline = FreezerLifecycle::buildTimeline((int)$freezer['id']);
$isAdminUser = AuthService::hasRole(AppConfig::ROLE_SUPER_ADMIN);

// Tag inventory row for this freezer (Tag code / Status / Batch / Linked freezer / Created)
try {
    $profileAssetTag = AssetTag::ensureForFreezer(
        (int)$freezer['id'],
        isset($currentUser['id']) ? (int)$currentUser['id'] : null
    );
} catch (Throwable $e) {
    $profileAssetTag = AssetTag::findByFreezerId((int)$freezer['id']);
}
if ($profileAssetTag && !empty($profileAssetTag['qr_code_path']) && file_exists(__DIR__ . '/' . $profileAssetTag['qr_code_path'])) {
    $qrPath = $profileAssetTag['qr_code_path'];
}

$viewPhone = trim((string)($freezer['phone_number'] ?? ''));
if ($viewPhone !== '' && !str_starts_with($viewPhone, '+')) {
    $d = preg_replace('/\D/', '', $viewPhone);
    if (strlen($d) === 10) {
        $viewPhone = '+91' . $d;
    }
}
$aadhar = preg_replace('/\D/', '', (string)($freezer['aadhar_number'] ?? ''));
$aadharDisplay = strlen($aadhar) === 12
    ? (substr($aadhar, 0, 4) . '-' . substr($aadhar, 4, 4) . '-' . substr($aadhar, 8, 4))
    : 'N/A';
$storeFrontOk = !empty($freezer['image_store_front']) && file_exists(__DIR__ . '/' . $freezer['image_store_front']);

$hasGps = !empty($freezer['store_latitude']) && !empty($freezer['store_longitude']);
$storeMapsLink = trim((string)($freezer['store_location_link'] ?? ''));
if ($storeMapsLink === '' && $hasGps) {
    $storeMapsLink = 'https://maps.google.com/?q=' . rawurlencode($freezer['store_latitude'] . ',' . $freezer['store_longitude']);
}
$storeAddressLine = trim(implode(', ', array_filter([
    trim((string)($freezer['store_address'] ?? '')),
    trim((string)($freezer['store_city'] ?? '')),
    trim((string)($freezer['store_state'] ?? '')),
])));
if (!empty($freezer['store_pincode'])) {
    $storeAddressLine = trim($storeAddressLine . ' - ' . $freezer['store_pincode'], ' -');
}
/** Keep address clean — Unique Freezer ID / QR payload never shown inside Address */
$splitAddressFreezerId = static function (string $text, ?string $knownId = null): array {
    $text = trim($text);
    $fid = trim((string)$knownId);
    $found = null;
    if ($fid !== '' && $text !== '') {
        $escaped = preg_quote($fid, '/');
        if (preg_match('/' . $escaped . '/i', $text)) {
            $found = $fid;
            $text = preg_replace('/' . $escaped . '/i', '', $text);
        }
    }
    // Any DF-/DCF-/CF- freezer id glued into address (start, middle, or end)
    if (preg_match('/((?:DF|DCF|CF)-[A-Z0-9]{2,}(?:-[A-Z0-9]+)+)/i', $text, $m)) {
        $found = $found ?? strtoupper($m[1]);
        $text = preg_replace('/(?:\s*[,;.\-]?\s*)?(?:DF|DCF|CF)-[A-Z0-9]{2,}(?:-[A-Z0-9]+)+/i', '', $text);
    }
    $text = trim(preg_replace('/\s{2,}/', ' ', $text), " \t,;.-");
    return ['address' => $text, 'freezer_id' => $found];
};
$rawStoreAddress = trim((string)($freezer['store_address'] ?? ''));
$heroAddressParts = $splitAddressFreezerId($rawStoreAddress, $freezer['unique_freezer_id'] ?? null);
$lineAddressParts = $splitAddressFreezerId($storeAddressLine, $freezer['unique_freezer_id'] ?? null);
$valOrDash = static function ($v): string {
    $s = trim((string)($v ?? ''));
    return $s !== '' ? $s : '—';
};
/** Title-case place names (WEST/pune → West/Pune); leave codes/numbers as-is */
$displayTitleCase = static function ($v): string {
    $s = trim((string)($v ?? ''));
    if ($s === '' || $s === '—') {
        return $s === '' ? '—' : $s;
    }
    return preg_match('/^[A-Za-z\s\-]+$/', $s) ? ucwords(strtolower($s)) : $s;
};
$cleanHistAddress = static function ($addr) use ($splitAddressFreezerId, $freezer): string {
    $parts = $splitAddressFreezerId(trim((string)($addr ?? '')), $freezer['unique_freezer_id'] ?? null);
    $a = trim((string)($parts['address'] ?? ''));
    return $a !== '' ? $a : '—';
};

$activeTab = $_GET['tab'] ?? 'overview';
if ($activeTab === 'documents' || $activeTab === 'location' || $activeTab === 'freezer_location' || $activeTab === 'freezers') {
    $activeTab = 'overview'; // one freezer per store — no multi-freezer list
}
$allowedTabs = ['overview', 'amc', 'history'];
if (!in_array($activeTab, $allowedTabs, true)) {
    $activeTab = 'overview';
}
$amcHistory = [];
try {
    $amcHistory = FreezerLifecycle::kycHistory((int)$freezer['id'], 50);
} catch (Throwable $e) {
    $amcHistory = [];
}
$amcDoHref = KycScanGate::profileKycUrl($freezer);
$amcStatus = null;
try {
    $amcStatus = FreezerLifecycle::kycStatusForFreezer((int)$freezer['id']);
} catch (Throwable $e) {
    $amcStatus = null;
}
$amcIsOverdue = !empty($amcStatus['due']);
$amcIsAlert = !empty($amcStatus['alert']) || $amcIsOverdue;
$amcNextDueLabel = '';
if (!empty($amcStatus['next_due_at']) && strtotime((string)$amcStatus['next_due_at'])) {
    $amcNextDueLabel = date('d M Y', strtotime((string)$amcStatus['next_due_at']));
}
$amcGapMonths = (int)($amcStatus['gap_months'] ?? FreezerLifecycle::KYC_GAP_MONTHS);
$amcAlertLead = (int)($amcStatus['alert_lead_months'] ?? FreezerLifecycle::KYC_ALERT_LEAD_MONTHS);

$isTechnician = (($currentUser['role'] ?? '') === AppConfig::ROLE_TECHNICIAN);
$editBtnLabel = 'Edit';
$pageTitle = 'Store Profile: ' . ($freezer['outlet_id'] ?? $freezer['store_name']);
$bodyClass = $isTechnician ? 'field-app-page field-shell-page' : 'app-profile-page';
require_once __DIR__ . '/includes/header.php';

$homeHref = $isTechnician ? 'field_home.php' : ($isAdminUser ? 'index.php' : 'profiles.php');
$galleryPhotos = [
    ['path' => $freezer['image_store_front'] ?? '', 'label' => 'Store front'],
    ['path' => $freezer['image_left_side'] ?? '', 'label' => 'Freezer full'],
    ['path' => $freezer['image_aadhar_card'] ?? '', 'label' => 'Aadhaar front'],
    ['path' => $freezer['image_aadhar_back'] ?? '', 'label' => 'Aadhaar back'],
    ['path' => $freezer['image_sim'] ?? '', 'label' => 'SIM'],
];
?>

<nav class="sp-breadcrumb" aria-label="Breadcrumb">
    <a href="<?= htmlspecialchars($homeHref) ?>">Home</a>
    <span>/</span>
    <a href="profiles.php">Assets</a>
    <span>/</span>
    <strong><?= htmlspecialchars($freezer['outlet_id'] ?? '—') ?></strong>
</nav>

<div class="sp-actions field-actions-row">
    <a href="qr_scanner.php" class="btn btn-primary btn-sm"><span class="btn-label-full">Scan QR</span><span class="btn-label-short">Scan</span></a>
    <?php if (AuthService::can('update')): ?>
        <a href="<?= htmlspecialchars($amcDoHref) ?>" class="btn btn-primary btn-sm"><span class="btn-label-full">Do AMC</span><span class="btn-label-short">AMC</span></a>
    <?php endif; ?>
    <a href="qr_print.php?id=<?= urlencode($freezer['unique_freezer_id']) ?>" class="btn btn-outline btn-sm" target="_blank"><span class="btn-label-full">Print QR</span><span class="btn-label-short">Print</span></a>
    <?php if (AuthService::can('update')): ?>
    <a href="profile_edit.php?id=<?= (int)$freezer['id'] ?>" class="btn btn-secondary btn-sm"><?= htmlspecialchars($editBtnLabel) ?></a>
    <?php endif; ?>
    <?php if (AuthService::can('delete')): ?>
        <a href="profile_delete.php?id=<?= (int)$freezer['id'] ?>" class="btn btn-danger btn-sm sp-actions-delete" title="Password required">
            <span class="btn-label-full">Delete</span><span class="btn-label-short">Del</span>
        </a>
    <?php endif; ?>
</div>

<?php if ($isTechnician): ?>
<div class="tech-sticky-bar no-print" aria-label="Technician actions">
    <?php if (AuthService::can('update')): ?>
    <a href="<?= htmlspecialchars($amcDoHref) ?>" class="btn btn-primary">Do AMC</a>
    <a href="profile_edit.php?id=<?= (int)$freezer['id'] ?>" class="btn btn-secondary"><?= htmlspecialchars($editBtnLabel) ?></a>
    <?php endif; ?>
    <a href="field_home.php" class="btn btn-outline">Home</a>
</div>
<?php endif; ?>

<?php if (!empty($_GET['amc_ok'])): ?>
    <div class="alert alert-success app-flash-toast-only" style="margin-bottom:1rem;" data-app-flash="AMC saved." data-app-flash-variant="success">
        AMC saved. See <a href="profile_view.php?id=<?= urlencode((string)$freezer['unique_freezer_id']) ?>&tab=amc">AMC verify history</a>.
    </div>
<?php endif; ?>
<?php if ($amcIsAlert && empty($_GET['amc_ok'])): ?>
    <div class="alert alert-warning" style="margin-bottom:1rem;">
        <?php if ($amcIsOverdue): ?>
            <strong>AMC overdue<?= $amcNextDueLabel !== '' ? ' (due ' . htmlspecialchars($amcNextDueLabel) . ')' : '' ?>.</strong>
        <?php else: ?>
            <strong>AMC alert<?= $amcNextDueLabel !== '' ? ' — due on ' . htmlspecialchars($amcNextDueLabel) : '' ?>.</strong>
            Alert starts <?= (int)$amcAlertLead ?> month before due.
        <?php endif; ?>
        Cycle every <?= (int)$amcGapMonths ?> months
        <?php if (AuthService::hasRole(['super_admin', 'technician'])): ?>
            — <a href="<?= htmlspecialchars($amcDoHref) ?>">Do AMC now</a>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php if (!empty($_GET['edit_locked'])): ?>
    <div class="alert alert-success app-flash-toast-only" style="margin-bottom:1rem;" data-app-flash="Edit locked again. Password will be required next time." data-app-flash-variant="success">
        Edit locked again. Password will be required next time.
    </div>
<?php endif; ?>
<?php if (!empty($_GET['created'])): ?>
    <div class="alert alert-success sp-created-banner">
        <strong>Profile saved.</strong>
        <code><?= htmlspecialchars($freezer['unique_freezer_id']) ?></code>
        <span class="sp-created-actions">
            <a href="qr_print.php?id=<?= urlencode($freezer['unique_freezer_id']) ?>" target="_blank" class="btn btn-sm btn-primary">Print QR</a>
            <?php if ($qrPath): ?>
                <a href="<?= htmlspecialchars($qrPath) ?>" download="<?= htmlspecialchars($freezer['unique_freezer_id']) ?>_QR.svg" class="btn btn-sm btn-outline">Download QR</a>
            <?php endif; ?>
        </span>
    </div>
<?php endif; ?>

<?php if (!empty($_GET['transferred'])): ?>
    <div class="alert alert-success" style="margin-bottom:1rem;">
        Freezer transferred. Placement history updated. Unique Freezer ID unchanged.
        <?php if (!empty($_GET['new_outlet'])): ?>
            New store ID: <strong style="font-family:var(--font-mono);"><?= htmlspecialchars($_GET['new_outlet']) ?></strong>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if (!empty($_GET['from_scan'])): ?>
    <div class="alert alert-success" style="margin-bottom:1rem;">
        QR scan successful — this is the freezer profile.
    </div>
<?php endif; ?>

<?php
$heroZone = trim((string)($freezer['store_zone'] ?? $freezer['zone'] ?? ''));
$heroState = trim((string)($freezer['store_state'] ?? ''));
$heroCity = trim((string)($freezer['store_city'] ?? ''));
$heroPin = trim((string)($freezer['store_pincode'] ?? $freezer['pincode_last3'] ?? ''));
$statusLabel = trim((string)($freezer['status'] ?? '—'));
$statusIsActive = strcasecmp($statusLabel, 'Active') === 0;
?>
<div class="sp-hero-grid">
    <article class="card sp-hero">
        <div class="sp-hero-media">
            <?php if ($storeFrontOk): ?>
                <img src="<?= htmlspecialchars($freezer['image_store_front']) ?>" alt="Store front" class="lightbox-trigger" loading="lazy" decoding="async" data-caption="<?= htmlspecialchars($freezer['store_name']) ?>">
            <?php else: ?>
                <span class="sp-hero-placeholder">No store photo</span>
            <?php endif; ?>
        </div>
        <div class="sp-hero-body">
            <header class="sp-hero-top">
                <h2 class="sp-store-name"><?= htmlspecialchars($freezer['store_name']) ?></h2>
                <span class="badge <?= $statusIsActive ? 'badge-success' : 'badge-warning' ?>"><?= htmlspecialchars($statusIsActive ? 'Active' : ($statusLabel !== '' ? $statusLabel : '—')) ?></span>
            </header>
            <p class="sp-outlet"><?= htmlspecialchars($freezer['outlet_id'] ?? '—') ?></p>
            <div class="sp-details-grid">
                <div><span>Owner / Operator</span><strong><?= htmlspecialchars(($freezer['contact_person'] ?? '') !== '' ? $freezer['contact_person'] : 'N/A') ?></strong></div>
                <div><span>Phone</span><strong><?= htmlspecialchars($viewPhone !== '' ? $viewPhone : 'N/A') ?></strong></div>
                <div><span>Email</span><strong><?= htmlspecialchars(($freezer['store_email'] ?? '') !== '' ? $freezer['store_email'] : 'N/A') ?></strong></div>
                <div><span>Zone</span><strong><?= htmlspecialchars($heroZone !== '' ? $displayTitleCase($heroZone) : '—') ?></strong></div>
                <div><span>State</span><strong><?= htmlspecialchars($heroState !== '' ? $displayTitleCase($heroState) : '—') ?></strong></div>
                <div><span>City</span><strong><?= htmlspecialchars($heroCity !== '' ? $displayTitleCase($heroCity) : '—') ?></strong></div>
                <div><span>PIN</span><strong class="profile-kv-mono"><?= htmlspecialchars($heroPin !== '' ? $heroPin : '—') ?></strong></div>
            </div>
            <div class="sp-address-only">
                <span>Address</span>
                <strong><?= htmlspecialchars($heroAddressParts['address'] !== '' ? $heroAddressParts['address'] : '—') ?></strong>
            </div>
        </div>
    </article>

    <aside class="card sp-qr-card">
        <h3 class="sp-qr-card-title">Asset QR</h3>
        <div class="sp-qr-body">
            <div class="sp-qr-frame">
                <?php if ($qrPath && file_exists(__DIR__ . '/' . $qrPath)): ?>
                    <img src="<?= htmlspecialchars($qrPath) ?>" alt="QR Code">
                <?php else: ?>
                    <span class="sp-qr-missing">QR</span>
                <?php endif; ?>
            </div>
            <?php if ($profileAssetTag): ?>
                <div class="sp-qr-detail">
                    <span>Tag code</span>
                    <strong class="profile-kv-mono"><?= htmlspecialchars($profileAssetTag['tag_code']) ?></strong>
                </div>
            <?php endif; ?>
            <div class="sp-qr-detail">
                <span>Unique Freezer ID</span>
                <strong class="profile-kv-mono"><?= htmlspecialchars($freezer['unique_freezer_id']) ?></strong>
            </div>
            <div class="sp-qr-actions">
                <a href="qr_print.php?id=<?= urlencode($freezer['unique_freezer_id']) ?>" target="_blank" class="btn btn-sm btn-primary">Print QR</a>
                <?php if ($qrPath): ?>
                    <a href="<?= htmlspecialchars($qrPath) ?>" download class="btn btn-sm btn-outline">Download QR</a>
                <?php endif; ?>
            </div>
        </div>
    </aside>
</div>

<nav class="sp-tabs" role="tablist">
    <?php
    $tabs = [
        'overview' => 'Store profile',
        'amc' => 'AMC history (' . count($amcHistory) . ')',
        'history' => 'History',
    ];
    $baseUrl = 'profile_view.php?id=' . urlencode($freezer['unique_freezer_id']);
    foreach ($tabs as $key => $label):
    ?>
        <a href="<?= $baseUrl ?>&tab=<?= $key ?><?= $key === 'history' ? '#store-history' : '' ?>"
           class="sp-tab <?= $activeTab === $key ? 'active' : '' ?>"><?= htmlspecialchars($label) ?></a>
    <?php endforeach; ?>
</nav>

<?php
$renderProfileSection = static function (string $title, array $rows, ?string $headerRightHtml = null): void {
    ?>
    <section class="sp-pro-section">
        <header class="sp-pro-section-head">
            <h3 class="sp-pro-section-title"><?= htmlspecialchars($title) ?></h3>
            <?php if ($headerRightHtml !== null && $headerRightHtml !== ''): ?>
                <div class="sp-pro-section-actions"><?= $headerRightHtml ?></div>
            <?php endif; ?>
        </header>
        <dl class="sp-pro-grid">
            <?php foreach ($rows as $row):
                $label = (string)($row[0] ?? '');
                $value = $row[1] ?? '—';
                $isHtml = !empty($row[2]);
                $wide = !empty($row[3]);
            ?>
                <div class="sp-pro-item<?= $wide ? ' is-wide' : '' ?>">
                    <dt><?= htmlspecialchars($label) ?></dt>
                    <dd><?= $isHtml ? $value : htmlspecialchars((string)$value) ?></dd>
                </div>
            <?php endforeach; ?>
        </dl>
    </section>
    <?php
};

$statusBadge = (($freezer['status'] ?? '') === 'Active')
    ? '<span class="badge badge-success">Active</span>'
    : '<span class="badge badge-warning">' . htmlspecialchars((string)($freezer['status'] ?? '—')) . '</span>';

$tagStatusBadge = '';
if ($profileAssetTag) {
    $tagStatusBadge = (($profileAssetTag['status'] ?? '') === 'assigned')
        ? '<span class="badge badge-success">Assigned</span>'
        : '<span class="badge badge-primary">Unused</span>';
}

$gpsBadge = $hasGps
    ? '<span class="badge badge-success">Recorded</span>'
    : '<span class="badge badge-warning">Not set</span>';

$editBtn = '<a href="profile_edit.php?id=' . (int)$freezer['id'] . '" class="btn btn-sm btn-outline">' . htmlspecialchars($editBtnLabel) . '</a>';

$machineType = trim(($freezer['freezer_type'] ?? '') . (!empty($freezer['type_name']) ? ' — ' . $freezer['type_name'] : '')) ?: '—';
$machineBrand = trim(($freezer['company_code'] ?? '') . (!empty($freezer['brand_name']) ? ' — ' . $freezer['brand_name'] : '')) ?: '—';
$machineCap = !empty($freezer['capacity_litres']) ? ((string)$freezer['capacity_litres'] . ' L') : '—';
$installCombined = trim(($freezer['installation_date'] ?? '') . (!empty($freezer['install_month_year']) ? ' (' . $freezer['install_month_year'] . ')' : '')) ?: '—';

$installerDisplay = trim((string)($freezer['created_by_name'] ?? ''));
if ($installerDisplay === '' && !empty($freezer['created_by'])) {
    try {
        $iu = \App\Models\User::findById((int)$freezer['created_by']);
        $installerDisplay = trim((string)($iu['name'] ?? ''));
    } catch (Throwable $e) {
        $installerDisplay = '';
    }
}
$storeZoneDisp = $displayTitleCase(trim((string)($freezer['store_zone'] ?? $freezer['zone'] ?? '')));
$storeCityDisp = $displayTitleCase(trim((string)($freezer['store_city'] ?? '')));
$storeStateDisp = $displayTitleCase(trim((string)($freezer['store_state'] ?? '')));
$storeAddrDisp = $lineAddressParts['address'] !== '' ? $lineAddressParts['address'] : '—';
if ($hasGps) {
    $storeMapsLink = trim((string)($freezer['store_location_link'] ?? ''));
    if ($storeMapsLink === '') {
        $storeMapsLink = 'https://maps.google.com/?q=' . rawurlencode($freezer['store_latitude'] . ',' . $freezer['store_longitude']);
    }
}
?>

<?php if ($activeTab === 'overview'): ?>
<div class="sp-pro-stack">
<?php
$renderProfileSection('Store', [
    ['Store name', $valOrDash($freezer['store_name'] ?? '')],
    ['Outlet ID', $valOrDash($freezer['outlet_id'] ?? '')],
    ['Customer', $valOrDash($freezer['customer_name'] ?? '')],
    ['Distributor', $valOrDash($freezer['distributor_name'] ?? '')],
    ['Location type', $valOrDash($freezer['location_type'] ?? 'Retail Store')],
    ['Contact', $valOrDash($freezer['contact_person'] ?? '')],
    ['Phone', $viewPhone !== '' ? $viewPhone : '—'],
    ['Email', $valOrDash($freezer['store_email'] ?? '')],
    ['Zone', $storeZoneDisp !== '' ? $storeZoneDisp : '—'],
    ['City', $storeCityDisp !== '' ? $storeCityDisp : '—'],
    ['State', $storeStateDisp !== '' ? $storeStateDisp : '—'],
    ['PIN', $valOrDash($freezer['store_pincode'] ?? '')],
    ['Address', $storeAddrDisp, false, true],
    ['Aadhaar', $aadharDisplay],
    ['FSSAI', $valOrDash($freezer['fssai_number'] ?? '')],
    ['GST', $valOrDash($freezer['gst_number'] ?? '')],
    ['Status', $statusBadge, true],
    ['Install date', (string)($freezer['installation_date'] ?? '—')],
    ['Installed by', $installerDisplay !== '' ? $installerDisplay : '—'],
], $editBtn);

if (AppConfig::ELIXIA_VTS_ENABLED):
    $profileUniqueId = (string)($freezer['unique_freezer_id'] ?? '');
    $storeLocLabel = trim(implode(', ', array_filter([
        $storeAddrDisp !== '—' ? $storeAddrDisp : '',
        $storeCityDisp,
        $storeStateDisp,
        trim((string)($freezer['store_pincode'] ?? '')),
    ], static fn($x) => trim((string)$x) !== '')));
    if ($storeLocLabel === '') {
        $storeLocLabel = $valOrDash($freezer['store_name'] ?? '');
    }
    $storeLocUrl = '';
    if ($hasGps) {
        $storeLocUrl = trim((string)($storeMapsLink ?? ''));
        if ($storeLocUrl === '') {
            $storeLocUrl = 'https://www.google.com/maps?q=' . rawurlencode(
                (string)$freezer['store_latitude'] . ',' . (string)$freezer['store_longitude']
            );
        }
    }
?>
    <section class="sp-pro-section sp-lazy-panel" id="elixia-sim-panel"
             data-unique-id="<?= htmlspecialchars($profileUniqueId) ?>"
             data-store-location="<?= htmlspecialchars($storeLocLabel) ?>"
             data-store-maps-url="<?= htmlspecialchars($storeLocUrl) ?>"
             data-store-last-update="<?= htmlspecialchars($valOrDash($freezer['store_gps_captured_at'] ?? '')) ?>"
             data-enabled="1">
        <div class="sp-pro-section-head">
            <h3 class="sp-pro-section-title">Store &amp; SIM location</h3>
            <div class="sp-pro-section-actions" data-elixia-actions>
                <button type="button" class="btn btn-sm btn-outline" data-elixia-refresh disabled>Refresh</button>
            </div>
        </div>
        <dl class="sp-pro-grid" data-elixia-body>
            <div class="sp-pro-item is-wide">
                <dt>Status</dt>
                <dd>
                    <div class="sp-lazy-loading" role="status" aria-live="polite" style="padding:0.35rem 0;">
                        <div class="sp-lazy-spinner" aria-hidden="true"></div>
                        <p style="margin:0.35rem 0 0;">Loading last update &amp; location from API…</p>
                    </div>
                </dd>
            </div>
        </dl>
    </section>
    <script>
    (function () {
        var panel = document.getElementById('elixia-sim-panel');
        if (!panel) return;
        var body = panel.querySelector('[data-elixia-body]');
        var actions = panel.querySelector('[data-elixia-actions]');
        var uniqueId = panel.getAttribute('data-unique-id') || '';
        var storeLocation = panel.getAttribute('data-store-location') || '';
        var storeMapsUrl = panel.getAttribute('data-store-maps-url') || '';
        var storeLastUpdate = panel.getAttribute('data-store-last-update') || '';
        var loading = false;

        function esc(s) {
            return String(s == null ? '' : s)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;')
                .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        function dash(v) {
            var s = String(v == null ? '' : v).trim();
            return s !== '' ? s : '—';
        }
        function urlRow(label, url) {
            if (url) {
                return '<div class="sp-pro-item is-wide"><dt>' + esc(label) + '</dt><dd>'
                    + '<span class="sp-pro-maps-actions">'
                    + '<a class="sp-pro-link" href="' + esc(url) + '" target="_blank" rel="noopener">' + esc(url) + '</a>'
                    + '<button type="button" class="btn btn-sm btn-outline sp-pro-copy-btn" data-copy="' + esc(url) + '">Copy link</button>'
                    + '</span></dd></div>';
            }
            return '<div class="sp-pro-item is-wide"><dt>' + esc(label) + '</dt><dd>—</dd></div>';
        }
        function topRowsHtml(simLastUpdate, simMapsUrl, apiStatusHtml) {
            var html = '';
            // Top: SIM + Store last update & URLs
            html += '<div class="sp-pro-item is-wide"><dt>SIM last update</dt><dd>' + esc(dash(simLastUpdate)) + '</dd></div>';
            html += urlRow('SIM location URL', simMapsUrl || '');
            html += '<div class="sp-pro-item is-wide"><dt>Store last update</dt><dd>' + esc(dash(storeLastUpdate)) + '</dd></div>';
            html += urlRow('Store location URL', storeMapsUrl || '');
            html += '<div class="sp-pro-item is-wide"><dt>Store location</dt><dd>' + esc(dash(storeLocation)) + '</dd></div>';
            if (apiStatusHtml) {
                html += '<div class="sp-pro-item"><dt>SIM / API status</dt><dd>' + apiStatusHtml + '</dd></div>';
            }
            return html;
        }
        function bindRefresh() {
            var btn = panel.querySelector('[data-elixia-refresh]');
            if (btn) btn.addEventListener('click', function () { load(true); });
        }
        function renderError(msg) {
            if (actions) {
                actions.innerHTML = '<button type="button" class="btn btn-sm btn-outline" data-elixia-refresh>Refresh</button>';
            }
            body.innerHTML = topRowsHtml('—', '', esc(msg || 'No API data'));
            bindRefresh();
        }
        function renderSim(device, active) {
            var lastUpdated = dash(device && device.lastupdated);
            var maps = '';
            if (device && device.maps_url && String(device.maps_url).trim()) {
                maps = String(device.maps_url).trim();
            } else if (device && device.lat != null && device.lng != null && device.lat !== '' && device.lng !== '') {
                maps = 'https://www.google.com/maps?q=' + encodeURIComponent(
                    Number(device.lat).toFixed(6) + ',' + Number(device.lng).toFixed(6)
                );
            }
            var activeBadge = active
                ? '<span class="badge badge-success">Active</span>'
                : '<span class="badge badge-warning">Inactive</span>';
            if (actions) {
                actions.innerHTML = activeBadge
                    + (maps ? ' <a class="btn btn-sm btn-primary" href="' + esc(maps) + '" target="_blank" rel="noopener">SIM Maps</a>' : '')
                    + (storeMapsUrl ? ' <a class="btn btn-sm btn-outline" href="' + esc(storeMapsUrl) + '" target="_blank" rel="noopener">Store Maps</a>' : '')
                    + ' <button type="button" class="btn btn-sm btn-outline" data-elixia-refresh>Refresh</button>';
            }
            body.innerHTML = topRowsHtml(lastUpdated, maps, activeBadge);
            bindRefresh();
        }
        function load(forceRefresh) {
            if (loading) return;
            if (!uniqueId) {
                renderError('Missing Unique Freezer ID.');
                return;
            }
            loading = true;
            if (actions) {
                actions.innerHTML = '<span class="badge badge-secondary">Fetching…</span>'
                    + ' <button type="button" class="btn btn-sm btn-outline" data-elixia-refresh disabled>Refresh</button>';
            }
            body.innerHTML = topRowsHtml('…', '', ''
                + '<div class="sp-lazy-loading" role="status" style="padding:0.35rem 0;">'
                + '<div class="sp-lazy-spinner" aria-hidden="true"></div>'
                + '<p style="margin:0.35rem 0 0;">Loading SIM last update &amp; URL from API…</p>'
                + '</div>');
            bindRefresh();

            var url = 'api/elixia_live.php?unique_id=' + encodeURIComponent(uniqueId)
                + (forceRefresh ? '&refresh=1' : '');
            fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                .then(function (res) { return res.json().then(function (data) { return data; }); })
                .then(function (data) {
                    loading = false;
                    data = data || {};
                    if (!data.ok) {
                        renderError(data.error || 'Could not load Elixia API data.');
                        return;
                    }
                    if (!data.found || !data.device) {
                        renderError(data.error || 'No matching Freezer / Vehicle no. in Elixia API.');
                        return;
                    }
                    renderSim(data.device, !!data.active);
                })
                .catch(function () {
                    loading = false;
                    renderError('Network error loading Elixia API.');
                });
        }
        function scheduleLoad() {
            var run = function () { load(false); };
            if (window.requestIdleCallback) {
                window.requestIdleCallback(run, { timeout: 2000 });
            } else {
                setTimeout(run, 200);
            }
        }
        if ('IntersectionObserver' in window) {
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) return;
                    io.disconnect();
                    scheduleLoad();
                });
            }, { rootMargin: '160px 0px' });
            io.observe(panel);
        } else {
            scheduleLoad();
        }
    })();
    </script>
<?php endif; ?>

<?php
$tagGpsRows = [];
if ($profileAssetTag) {
    $tagGpsRows = array_merge($tagGpsRows, [
        ['Tag code', (string)$profileAssetTag['tag_code']],
        ['Tag status', $tagStatusBadge, true],
        ['Batch', $profileAssetTag['batch_label'] ?: '—'],
        ['Tag created', (string)($profileAssetTag['created_at'] ?? '—')],
    ]);
}
if ($hasGps) {
    $tagGpsRows = array_merge($tagGpsRows, [
        ['Latitude', number_format((float)$freezer['store_latitude'], 6)],
        ['Longitude', number_format((float)$freezer['store_longitude'], 6)],
        ['Accuracy', !empty($freezer['store_gps_accuracy']) ? ('± ' . (string)round((float)$freezer['store_gps_accuracy']) . ' m') : '—'],
        ['GPS captured', $valOrDash($freezer['store_gps_captured_at'] ?? '')],
        ['Maps', '<span class="sp-pro-maps-actions">'
            . '<a class="sp-pro-link" href="' . htmlspecialchars($storeMapsLink) . '" target="_blank" rel="noopener">Open Maps</a>'
            . '<button type="button" class="btn btn-sm btn-outline sp-pro-copy-btn" data-copy="' . htmlspecialchars($storeMapsLink) . '">Copy link</button>'
            . '</span>', true],
    ]);
} else {
    $tagGpsRows[] = ['GPS', 'Not set', false, true];
}
$renderProfileSection('QR & GPS', $tagGpsRows, $gpsBadge);

$freezerStatusLabel = trim((string)($freezer['status'] ?? 'Active'));
$freezerStatusBadge = (strcasecmp($freezerStatusLabel, 'Active') === 0)
    ? '<span class="badge badge-success">' . htmlspecialchars($freezerStatusLabel) . '</span>'
    : '<span class="badge badge-warning">' . htmlspecialchars($freezerStatusLabel !== '' ? $freezerStatusLabel : '—') . '</span>';

$freezerRows = [
    ['Unique Freezer ID', $valOrDash($freezer['unique_freezer_id'] ?? ''), false, true],
    ['Type', $machineType],
    ['Brand', $machineBrand],
    ['Model', $valOrDash($freezer['model_number'] ?? '')],
    ['Capacity', $machineCap],
    ['Location code', $valOrDash($freezer['location_code'] ?? '')],
    ['Kept at', $valOrDash($freezer['freezer_placed_at'] ?? '')],
    ['Install', $installCombined],
    ['Installed by', $installerDisplay !== '' ? $installerDisplay : '—'],
    ['Sequence', $valOrDash($freezer['unit_sequence'] ?? '')],
    ['SIM number', $valOrDash($freezer['sim_number'] ?? '')],
    ['SIM company', $valOrDash($freezer['sim_company'] ?? '')],
    ['Remark', $valOrDash($freezer['notes'] ?? ''), false, true],
];
if (AppConfig::IOT_ENABLED) {
    $freezerRows = array_merge($freezerRows, [
        ['IoT serial', $valOrDash($freezer['device_serial'] ?? '')],
        ['IMEI / MAC', $valOrDash($freezer['imei_or_mac'] ?? '')],
        ['IoT SIM', $valOrDash($freezer['iot_sim_number'] ?? $freezer['sim_number'] ?? '')],
        ['Power', $valOrDash($freezer['iot_power_status'] ?? '')],
        ['Last ping', $valOrDash($freezer['iot_last_ping'] ?? '')],
    ]);
}
$renderProfileSection('Freezer', $freezerRows, $freezerStatusBadge . ' <span class="badge badge-primary">' . htmlspecialchars((string)($freezer['freezer_type'] ?? 'DF')) . '</span>');
?>

    <section class="sp-pro-section">
        <header class="sp-pro-section-head">
            <h3 class="sp-pro-section-title">Photos</h3>
        </header>
        <div class="sp-photo-row sp-photo-row-all tech-photo-gallery">
            <?php foreach ($galleryPhotos as $ph):
                $ok = !empty($ph['path']) && file_exists(__DIR__ . '/' . $ph['path']);
            ?>
                <figure class="sp-photo-tile <?= $ok ? 'has-photo' : '' ?>">
                    <?php if ($ok): ?>
                        <img src="<?= htmlspecialchars($ph['path']) ?>" alt="<?= htmlspecialchars($ph['label']) ?>" class="lightbox-trigger" loading="lazy" decoding="async" data-caption="<?= htmlspecialchars($ph['label']) ?>">
                        <figcaption class="sp-photo-caption"><?= htmlspecialchars($ph['label']) ?></figcaption>
                    <?php else: ?>
                        <span class="sp-photo-empty"><?= htmlspecialchars($ph['label']) ?></span>
                    <?php endif; ?>
                </figure>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="sp-pro-section">
        <header class="sp-pro-section-head">
            <h3 class="sp-pro-section-title">Recent activity</h3>
        </header>
        <?php if (empty($lifecycleTimeline)): ?>
            <p class="sp-pro-empty">No activity yet.</p>
        <?php else: ?>
            <ul class="sp-pro-timeline">
                <?php foreach (array_slice($lifecycleTimeline, 0, 8) as $ev): ?>
                    <li>
                        <span class="sp-pro-timeline-dot" aria-hidden="true"></span>
                        <div>
                            <strong><?= htmlspecialchars((string)($ev['title'] ?? $ev['type'] ?? 'Event')) ?></strong>
                            <p>
                                <?= htmlspecialchars((string)($ev['sort_date'] ?? $ev['date'] ?? '')) ?>
                                <?php if (!empty($ev['outlet_id'])): ?>
                                    · <?= htmlspecialchars((string)$ev['outlet_id']) ?>
                                <?php endif; ?>
                                <?php if (!empty($ev['store_name'])): ?>
                                    · <?= htmlspecialchars((string)$ev['store_name']) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<?php elseif ($activeTab === 'amc'): ?>
<?php
$amcLastDue = null;
if ($amcHistory) {
    $amcLastDue = FreezerLifecycle::nextKycDueDate((string)($amcHistory[0]['verified_at'] ?? ''));
} elseif (!empty($freezer['installation_date'])) {
    $amcLastDue = FreezerLifecycle::nextKycDueDate((string)$freezer['installation_date']);
}
$canDoAmc = AuthService::can('update');
$amcFmtWhen = static function (?array $row): string {
    if (!$row) {
        return '—';
    }
    $raw = (string)($row['verified_at'] ?? '');
    if ($raw !== '' && strtotime($raw)) {
        return date('d M Y, H:i', strtotime($raw));
    }
    return $raw !== '' ? $raw : '—';
};
$amcFmtAddr = static function (?array $row): string {
    if (!$row) {
        return '—';
    }
    $parts = array_filter([
        trim((string)($row['address'] ?? '')),
        trim((string)($row['city'] ?? '')),
        trim((string)($row['state'] ?? '')),
        trim((string)($row['pincode'] ?? '')),
    ], static fn($x) => $x !== '');
    return $parts ? implode(', ', $parts) : '—';
};
// Oldest → newest so each entry knows its previous visit
$amcChrono = array_reverse($amcHistory);
$amcChangeMap = [];
$prevAmc = null;
foreach ($amcChrono as $amcRow) {
    $aid = (int)($amcRow['id'] ?? 0);
    $notesLower = strtolower((string)($amcRow['notes'] ?? ''));
    $outletChanged = str_contains($notesLower, 'outlet change')
        || str_contains($notesLower, 'new store')
        || str_contains($notesLower, 'store move');
    $diffRows = [];
    if ($prevAmc !== null) {
        $pairs = [
            ['Outlet', (string)($prevAmc['outlet_id'] ?? '—'), (string)($amcRow['outlet_id'] ?? '—')],
            ['Store', (string)($prevAmc['store_name'] ?? '—'), (string)($amcRow['store_name'] ?? '—')],
            ['City', (string)($prevAmc['city'] ?? '—'), (string)($amcRow['city'] ?? '—')],
            ['Zone', (string)($prevAmc['zone'] ?? '—'), (string)($amcRow['zone'] ?? '—')],
            ['Address', $amcFmtAddr($prevAmc), $amcFmtAddr($amcRow)],
            ['Result', strtoupper(trim((string)($prevAmc['result'] ?? '—'))), strtoupper(trim((string)($amcRow['result'] ?? '—')))],
            ['Verified', $amcFmtWhen($prevAmc), $amcFmtWhen($amcRow)],
            ['By', (string)($prevAmc['verified_by_name'] ?? '—'), (string)($amcRow['verified_by_name'] ?? '—')],
        ];
        foreach ($pairs as [$label, $oldVal, $newVal]) {
            $changed = strcasecmp(trim($oldVal), trim($newVal)) !== 0;
            if ($label === 'Outlet' && $changed) {
                $outletChanged = true;
            }
            if ($label === 'Store' && $changed) {
                $outletChanged = true;
            }
            $diffRows[] = [
                'label' => $label,
                'previous' => $oldVal !== '' ? $oldVal : '—',
                'new' => $newVal !== '' ? $newVal : '—',
                'changed' => $changed,
            ];
        }
    }
    $amcChangeMap[$aid] = [
        'outlet_changed' => $outletChanged,
        'has_previous' => $prevAmc !== null,
        'previous' => $prevAmc,
        'diff_rows' => $diffRows,
    ];
    $prevAmc = $amcRow;
}
?>
<?php
$amcPhotoOk = static function (string $p): bool {
    if ($p === '') {
        return false;
    }
    $rel = ltrim(str_replace('\\', '/', $p), '/');
    return is_file($p)
        || file_exists(__DIR__ . '/' . $rel)
        || file_exists(__DIR__ . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $p));
};
$amcPassCount = 0;
$amcFailCount = 0;
foreach ($amcHistory as $ah) {
    if (strtoupper(trim((string)($ah['result'] ?? ''))) === 'FAIL') {
        $amcFailCount++;
    } else {
        $amcPassCount++;
    }
}
?>
<div class="card sp-history-card" id="amc-history">
    <div class="card-header sp-history-header">
        <div>
            <div class="card-title"><span>AMC verify history</span></div>
            <p class="excel-sheet-sub" style="margin:0.35rem 0 0;">
                Visits: <?= (int)count($amcHistory) ?>
                · PASS <?= (int)$amcPassCount ?>
                · FAIL <?= (int)$amcFailCount ?>
                · Next due <?= htmlspecialchars($amcLastDue ?: '—') ?>
            </p>
        </div>
        <div class="sp-history-actions">
            <a href="profile_view.php?id=<?= urlencode((string)$freezer['unique_freezer_id']) ?>&tab=history" class="btn btn-outline btn-sm">Store history</a>
            <?php if ($canDoAmc): ?>
                <a href="<?= htmlspecialchars($amcDoHref) ?>" class="btn btn-sm btn-primary">Do AMC</a>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <?php if (!$amcHistory): ?>
            <p style="margin:0;color:#94a3b8;">No AMC verify yet.
                <?php if ($canDoAmc): ?>
                    <a href="<?= htmlspecialchars($amcDoHref) ?>">Do first AMC</a>
                <?php endif; ?>
            </p>
        <?php else: ?>
            <div class="excel-legend">
                <span><i class="excel-swatch" style="background:#dcfce7;"></i> Same outlet</span>
                <span><i class="excel-swatch" style="background:#dbeafe;"></i> Outlet moved</span>
                <span><i class="excel-swatch" style="background:#fee2e2;"></i> FAIL</span>
                <span><i class="excel-swatch" style="background:#ffedd5;"></i> Changed field</span>
            </div>

            <?php
            $amcIndex = 0;
            foreach ($amcHistory as $amc):
                $amcIndex++;
                $aid = (int)($amc['id'] ?? 0);
                $meta = $amcChangeMap[$aid] ?? [
                    'outlet_changed' => false,
                    'has_previous' => false,
                    'previous' => null,
                    'diff_rows' => [],
                ];
                $prevRow = is_array($meta['previous'] ?? null) ? $meta['previous'] : null;
                $res = strtoupper(trim((string)($amc['result'] ?? 'PASS')));
                $vAt = (string)($amc['verified_at'] ?? '');
                $vDisp = $vAt !== '' && strtotime($vAt) ? date('d M Y, H:i', strtotime($vAt)) : ($vAt ?: '—');
                $cycle = ((int)($amc['cycle_year'] ?? 0)) . '-H' . ((int)($amc['cycle_half'] ?? 0));
                $lat = $amc['latitude'] ?? null;
                $lng = $amc['longitude'] ?? null;
                $hasGps = $lat !== null && $lat !== '' && $lng !== null && $lng !== '';
                $mapsUrl = $hasGps
                    ? ('https://maps.google.com/?q=' . rawurlencode($lat . ',' . $lng))
                    : '';
                $hasPrev = !empty($meta['has_previous']);
                $changedCount = 0;
                foreach ($meta['diff_rows'] as $dr) {
                    if (!empty($dr['changed'])) {
                        $changedCount++;
                    }
                }
                $storeFront = (string)($amc['image_store_front'] ?? '');
                $freezerImg = (string)($amc['image_freezer'] ?? '');
                $prevStoreFront = (string)($prevRow['image_store_front'] ?? '');
                $prevFreezerImg = (string)($prevRow['image_freezer'] ?? '');
            ?>
                <h3 class="amc-table-visit-title">
                    Visit <?= (int)$amcIndex ?> / <?= count($amcHistory) ?>
                    · <?= htmlspecialchars($vDisp) ?>
                    · <?= htmlspecialchars($res !== '' ? $res : 'PASS') ?>
                    · <?= htmlspecialchars($cycle) ?>
                    · <?= htmlspecialchars((string)($amc['verified_by_name'] ?? '—')) ?>
                    <?php if ($hasPrev): ?>
                        · <?= !empty($meta['outlet_changed']) ? 'Outlet moved' : 'Same outlet' ?>
                        · <?= (int)$changedCount ?> changed
                    <?php else: ?>
                        · First verify
                    <?php endif; ?>
                </h3>

                <div class="excel-wrap amc-compare-wrap">
                    <table class="excel-sheet amc-compare-table">
                        <thead>
                            <tr>
                                <th>Field</th>
                                <?php if ($hasPrev): ?>
                                    <th>Previous</th>
                                    <th>New</th>
                                <?php else: ?>
                                    <th>Value</th>
                                <?php endif; ?>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($hasPrev): ?>
                                <?php if (!$meta['diff_rows']): ?>
                                    <tr>
                                        <td colspan="3" class="excel-cell-empty">No compare data.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($meta['diff_rows'] as $diff):
                                        $isChanged = !empty($diff['changed']);
                                    ?>
                                        <tr class="<?= $isChanged ? 'amc-row-changed' : '' ?>">
                                            <td><?= htmlspecialchars((string)$diff['label']) ?><?= $isChanged ? ' ★' : '' ?></td>
                                            <td title="<?= htmlspecialchars((string)$diff['previous']) ?>"><?= htmlspecialchars((string)$diff['previous']) ?></td>
                                            <td title="<?= htmlspecialchars((string)$diff['new']) ?>"><?= htmlspecialchars((string)$diff['new']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            <?php else: ?>
                                <?php
                                $firstRows = [
                                    ['Outlet', (string)($amc['outlet_id'] ?? '—')],
                                    ['Store', (string)($amc['store_name'] ?? '—')],
                                    ['City', (string)($amc['city'] ?? '—')],
                                    ['Zone', (string)($amc['zone'] ?? '—')],
                                    ['Address', $amcFmtAddr($amc)],
                                    ['Result', $res !== '' ? $res : 'PASS'],
                                    ['Verified', $vDisp],
                                    ['By', (string)($amc['verified_by_name'] ?? '—')],
                                ];
                                foreach ($firstRows as [$fl, $fv]):
                                ?>
                                    <tr>
                                        <td><?= htmlspecialchars($fl) ?></td>
                                        <td title="<?= htmlspecialchars($fv) ?>"><?= htmlspecialchars($fv) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>

                            <tr class="amc-photo-row">
                                <td>Store front</td>
                                <?php if ($hasPrev): ?>
                                    <td>
                                        <?php if ($amcPhotoOk($prevStoreFront)): ?>
                                            <img src="<?= htmlspecialchars($prevStoreFront) ?>" alt="Previous store" class="lightbox-trigger amc-table-thumb" loading="lazy"
                                                 data-caption="Previous store · <?= htmlspecialchars($amcFmtWhen($prevRow)) ?>">
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                <?php endif; ?>
                                <td>
                                    <?php if ($amcPhotoOk($storeFront)): ?>
                                        <img src="<?= htmlspecialchars($storeFront) ?>" alt="Store front" class="lightbox-trigger amc-table-thumb" loading="lazy"
                                             data-caption="Store front · <?= htmlspecialchars($vDisp) ?>">
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                            </tr>
                            <tr class="amc-photo-row">
                                <td>Freezer</td>
                                <?php if ($hasPrev): ?>
                                    <td>
                                        <?php if ($amcPhotoOk($prevFreezerImg)): ?>
                                            <img src="<?= htmlspecialchars($prevFreezerImg) ?>" alt="Previous freezer" class="lightbox-trigger amc-table-thumb" loading="lazy"
                                                 data-caption="Previous freezer · <?= htmlspecialchars($amcFmtWhen($prevRow)) ?>">
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                <?php endif; ?>
                                <td>
                                    <?php if ($amcPhotoOk($freezerImg)): ?>
                                        <img src="<?= htmlspecialchars($freezerImg) ?>" alt="Freezer" class="lightbox-trigger amc-table-thumb" loading="lazy"
                                             data-caption="Freezer · <?= htmlspecialchars($vDisp) ?>">
                                    <?php else: ?>—<?php endif; ?>
                                </td>
                            </tr>
                            <?php if (trim((string)($amc['notes'] ?? '')) !== ''): ?>
                                <tr>
                                    <td>Notes</td>
                                    <td colspan="<?= $hasPrev ? 2 : 1 ?>"><?= htmlspecialchars((string)$amc['notes']) ?></td>
                                </tr>
                            <?php endif; ?>
                            <?php if ($hasGps): ?>
                                <tr>
                                    <td>GPS</td>
                                    <td colspan="<?= $hasPrev ? 2 : 1 ?>">
                                        <code><?= htmlspecialchars(number_format((float)$lat, 6) . ', ' . number_format((float)$lng, 6)) ?></code>
                                        <a class="sp-pro-link" href="<?= htmlspecialchars($mapsUrl) ?>" target="_blank" rel="noopener">Maps</a>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php elseif ($activeTab === 'history'): ?>
<?php
$exportBase = 'profile_export.php?id=' . urlencode($freezer['unique_freezer_id']);
$tagCodeHist = $profileAssetTag['tag_code'] ?? '—';
$isAdmin = AuthService::hasRole('super_admin');
$activityLog = FreezerLifecycle::buildActivityLog($freezer);
$activityRowClass = static function (string $key): string {
    return match ($key) {
        'installation' => 'excel-row-install',
        'kyc_same_store' => 'excel-row-kyc-same',
        'kyc_new_store' => 'excel-row-kyc-new',
        'kyc_rejected' => 'excel-row-kyc-rejected',
        'store_move_new', 'store_move' => 'excel-row-move',
        default => '',
    };
};
$editAuditLogs = [];
try {
    $editAuditLogs = Freezer::listAuditForFreezer((int)$freezer['id'], 25);
} catch (Throwable $e) {
    $editAuditLogs = [];
}
?>
<div class="card sp-history-card" id="store-history">
    <div class="card-header sp-history-header">
        <div>
            <div class="card-title"><span>Store history</span></div>
            <p class="excel-sheet-sub" style="margin:0.35rem 0 0;">
                Freezer <code><?= htmlspecialchars((string)$freezer['unique_freezer_id']) ?></code>
                · Tag <code><?= htmlspecialchars((string)$tagCodeHist) ?></code>
                · <?= count($activityLog) ?> events
            </p>
        </div>
        <div class="sp-history-actions">
            <?php if ($isAdmin): ?>
                <a href="<?= $exportBase ?>&sheet=activity&format=csv" class="btn btn-outline btn-sm">CSV</a>
                <a href="<?= $exportBase ?>&sheet=activity&format=xlsx" class="btn btn-outline btn-sm">Excel</a>
            <?php endif; ?>
            <a href="profile_view.php?id=<?= urlencode((string)$freezer['unique_freezer_id']) ?>&tab=amc" class="btn btn-outline btn-sm">AMC history</a>
        </div>
    </div>
    <div class="card-body">
        <div class="excel-legend">
            <span><i class="excel-swatch" style="background:#dbeafe;"></i> Installation</span>
            <span><i class="excel-swatch" style="background:#fef3c7;"></i> Store move</span>
            <span><i class="excel-swatch" style="background:#dcfce7;"></i> AMC same</span>
            <span><i class="excel-swatch" style="background:#dbeafe;"></i> AMC new store</span>
            <span><i class="excel-swatch" style="background:#fee2e2;"></i> Rejected</span>
        </div>

        <div class="excel-wrap">
            <table class="excel-sheet">
                <thead>
                    <tr>
                        <th class="excel-col-index">#</th>
                        <th>Date</th>
                        <th>Activity</th>
                        <th>Store ID</th>
                        <th>Store name</th>
                        <th>Address</th>
                        <th>City</th>
                        <th>PIN</th>
                        <th>Result</th>
                        <th>Cycle</th>
                        <th>Reason / notes</th>
                        <th>Technician</th>
                        <th>Photos</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($activityLog): ?>
                        <?php $aNum = 1; foreach ($activityLog as $ev):
                            $reasonNotes = trim(implode(' · ', array_filter([
                                trim((string)($ev['reason'] ?? '')),
                                trim((string)($ev['notes'] ?? '')),
                            ], static fn($x) => $x !== '' && $x !== '—')));
                            $photos = [];
                            if (($ev['photo_store'] ?? '') === 'Yes') {
                                $photos[] = 'Store';
                            }
                            if (($ev['photo_freezer'] ?? '') === 'Yes') {
                                $photos[] = 'Freezer';
                            }
                            $cells = [
                                (string)$aNum++,
                                (string)($ev['date'] ?: '—'),
                                (string)($ev['activity'] ?: '—'),
                                (string)($ev['store_id'] ?: '—'),
                                (string)($ev['store_name'] ?: '—'),
                                $cleanHistAddress($ev['address'] ?? ''),
                                !empty($ev['city']) ? $displayTitleCase($ev['city']) : '—',
                                (string)($ev['pincode'] ?: '—'),
                                (string)($ev['result'] ?: '—'),
                                (string)($ev['cycle'] ?: '—'),
                                $reasonNotes !== '' ? $reasonNotes : '—',
                                (string)($ev['verified_by'] ?: '—'),
                                $photos ? implode('+', $photos) : '—',
                            ];
                            $rowCls = $activityRowClass((string)($ev['activity_key'] ?? ''));
                        ?>
                            <tr class="<?= htmlspecialchars($rowCls) ?>">
                                <?php foreach ($cells as $i => $val): ?>
                                    <td class="<?= $i === 0 ? 'excel-col-index' : (($i === 3 || $i === 7) ? 'excel-mono' : '') ?>" title="<?= htmlspecialchars($val) ?>"><?= htmlspecialchars($val) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="13" class="excel-cell-empty">No activity yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="card sp-history-card" id="edit-audit" style="margin-top:1rem;">
    <div class="card-header sp-history-header">
        <div>
            <div class="card-title"><span>Edit audit</span></div>
            <p class="excel-sheet-sub" style="margin:0.35rem 0 0;">Who changed this profile, when, and what fields changed.</p>
        </div>
    </div>
    <div class="card-body" style="padding:0;">
        <?php if (empty($editAuditLogs)): ?>
            <p style="margin:0;padding:1rem;color:#94a3b8;">No edit audit entries yet.</p>
        <?php else: ?>
            <div class="logs-table-wrap" style="max-height:360px;">
                <table class="logs-excel notif-excel">
                    <thead>
                        <tr>
                            <th>When</th>
                            <th>Who</th>
                            <th>Action</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($editAuditLogs as $a):
                            $act = strtoupper((string)($a['action'] ?? ''));
                            $actClass = $act === 'UPDATE' ? 'badge-primary'
                                : ($act === 'APPROVE' ? 'badge-success'
                                : ($act === 'REJECT' ? 'badge-danger' : 'badge-secondary'));
                        ?>
                            <tr>
                                <td><?= htmlspecialchars((string)($a['created_at'] ?? '—')) ?></td>
                                <td><?= htmlspecialchars((string)(($a['user_name'] ?? '') !== '' ? $a['user_name'] : '—')) ?></td>
                                <td><span class="badge badge-sm <?= $actClass ?>"><?= htmlspecialchars($act !== '' ? $act : '—') ?></span></td>
                                <td title="<?= htmlspecialchars((string)($a['details'] ?? '')) ?>">
                                    <?= htmlspecialchars((string)(($a['details'] ?? '') !== '' ? $a['details'] : '—')) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if (AppConfig::IOT_ENABLED): ?>
<!-- Telemetry Simulation Script -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    const btnPing = document.getElementById('btn-simulate-ping');
    if (btnPing) {
        btnPing.addEventListener('click', function() {
            btnPing.disabled = true;
            btnPing.innerHTML = 'Pinging...';

            fetch('api/iot_telemetry.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'simulate_ping',
                    freezer_id: <?= (int)$freezer['id'] ?>
                })
            })
            .then(res => res.json())
            .then(data => {
                btnPing.disabled = false;
                btnPing.innerHTML = '⚡ Test Ping';
                if (data.success && data.reading) {
                    const temp = parseFloat(data.reading.temperature).toFixed(1);
                    document.getElementById('live-temp-display').textContent = temp + ' °C';
                    
                    const badge = document.getElementById('temp-status-badge');
                    if (temp > -18.0) {
                        badge.className = 'badge badge-danger';
                        badge.textContent = 'HIGH TEMP ALERT (' + temp + '°C)';
                    } else {
                        badge.className = 'badge badge-success';
                        badge.textContent = 'COMPLIANT (-24°C to -18°C)';
                    }
                }
            })
            .catch(() => {
                btnPing.disabled = false;
                btnPing.innerHTML = '⚡ Test Ping';
            });
        });
    }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
