<?php
/**
 * Access master — roles (system + custom), role defaults, optional per-user extra access.
 *
 * Chip keys: User::accessFeatureDefs() · role JSON: RoleAccess · gate: AuthService::canFeature()
 * Technician defaults (Home ON, Live tracking OFF, Tasks OFF): RoleAccess::ensureTechnicianDefaultAccess()
 *
 * @see app/Models/User.php::accessFeatureDefs()
 * @see app/Models/RoleAccess.php
 * @see includes/header.php
 * @see field_home.php
 * @see tasks.php
 */
require_once __DIR__ . '/vendor/autoload.php';

use App\Services\AuthService;
use App\Services\AppLogger;
use App\Models\User;
use App\Models\RoleAccess;
use App\Models\RoleMaster;
use App\Config\AppConfig;

AuthService::requireLogin();
if (!AuthService::canFeature('menu_access_view') && !AuthService::canFeature('menu_access_update')
    && !AuthService::hasRole(AppConfig::ROLE_SUPER_ADMIN)) {
    AuthService::requireFeature('menu_access_view');
}
User::ensureRoleColumn();
RoleMaster::ensureTable();
RoleAccess::ensureTable();
$canEditAccess = AuthService::canFeature('menu_access_update') || AuthService::hasRole(AppConfig::ROLE_SUPER_ADMIN);

$csrfToken = AuthService::generateCsrfToken();
$error = null;
$success = null;

$selectedRole = (string)($_GET['role'] ?? $_POST['role'] ?? AppConfig::ROLE_TECHNICIAN);
if (!RoleMaster::isAllowed($selectedRole)) {
    $selectedRole = AppConfig::ROLE_TECHNICIAN;
}
$selectedUserId = (int)($_GET['user_id'] ?? $_POST['user_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canEditAccess) {
        $error = 'You do not have permission to change Access master.';
        AppLogger::failed('access_master.forbidden', $error);
    } elseif (!AuthService::validateCsrfToken($_POST['csrf_token'] ?? '')) {
        $error = 'Invalid security token. Please try again.';
        AppLogger::failed('access_master.csrf', $error);
    } else {
        $action = (string)($_POST['access_action'] ?? 'save');
        $selectedRole = (string)($_POST['role'] ?? AppConfig::ROLE_TECHNICIAN);
        $selectedUserId = (int)($_POST['user_id'] ?? 0);

        if ($action === 'create_role') {
            $newName = (string)($_POST['new_role_name'] ?? '');
            $copyFrom = (string)($_POST['new_role_copy'] ?? AppConfig::ROLE_VIEWER);
            $result = RoleMaster::create($newName, $copyFrom);
            if (!empty($result['success'])) {
                $selectedRole = (string)$result['code'];
                $selectedUserId = 0;
                $success = 'Role "' . trim($newName) . '" created. Set Access allows below, then Save.';
                AppLogger::audit('access_master.create_role', 'Custom role created', [
                    'role' => $selectedRole,
                    'name' => $newName,
                ]);
                header('Location: access_master.php?role=' . rawurlencode($selectedRole) . '&created=1');
                exit;
            }
            $error = $result['error'] ?? 'Could not create role.';
            AppLogger::failed('access_master.create_role', $error);
        } elseif ($action === 'delete_role') {
            $delRole = (string)($_POST['role'] ?? '');
            $result = RoleMaster::delete($delRole);
            if (!empty($result['success'])) {
                AppLogger::audit('access_master.delete_role', 'Custom role deleted', ['role' => $delRole]);
                header('Location: access_master.php?role=' . rawurlencode(AppConfig::ROLE_TECHNICIAN) . '&deleted=1');
                exit;
            }
            $error = $result['error'] ?? 'Could not delete role.';
            $selectedRole = RoleMaster::isAllowed($delRole) ? $delRole : AppConfig::ROLE_TECHNICIAN;
        } elseif (!RoleMaster::isAllowed($selectedRole)) {
            $error = 'Invalid role.';
        } elseif ($action === 'reset_user' && $selectedUserId > 0) {
            $result = RoleAccess::clearUserOverride($selectedUserId);
            if (!empty($result['success'])) {
                $u = User::findById($selectedUserId);
                $success = 'Personal access cleared for ' . (string)($u['name'] ?? 'user')
                    . ' — now follows role default.';
                AppLogger::audit('access_master.reset_user', 'User override cleared', [
                    'user_id' => $selectedUserId,
                    'role' => $selectedRole,
                ]);
            } else {
                $error = $result['error'] ?? 'Could not reset user access.';
            }
        } elseif ($selectedUserId > 0) {
            $target = User::findById($selectedUserId);
            if (!$target || (string)($target['role'] ?? '') !== $selectedRole) {
                $error = 'Select a user that belongs to this role.';
            } else {
                $perms = User::permissionsFromPost($_POST, $selectedRole);
                $result = RoleAccess::saveForUser($selectedUserId, $perms);
                if (!empty($result['success'])) {
                    $success = 'Extra access saved for ' . (string)($target['name'] ?? 'user') . '.';
                    AppLogger::audit('access_master.save_user', 'User extra access updated', [
                        'user_id' => $selectedUserId,
                        'role' => $selectedRole,
                    ]);
                } else {
                    $error = $result['error'] ?? 'Could not save user access.';
                    AppLogger::failed('access_master.save_user', $error, ['user_id' => $selectedUserId]);
                }
            }
        } else {
            $perms = User::permissionsFromPost($_POST, $selectedRole);
            $result = RoleAccess::save($selectedRole, $perms);
            if (!empty($result['success'])) {
                $label = RoleMaster::displayName($selectedRole);
                $synced = (int)($result['synced'] ?? 0);
                $success = 'Access saved for ' . $label
                    . ($synced > 0 ? ' — applied to ' . $synced . ' user(s) without Extra.' : '.');
                AppLogger::audit('access_master.save', 'Role access updated', [
                    'role' => $selectedRole,
                    'synced' => $synced,
                ]);
            } else {
                $error = $result['error'] ?? 'Could not save access.';
                AppLogger::failed('access_master.save', $error, ['role' => $selectedRole]);
            }
        }
    }
}

if (isset($_GET['created']) && $_GET['created'] === '1' && $success === null && $error === null) {
    $success = 'Role created. Set Access allows below, then Save.';
}
if (isset($_GET['deleted']) && $_GET['deleted'] === '1' && $success === null && $error === null) {
    $success = 'Role deleted.';
}

$roleUsers = RoleAccess::usersForRole($selectedRole);
$selectedUser = null;
if ($selectedUserId > 0) {
    foreach ($roleUsers as $ru) {
        if ((int)$ru['id'] === $selectedUserId) {
            $selectedUser = $ru;
            break;
        }
    }
    if (!$selectedUser) {
        $selectedUserId = 0;
    }
}
$hasUserOverride = $selectedUser ? RoleAccess::userHasOverride($selectedUser) : false;
$isCustomRole = !RoleMaster::isSystem($selectedRole);

if ($error && $_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['access_action'] ?? '') === 'save') {
    $formPerms = User::permissionsFromPost($_POST, $selectedRole);
} elseif ($selectedUser) {
    $formPerms = RoleAccess::forUser($selectedUser);
} else {
    $formPerms = RoleAccess::forRole($selectedRole);
}

$formFeatures = $formPerms['features'] ?? User::defaultFeaturesForRole($selectedRole);

$featuresByMenu = [];
foreach (User::accessFeatureDefs() as $fKey => $fDef) {
    $featuresByMenu[$fDef['menu']][$fKey] = $fDef;
}

$pageTitle = 'Access master';
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($error): ?>
    <p class="alert alert-danger"><?= htmlspecialchars($error) ?></p>
<?php endif; ?>
<?php if ($success): ?>
    <p class="alert alert-success"><?= htmlspecialchars($success) ?></p>
<?php endif; ?>

<form method="post" id="access-master-form" class="am-form card" autocomplete="off">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
    <input type="hidden" name="perm_access_matrix" value="1">
    <input type="hidden" name="access_action" id="access_action" value="save">

    <header class="card-header am-card-head">
        <h2 class="card-title">Access master</h2>
    </header>

    <div class="card-body am-body">
        <table class="am-fields">
            <tr>
                <th scope="row"><label for="new_role_name">Add role</label></th>
                <td colspan="3" class="am-add-role">
                    <input type="text" id="new_role_name" name="new_role_name" class="form-control"
                           maxlength="80" placeholder="New role name (e.g. Field Manager)"
                           value="<?= htmlspecialchars((string)($_POST['new_role_name'] ?? '')) ?>">
                    <select id="new_role_copy" name="new_role_copy" class="form-select" title="Copy starting access from">
                        <?php foreach (AppConfig::getUserRoles() as $r): ?>
                            <option value="<?= htmlspecialchars($r['value']) ?>"
                                <?= ((string)($_POST['new_role_copy'] ?? AppConfig::ROLE_VIEWER)) === $r['value'] ? 'selected' : '' ?>>
                                Copy access from <?= htmlspecialchars($r['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" class="btn btn-outline" id="btn-create-role"
                            onclick="document.getElementById('access_action').value='create_role';">
                        + Add role
                    </button>
                </td>
            </tr>
            <tr>
                <th scope="row"><label for="access_role">Role</label></th>
                <td>
                    <select id="access_role" name="role" class="form-select">
                        <?php foreach (AppConfig::getUserRoles() as $r): ?>
                            <option value="<?= htmlspecialchars($r['value']) ?>" <?= $selectedRole === $r['value'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($r['label']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </td>
                <th scope="row"><label for="access_user">User</label></th>
                <td>
                    <select id="access_user" name="user_id" class="form-select">
                        <option value="0">All of this role (default)</option>
                        <?php foreach ($roleUsers as $ru): ?>
                            <?php
                            $extra = RoleAccess::userHasOverride($ru) ? ' · Extra' : '';
                            $st = (($ru['status'] ?? '') === 'active') ? '' : ' [Inactive]';
                            $ulabel = trim((string)($ru['name'] ?? 'User')) . ' — ' . (string)($ru['email'] ?? '') . $extra . $st;
                            ?>
                            <option value="<?= (int)$ru['id'] ?>" <?= $selectedUserId === (int)$ru['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($ulabel) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </td>
            </tr>
        </table>

        <?php if ($hasUserOverride): ?>
            <p class="alert alert-info am-note">This user has Extra access. Role default changes will not overwrite them until you reset.</p>
        <?php elseif ($selectedUserId > 0): ?>
            <p class="am-note">Tick boxes below to give this user extra access (saved on the user).</p>
        <?php endif; ?>

        <h3 class="am-allows-title">Access allows.</h3>

        <div id="user-perm-master" class="am-allows">
            <label class="am-chip am-chip-all">
                <input type="checkbox" id="perm_all_access" value="1">
                Select all
            </label>

            <?php foreach (User::accessMenuOrder() as $menuLabel): ?>
                <?php if (empty($featuresByMenu[$menuLabel])) continue; ?>
                <p class="am-group-title"><?= htmlspecialchars($menuLabel) ?></p>
                <?php foreach ($featuresByMenu[$menuLabel] as $fKey => $fDef): ?>
                    <label class="am-chip" title="<?= htmlspecialchars($fDef['hint']) ?>">
                        <input type="checkbox"
                               name="perm_feat_<?= htmlspecialchars($fKey) ?>"
                               value="1"
                               class="perm-feat-cb"
                               data-group="<?= htmlspecialchars($fDef['group']) ?>"
                               data-feat="<?= htmlspecialchars($fKey) ?>"
                               <?= !empty($formFeatures[$fKey]) ? 'checked' : '' ?>>
                        <?= htmlspecialchars($fDef['label']) ?>
                    </label>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>

        <p class="access-master-actions">
            <a href="users.php" class="btn btn-outline">Manage Users</a>
            <?php if ($isCustomRole && $selectedUserId === 0): ?>
                <button type="submit" class="btn btn-danger"
                        onclick="document.getElementById('access_action').value='delete_role'; return confirm('Delete this custom role?');">
                    Delete role
                </button>
            <?php endif; ?>
            <?php if ($selectedUserId > 0 && $hasUserOverride): ?>
                <button type="submit" class="btn btn-outline"
                        onclick="document.getElementById('access_action').value='reset_user';">
                    Reset to role default
                </button>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary"
                    onclick="document.getElementById('access_action').value='save';">
                <?= $selectedUserId > 0 ? 'Save user access' : 'Save access' ?>
            </button>
        </p>
    </div>
</form>

<script>
(function () {
    var roleSelect = document.getElementById('access_role');
    var userSelect = document.getElementById('access_user');
    var permMaster = document.getElementById('user-perm-master');
    var permAll = document.getElementById('perm_all_access');
    function featBoxes() {
        return permMaster
            ? Array.prototype.slice.call(permMaster.querySelectorAll('.perm-feat-cb'))
            : [];
    }
    function syncSelectAllState() {
        if (!permAll) return;
        var feats = featBoxes();
        permAll.checked = feats.length > 0 && feats.every(function (cb) { return cb.checked; });
        permAll.indeterminate = !permAll.checked && feats.some(function (cb) { return cb.checked; });
    }
    if (permMaster && permAll) {
        featBoxes().forEach(function (cb) { cb.addEventListener('change', syncSelectAllState); });
        permAll.addEventListener('change', function () {
            featBoxes().forEach(function (cb) { cb.checked = permAll.checked; });
            syncSelectAllState();
        });
        syncSelectAllState();
    }

    function buildUrl() {
        var role = roleSelect ? roleSelect.value : 'technician';
        var uid = userSelect ? String(userSelect.value || '0') : '0';
        var url = 'access_master.php?role=' + encodeURIComponent(role);
        if (uid !== '0') url += '&user_id=' + encodeURIComponent(uid);
        return url;
    }

    if (roleSelect) {
        roleSelect.addEventListener('change', function () {
            if (userSelect) userSelect.value = '0';
            window.location.href = buildUrl();
        });
    }
    if (userSelect) {
        userSelect.addEventListener('change', function () {
            window.location.href = buildUrl();
        });
    }
})();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
