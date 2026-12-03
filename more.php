<?php
/**
 * Mobile "More" menu — same Access chips as sidebar (includes/header.php).
 * Home → field_home.php · Tasks → tasks.php · My tasks → field_home.php#my-tasks
 *
 * @see User::accessFeatureDefs()
 * @see access_master.php
 */
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;

AuthService::requireLogin();
$currentUser = AuthService::currentUser();

$pageTitle = 'More';
$bodyClass = 'field-app-page field-shell-page';
require_once __DIR__ . '/includes/header.php';
?>

<div class="mapp mapp-dash mapp-more">
    <div class="mapp-profile-card">
        <div class="mapp-hero-av lg"><?= strtoupper(substr((string)($currentUser['name'] ?? 'U'), 0, 1)) ?></div>
        <div>
            <strong><?= htmlspecialchars($currentUser['name'] ?? 'User') ?></strong>
            <p><?= htmlspecialchars($currentUser['email'] ?? '') ?></p>
            <span class="mapp-pill mapp-pill-pending"><?= htmlspecialchars(ucwords(str_replace('_', ' ', $currentUser['role'] ?? ''))) ?></span>
        </div>
    </div>

    <nav class="mapp-menu" aria-label="More options">
        <?php if (AuthService::canFeature('menu_assets_view')): ?>
        <a href="profiles.php">
            <span>Freezer Assets</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (\App\Config\AppConfig::ELIXIA_VTS_ENABLED && AuthService::canFeature('menu_tracking_view')): ?>
        <a href="live_freezer_tracking.php">
            <span>Live freezer tracking</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (($currentUser['role'] ?? '') === \App\Config\AppConfig::ROLE_TECHNICIAN && AuthService::canFeature('menu_home_view')): ?>
        <a href="field_home.php">
            <span>Home</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (AuthService::canFeature('menu_qr_view') || AuthService::canFeature('menu_qr_create')): ?>
        <a href="blank_qr.php">
            <span>QR Management</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (AuthService::canFeature('menu_tasks_view') || AuthService::canFeature('menu_tasks_create') || AuthService::canFeature('menu_tasks_update')): ?>
        <a href="tasks.php">
            <span>Tasks</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (($currentUser['role'] ?? '') === \App\Config\AppConfig::ROLE_TECHNICIAN): ?>
        <a href="field_home.php#my-tasks">
            <span>My tasks (profile + SIM)</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (AuthService::canFeature('menu_dashboard_view')): ?>
        <a href="index.php">
            <span>Admin Dashboard</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (AuthService::canFeature('menu_users_view')): ?>
        <a href="users.php">
            <span>Manage Users</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <?php if (AuthService::canFeature('menu_access_view') || AuthService::canFeature('menu_access_update')): ?>
        <a href="access_master.php">
            <span>Access master</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
        </a>
        <?php endif; ?>
        <button type="button"
                class="more-pwa-btn"
                data-pwa-install
                data-label-default="Download app"
                data-label-installed="App installed">
            <span class="more-pwa-btn-inner">
                <img src="assets/img/favicon-32.png?v=logo1" alt="" class="more-pwa-logo" width="20" height="20">
                <span data-pwa-label>Download app</span>
            </span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg>
        </button>
        <a href="logout.php" class="is-danger">
            <span>Logout</span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </a>
    </nav>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
