<?php
/**
 * Tasks (admin) — assign / edit store-profile + freezer-SIM targets per technician.
 *
 * Developer map:
 * - Model: app/Models/FieldTask.php (table field_tasks, progress baselines)
 * - Access chips: menu_tasks_view | menu_tasks_create | menu_tasks_update
 *   → User::accessFeatureDefs(), RoleAccess::ensureTasksAccessForAdmin()
 * - Technician UI: field_home.php (My tasks only; no admin Tasks menu by default)
 * - Blank QR inventory (related): blank_qr.php + AssetTag::getStats()
 *
 * UX:
 * - "Assign to users" = single-user form (zone, user, stores, freezers, note)
 * - List below = All tasks; Edit (?edit=id#assign) prefills the same form
 * - Address lists are out of band — this page only stores counts / progress
 *
 * @see app/Models/FieldTask.php
 * @see field_home.php
 * @see access_master.php
 */
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;
use App\Models\FieldTask;
use App\Models\User;
use App\Config\AppConfig;

AuthService::requireLogin();
AuthService::requireFeature('menu_tasks_view');
$currentUser = AuthService::currentUser();
$canAssign = AuthService::canFeature('menu_tasks_create') || AuthService::canFeature('menu_tasks_update');
$csrfToken = AuthService::generateCsrfToken();

$error = null;
$success = null;
if (isset($_GET['saved'])) {
    $success = 'Targets saved.';
}

$zones = AppConfig::zones();
$technicians = [];
try {
    FieldTask::ensureTable();
    User::ensureRoleColumn();
    $allUsers = User::all();
    $technicians = array_values(array_filter($allUsers, static function ($u) {
        return ($u['role'] ?? '') === AppConfig::ROLE_TECHNICIAN
            && strtolower((string)($u['status'] ?? 'active')) === 'active';
    }));
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'tasks.bootstrap');
    $error = \App\Services\AppLogger::friendlyMessage($e, 'Could not load Tasks. Please refresh and try again.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!AuthService::validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
    } else {
        $action = (string)($_POST['action'] ?? 'assign');
        try {
            if ($action === 'assign') {
                if (!$canAssign) {
                    throw new \Exception('You do not have permission to assign tasks.');
                }
                $zone = strtoupper(trim((string)($_POST['zone'] ?? '')));
                $notes = trim((string)($_POST['notes'] ?? ''));
                $uid = (int)($_POST['user_id'] ?? 0);
                $existingId = (int)($_POST['task_id'] ?? 0);
                $st = max(0, (int)($_POST['store_target'] ?? 0));
                $ft = max(0, (int)($_POST['freezer_target'] ?? 0));
                if ($zone === '' || !in_array($zone, $zones, true)) {
                    throw new \Exception('Select a valid zone.');
                }
                if ($uid < 1) {
                    throw new \Exception('Select a user.');
                }
                if ($st < 1 && $ft < 1) {
                    throw new \Exception('Enter at least 1 store or freezer target.');
                }
                if (strlen($notes) > 255) {
                    throw new \Exception('Note is too long (max 255 characters).');
                }
                // Edit existing row, or update open user+zone task, else create
                if ($existingId > 0) {
                    $existing = FieldTask::findById($existingId);
                    if (!$existing) {
                        throw new \Exception('Task not found. It may have been deleted.');
                    }
                    FieldTask::updateTargets($existingId, $st, $ft, $notes !== '' ? $notes : null);
                } else {
                    $open = FieldTask::findOpenForUserZone($uid, $zone);
                    if ($open) {
                        FieldTask::updateTargets((int)$open['id'], $st, $ft, $notes !== '' ? $notes : null);
                    } else {
                        FieldTask::assign($zone, $uid, $st, $ft, (int)$currentUser['id'], $notes !== '' ? $notes : null);
                    }
                }
                $q = ['saved' => '1', 'zone' => $zone];
                header('Location: tasks.php?' . http_build_query($q));
                exit;
            } elseif ($action === 'cancel' || $action === 'done' || $action === 'reopen') {
                if (!AuthService::canFeature('menu_tasks_update')) {
                    throw new \Exception('You do not have permission to update tasks.');
                }
                $taskId = (int)($_POST['task_id'] ?? 0);
                $map = ['cancel' => 'cancelled', 'done' => 'done', 'reopen' => 'open'];
                if ($taskId < 1 || !isset($map[$action])) {
                    throw new \Exception('Invalid task action.');
                }
                if (!FieldTask::findById($taskId)) {
                    throw new \Exception('Task not found.');
                }
                if (!FieldTask::setStatus($taskId, $map[$action])) {
                    throw new \Exception('Could not update task.');
                }
                $success = 'Task updated.';
            } elseif ($action === 'delete') {
                if (!AuthService::canFeature('menu_tasks_update')) {
                    throw new \Exception('You do not have permission to delete tasks.');
                }
                $taskId = (int)($_POST['task_id'] ?? 0);
                if ($taskId < 1) {
                    throw new \Exception('Invalid task.');
                }
                if (!FieldTask::findById($taskId)) {
                    throw new \Exception('Task not found.');
                }
                if (!FieldTask::delete($taskId)) {
                    throw new \Exception('Could not delete task.');
                }
                $success = 'Task deleted.';
            } else {
                throw new \Exception('Unknown action.');
            }
        } catch (Throwable $e) {
            \App\Services\AppLogger::exception($e, 'tasks.post');
            $error = \App\Services\AppLogger::friendlyMessage(
                $e,
                'Could not save task. Please try again.'
            );
        }
    }
}

$statusFilter = $_GET['status'] ?? 'open';
if (!in_array($statusFilter, ['open', 'done', 'cancelled', 'all'], true)) {
    $statusFilter = 'open';
}
$zoneFilter = strtoupper(trim((string)($_GET['zone'] ?? '')));
if ($zoneFilter !== '' && !in_array($zoneFilter, $zones, true)) {
    $zoneFilter = '';
}

$listStatus = $statusFilter === 'all' ? '' : $statusFilter;
$tasks = [];
try {
    $tasks = FieldTask::listAll($listStatus, $zoneFilter);
    foreach ($tasks as &$tRow) {
        $tRow['progress'] = FieldTask::progress($tRow);
        if (($tRow['status'] ?? '') === 'open' && !empty($tRow['progress']['is_complete'])) {
            FieldTask::refreshStatus((int)$tRow['id']);
            $tRow['status'] = 'done';
        }
    }
    unset($tRow);
} catch (Throwable $e) {
    \App\Services\AppLogger::exception($e, 'tasks.list');
    if ($error === null) {
        $error = \App\Services\AppLogger::friendlyMessage($e, 'Could not load the task list.');
    }
    $tasks = [];
}

// ?edit=taskId → same Assign form, zone + targets prefilled (see #assign)
$editTaskId = (int)($_GET['edit'] ?? 0);
$editFocusTask = null;
if ($editTaskId > 0) {
    try {
        $editFocusTask = FieldTask::findById($editTaskId);
    } catch (Throwable $e) {
        \App\Services\AppLogger::exception($e, 'tasks.edit_load');
        $editFocusTask = null;
    }
    if (!$editFocusTask && $error === null) {
        $error = 'Task not found for edit.';
    }
}

$postAssign = ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['action'] ?? '') === 'assign' && $error !== null);

$formZone = strtoupper(trim((string)($_POST['zone'] ?? '')));
if ($formZone === '' && $editFocusTask) {
    $formZone = strtoupper(trim((string)($editFocusTask['zone'] ?? '')));
}
if ($formZone === '') {
    $formZone = $zoneFilter !== '' ? $zoneFilter : ($zones[0] ?? 'WEST');
}
if (!in_array($formZone, $zones, true)) {
    $formZone = $zones[0] ?? 'WEST';
}

$techsForZone = array_values(array_filter($technicians, static function ($u) use ($formZone) {
    $uz = strtoupper(trim((string)($u['zone'] ?? '')));
    return $uz === '' || $uz === $formZone;
}));

$editFocusUserId = $editFocusTask ? (int)($editFocusTask['assigned_user_id'] ?? 0) : 0;
if ($postAssign) {
    $editFocusUserId = (int)($_POST['user_id'] ?? $editFocusUserId);
    $formNotes = trim((string)($_POST['notes'] ?? ''));
    $formStore = max(0, (int)($_POST['store_target'] ?? 0));
    $formFreezer = max(0, (int)($_POST['freezer_target'] ?? 0));
    $formTaskId = (int)($_POST['task_id'] ?? 0);
} else {
    $formNotes = $editFocusTask ? trim((string)($editFocusTask['notes'] ?? '')) : '';
    $formStore = $editFocusTask ? (int)($editFocusTask['store_target'] ?? 0) : '';
    $formFreezer = $editFocusTask ? (int)($editFocusTask['freezer_target'] ?? 0) : '';
    $formTaskId = $editFocusTask ? (int)($editFocusTask['id'] ?? 0) : 0;
}
$assignTitle = ($editFocusTask && !$postAssign)
    ? ('Edit — ' . ($editFocusTask['user_name'] ?? 'user'))
    : ($formTaskId > 0 ? 'Edit assignment' : 'Assign to users');

// Ensure edit user appears in dropdown even if zone filter excludes them
if ($editFocusUserId > 0) {
    $found = false;
    foreach ($techsForZone as $tu) {
        if ((int)($tu['id'] ?? 0) === $editFocusUserId) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        foreach ($technicians as $tu) {
            if ((int)($tu['id'] ?? 0) === $editFocusUserId) {
                $techsForZone[] = $tu;
                break;
            }
        }
    }
}

$pageTitle = 'Tasks';
require_once __DIR__ . '/includes/header.php';
?>

<div class="cfg-toolbar">
    <div class="cfg-toolbar-left">
        <h1 class="cfg-toolbar-title">Tasks</h1>
    </div>
    <a href="blank_qr.php" class="btn btn-secondary cfg-done-btn">QR Management</a>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger" style="margin-bottom:1rem;"><?= htmlspecialchars($error) ?></div>
<?php endif; ?>
<?php if ($success): ?>
    <div class="alert alert-success" style="margin-bottom:1rem;"><?= htmlspecialchars($success) ?></div>
<?php endif; ?>

<?php if ($canAssign): ?>
<div class="card<?= $editFocusTask ? ' is-editing-task' : '' ?>" style="margin-bottom:1.25rem;" id="assign">
    <div class="card-header">
        <div class="card-title"><span><?= htmlspecialchars($assignTitle) ?></span></div>
        <?php if ($editFocusTask): ?>
            <a href="tasks.php?zone=<?= urlencode($formZone) ?>#assign" class="btn btn-sm btn-secondary">New assign</a>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <form method="POST" action="tasks.php" id="task-assign-form" class="task-assign-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="task_id" value="<?= (int)$formTaskId ?>">
            <div class="task-assign-row">
                <div class="form-group task-af-zone">
                    <label class="form-label required" for="task_zone">Zone</label>
                    <select id="task_zone" name="zone" class="form-select" required
                            onchange="window.location='tasks.php?zone='+encodeURIComponent(this.value)+'<?= $editTaskId > 0 ? '&edit=' . (int)$editTaskId : '' ?>#assign'">
                        <?php foreach ($zones as $z): ?>
                            <option value="<?= htmlspecialchars($z) ?>" <?= $formZone === $z ? 'selected' : '' ?>>
                                <?= htmlspecialchars(ucfirst(strtolower($z))) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group task-af-user">
                    <label class="form-label required" for="task_user">User</label>
                    <?php if ($editFocusTask && $editFocusUserId > 0): ?>
                        <input type="hidden" name="user_id" value="<?= (int)$editFocusUserId ?>">
                        <input type="text" class="form-control" readonly
                               value="<?= htmlspecialchars((string)($editFocusTask['user_name'] ?? 'User')) ?>">
                    <?php elseif (!$techsForZone): ?>
                        <input type="hidden" name="user_id" value="">
                        <input type="text" class="form-control" disabled value="No technicians">
                    <?php else: ?>
                        <select id="task_user" name="user_id" class="form-select" required>
                            <option value="">Select user…</option>
                            <?php foreach ($techsForZone as $tech): ?>
                                <?php
                                $tid = (int)($tech['id'] ?? 0);
                                $uz = strtoupper(trim((string)($tech['zone'] ?? '')));
                                $uzLabel = $uz !== '' ? ucfirst(strtolower($uz)) : 'All';
                                ?>
                                <option value="<?= $tid ?>" <?= $editFocusUserId === $tid ? 'selected' : '' ?>>
                                    <?= htmlspecialchars(($tech['name'] ?? '') . ' (' . $uzLabel . ')') ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                </div>
                <div class="form-group task-af-num">
                    <label class="form-label required" for="task-edit-store">Stores</label>
                    <input type="number" id="task-edit-store" name="store_target" class="form-control"
                           min="0" max="9999" value="<?= $formStore !== '' ? (int)$formStore : '' ?>" placeholder="0" required>
                </div>
                <div class="form-group task-af-num">
                    <label class="form-label required" for="task_freezer">Freezers (SIM)</label>
                    <input type="number" id="task_freezer" name="freezer_target" class="form-control"
                           min="0" max="9999" value="<?= $formFreezer !== '' ? (int)$formFreezer : '' ?>" placeholder="0" required>
                </div>
                <div class="form-group task-af-note">
                    <label class="form-label" for="task_notes">Note</label>
                    <input type="text" id="task_notes" name="notes" class="form-control" maxlength="255"
                           value="<?= htmlspecialchars($formNotes) ?>" placeholder="Optional">
                </div>
                <div class="form-group task-af-action">
                    <label class="form-label task-af-action-spacer" aria-hidden="true">&nbsp;</label>
                    <button type="submit" class="btn btn-primary task-af-btn">
                        <?= $editFocusTask ? 'Save changes' : 'Assign task' ?>
                    </button>
                </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header tag-inventory-head">
        <div class="card-title"><span>All tasks</span></div>
        <div class="tag-inventory-filters">
            <div class="tag-inventory-status">
                <?php
                $taskListUrl = static function (string $st, string $zn): string {
                    $p = [];
                    if ($st !== 'open') {
                        $p['status'] = $st;
                    }
                    if ($zn !== '') {
                        $p['zone'] = $zn;
                    }
                    return 'tasks.php' . ($p ? ('?' . http_build_query($p)) : '');
                };
                ?>
                <a href="<?= htmlspecialchars($taskListUrl('open', $zoneFilter)) ?>" class="btn btn-sm <?= $statusFilter === 'open' ? 'btn-primary' : 'btn-secondary' ?>">Open</a>
                <a href="<?= htmlspecialchars($taskListUrl('done', $zoneFilter)) ?>" class="btn btn-sm <?= $statusFilter === 'done' ? 'btn-primary' : 'btn-secondary' ?>">Done</a>
                <a href="<?= htmlspecialchars($taskListUrl('cancelled', $zoneFilter)) ?>" class="btn btn-sm <?= $statusFilter === 'cancelled' ? 'btn-primary' : 'btn-secondary' ?>">Cancelled</a>
                <a href="<?= htmlspecialchars($taskListUrl('all', $zoneFilter)) ?>" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-primary' : 'btn-secondary' ?>">All</a>
            </div>
        </div>
    </div>
    <div class="tag-zone-scroll" role="navigation" aria-label="Filter by zone">
        <a href="<?= htmlspecialchars($taskListUrl($statusFilter, '')) ?>" class="btn btn-sm <?= $zoneFilter === '' ? 'btn-primary' : 'btn-secondary' ?>">All zones</a>
        <?php foreach ($zones as $z): ?>
            <a href="<?= htmlspecialchars($taskListUrl($statusFilter, $z)) ?>"
               class="btn btn-sm <?= $zoneFilter === $z ? 'btn-primary' : 'btn-secondary' ?>">
                <?= htmlspecialchars(ucfirst(strtolower($z))) ?>
            </a>
        <?php endforeach; ?>
    </div>
    <div class="card-body" style="padding:0; overflow-x:auto;">
        <table class="data-table">
            <thead>
                <tr>
                    <th>User</th>
                    <th>Zone</th>
                    <th>Stores (profile)</th>
                    <th>Freezers (SIM)</th>
                    <th>Status</th>
                    <th>Created</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$tasks): ?>
                    <tr>
                        <td colspan="7" style="text-align:center;padding:2rem;color:#94a3b8;">No tasks yet. Assign above.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($tasks as $t): ?>
                        <?php
                        $p = $t['progress'] ?? FieldTask::progress($t);
                        $stLabel = ucfirst((string)($t['status'] ?? 'open'));
                        ?>
                        <tr>
                            <td>
                                <strong><?= htmlspecialchars($t['user_name'] ?? '—') ?></strong>
                                <?php if (!empty($t['notes'])): ?>
                                    <div style="font-size:0.75rem;color:#64748b;"><?= htmlspecialchars($t['notes']) ?></div>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge badge-neutral"><?= htmlspecialchars(ucfirst(strtolower((string)$t['zone']))) ?></span></td>
                            <td><?= (int)$p['stores_done'] ?> / <?= (int)$t['store_target'] ?></td>
                            <td><?= (int)$p['freezers_done'] ?> / <?= (int)$t['freezer_target'] ?></td>
                            <td>
                                <?php if (($t['status'] ?? '') === 'open'): ?>
                                    <span class="badge badge-primary">Open</span>
                                <?php elseif (($t['status'] ?? '') === 'done'): ?>
                                    <span class="badge badge-success">Done</span>
                                <?php else: ?>
                                    <span class="badge badge-neutral"><?= htmlspecialchars($stLabel) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:0.8rem;color:#64748b;"><?= htmlspecialchars($t['created_at'] ?? '') ?></td>
                            <td style="white-space:nowrap;">
                                <?php if ($canAssign): ?>
                                    <a class="btn btn-sm btn-primary"
                                       href="tasks.php?<?= htmlspecialchars(http_build_query(array_filter([
                                           'edit' => (int)$t['id'],
                                           'zone' => (string)($t['zone'] ?? ''),
                                           'status' => $statusFilter !== 'open' ? $statusFilter : null,
                                       ]))) ?>#assign">Edit</a>
                                    <?php if (($t['status'] ?? '') === 'open'): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                            <button type="submit" name="action" value="done" class="btn btn-sm btn-secondary">Mark done</button>
                                        </form>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Cancel this task?');">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                            <button type="submit" name="action" value="cancel" class="btn btn-sm btn-secondary">Cancel</button>
                                        </form>
                                    <?php elseif (($t['status'] ?? '') === 'cancelled' || ($t['status'] ?? '') === 'done'): ?>
                                        <form method="POST" style="display:inline;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                            <input type="hidden" name="task_id" value="<?= (int)$t['id'] ?>">
                                            <button type="submit" name="action" value="reopen" class="btn btn-sm btn-secondary">Reopen</button>
                                        </form>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($editFocusTask): ?>
<script>
(function () {
    var box = document.getElementById('assign');
    var inp = document.getElementById('task-edit-store');
    if (box) box.scrollIntoView({ behavior: 'smooth', block: 'start' });
    if (inp) { inp.focus(); inp.select(); }
})();
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/includes/footer.php'; ?>
