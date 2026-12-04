<?php
require_once __DIR__ . '/vendor/autoload.php';

use App\Config\AppConfig;
use App\Services\AuthService;
use App\Services\ImportExportService;

AuthService::requireLogin();
if (!AuthService::canFeature('menu_reports_view') && !AuthService::hasRole(AppConfig::ROLE_SUPER_ADMIN)) {
    AuthService::requireFeature('menu_reports_view');
}
$currentUser = AuthService::currentUser();

$error = null;
$success = null;
$importResult = null;
$csrfToken = AuthService::generateCsrfToken();

// Downloads (GET)
if (!empty($_GET['action'])) {
    $action = $_GET['action'];
    if ($action === 'template') {
        ImportExportService::streamTemplate();
        exit;
    }
    if ($action === 'template_csv') {
        ImportExportService::streamTemplateCsv();
        exit;
    }
    // Store + freezer live in one hub template (old store-only links redirect here)
    if ($action === 'template_store' || $action === 'template_store_csv') {
        ImportExportService::streamTemplateCsv();
        exit;
    }
    if ($action === 'template_freezer') {
        ImportExportService::streamFreezerTemplate();
        exit;
    }
    if ($action === 'template_iot') {
        if (!AppConfig::IOT_ENABLED) {
            http_response_code(404);
            exit('IoT templates are disabled until the next phase.');
        }
        ImportExportService::streamIotTemplate();
        exit;
    }
    if ($action === 'export' || $action === 'export_csv') {
        $exportFilters = ImportExportService::filtersFromRequest($_GET);
        $hasFrom = ($exportFilters['date_from'] ?? '') !== '';
        $hasTo = ($exportFilters['date_to'] ?? '') !== '';
        if (!$hasFrom || !$hasTo) {
            header('Location: import_export.php?export_need_dates=1');
            exit;
        }
        $exportFilters = AuthService::applyAreaToFilters($exportFilters);
        if ($action === 'export') {
            ImportExportService::streamExport($exportFilters);
        } else {
            ImportExportService::streamExportCsv($exportFilters);
        }
        exit;
    }
}

$exportDateFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_from'] ?? '')) ? (string)$_GET['date_from'] : '';
$exportDateTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['date_to'] ?? '')) ? (string)$_GET['date_to'] : '';
if (!empty($_GET['export_need_dates'])) {
    $error = $error ?: 'Please select From and To dates before export.';
}

// Import upload (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import') {
    if (!AuthService::validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security CSRF token. Please try again.';
    } elseif (empty($_FILES['hub_csv']['tmp_name'])) {
        $error = 'Please choose a CSV file to import.';
    } else {
        $file = $_FILES['hub_csv'];
        $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        if ($ext !== 'csv') {
            $error = 'Only .csv files are allowed.';
        } elseif (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = 'File upload failed. Please try again.';
        } else {
            try {
                $importResult = ImportExportService::importHubCsv($file['tmp_name'], (int)$currentUser['id']);
                if (($importResult['created'] ?? 0) > 0) {
                    $success = "Import finished: {$importResult['created']} store profile(s) + QR created"
                        . (($importResult['skipped'] ?? 0) > 0 ? ", {$importResult['skipped']} skipped." : '.');
                } else {
                    $error = 'No profiles were created. Check CSV columns and row data.';
                }
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }
    }
}

$pageTitle = 'Import / Export';
require_once __DIR__ . '/includes/header.php';
?>

<div class="ie-simple">
    <h1 class="ie-simple-title">Import / Export</h1>

    <?php if ($error): ?>
        <p class="alert alert-danger"><?= htmlspecialchars($error) ?></p>
    <?php endif; ?>
    <?php if ($success): ?>
        <p class="alert alert-success"><?= htmlspecialchars($success) ?></p>
    <?php endif; ?>

    <div class="ie-simple-grid">
        <section class="ie-simple-block">
            <h2>Export</h2>
            <p class="ie-export-hint">Select <strong>From</strong> and <strong>To</strong> dates first, then download.</p>
            <form method="get" action="import_export.php" class="ie-export-filter" id="ie-export-filter" novalidate>
                <input type="hidden" name="action" id="ie-export-action" value="export">
                <input type="hidden" name="date_field" value="installation_date">

                <div class="ie-export-dates">
                    <div>
                        <label class="form-label required" for="date_from">From</label>
                        <input type="date" class="form-control" id="date_from" name="date_from"
                               value="<?= htmlspecialchars($exportDateFrom) ?>" required>
                    </div>
                    <div>
                        <label class="form-label required" for="date_to">To</label>
                        <input type="date" class="form-control" id="date_to" name="date_to"
                               value="<?= htmlspecialchars($exportDateTo) ?>" required>
                    </div>
                </div>
                <p class="ie-export-ask" id="ie-export-ask" hidden role="alert">Please select From and To dates.</p>

                <p class="ie-simple-actions">
                    <button type="submit" class="btn btn-primary" data-export="xlsx">Excel (.xlsx)</button>
                    <button type="submit" class="btn btn-outline" data-export="csv">CSV</button>
                </p>
            </form>
        </section>

        <section class="ie-simple-block">
            <h2>Import</h2>
            <p>
                One template = <strong>store + freezer</strong> per row (no image columns — add photos later in the app).
                Each row creates store profile, freezer Unique ID, and QR (auto if blank).
                Store <strong>phone_number</strong> and <strong>sim_number</strong> (ICCID) are required.
            </p>
            <p class="ie-simple-actions">
                <a href="import_export.php?action=template" class="btn btn-primary">Download Excel template</a>
                <a href="import_export.php?action=template_csv" class="btn btn-outline">Download CSV template</a>
            </p>
            <form method="post" enctype="multipart/form-data" class="ie-simple-form">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                <input type="hidden" name="action" value="import">
                <label class="form-label required" for="hub_csv">CSV file</label>
                <input type="file" id="hub_csv" name="hub_csv" class="form-control" accept=".csv,text/csv" required>
                <button type="submit" class="btn btn-primary">Import</button>
            </form>
        </section>

        <section class="ie-simple-block ie-simple-quiet">
            <h2>QR stickers</h2>
            <p>Print logo + QR stickers for all tagged freezers.</p>
            <p class="ie-simple-actions">
                <a href="qr_print_bulk.php" class="btn btn-outline" target="_blank">Print all stickers</a>
            </p>
        </section>

        <?php if ($importResult): ?>
        <section class="ie-simple-block">
            <h2>Last import</h2>
            <p>
                Created: <strong><?= (int)$importResult['created'] ?></strong>
                · Skipped: <strong><?= (int)$importResult['skipped'] ?></strong>
            </p>
            <?php if (!empty($importResult['errors'])): ?>
                <ul class="ie-simple-errors">
                    <?php foreach ($importResult['errors'] as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('ie-export-filter');
    if (!form) return;
    var actionEl = document.getElementById('ie-export-action');
    var fromEl = document.getElementById('date_from');
    var toEl = document.getElementById('date_to');
    var askEl = document.getElementById('ie-export-ask');

    function syncBounds() {
        if (fromEl.value) toEl.min = fromEl.value;
        else toEl.removeAttribute('min');
        if (toEl.value) fromEl.max = toEl.value;
        else fromEl.removeAttribute('max');
    }
    function clearAsk() {
        if (askEl) askEl.hidden = true;
        fromEl.classList.remove('is-invalid');
        toEl.classList.remove('is-invalid');
    }
    fromEl.addEventListener('change', function () { syncBounds(); clearAsk(); });
    toEl.addEventListener('change', function () { syncBounds(); clearAsk(); });
    syncBounds();

    form.querySelectorAll('[data-export]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            actionEl.value = btn.getAttribute('data-export') === 'csv' ? 'export_csv' : 'export';
        });
    });

    form.addEventListener('submit', function (e) {
        var okFrom = !!fromEl.value;
        var okTo = !!toEl.value;
        if (okFrom && okTo) {
            clearAsk();
            return;
        }
        e.preventDefault();
        if (askEl) askEl.hidden = false;
        if (!okFrom) {
            fromEl.classList.add('is-invalid');
            fromEl.focus();
        } else {
            toEl.classList.add('is-invalid');
            toEl.focus();
        }
        window.alert('Please select From and To dates before export.');
    });
})();
</script>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
