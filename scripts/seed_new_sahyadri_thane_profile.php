<?php
/**
 * Add New Sahyadri Chemist (Thane) store profile with GPS + store-front photo.
 *
 * Run: php scripts/seed_new_sahyadri_thane_profile.php
 */
require_once __DIR__ . '/../vendor/autoload.php';

use App\Config\AppConfig;
use App\Config\Database;
use App\Models\Freezer;
use App\Models\Store;
use App\Models\MasterData;

$pdo = Database::getConnection();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
AppConfig::initUploadDirs();
Freezer::ensureSimColumns();

$marker = 'SEED New Sahyadri Chemist Thane — 19.2108991,72.9768489';
$mapsUrl = 'https://www.google.com/maps?q=19.2108991,72.9768489&z=17&hl=en';
$lat = 19.2108991;
$lng = 72.9768489;

$adminId = 12;
$adminName = 'Harshit SuperAdmin';
try {
    $u = $pdo->query("SELECT id, name FROM users WHERE role = 'super_admin' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($u) {
        $adminId = (int)$u['id'];
        $adminName = trim((string)($u['name'] ?? $adminName)) ?: $adminName;
    }
} catch (Throwable $e) {
}

$root = dirname(__DIR__);
$srcImg = 'C:\\Users\\Lenovo\\.cursor\\projects\\c-wamp64-www-DF-application\\assets\\WhatsApp_Image_2026-11-23_at_11.14.36_AM-091d766e-0803-4f97-8b59-c145c533b8a1.jpg';
$destRel = 'uploads/stores/new_sahyadri_thane_storefront.jpg';
$destAbs = $root . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $destRel);
if (!is_file($srcImg)) {
    fwrite(STDERR, "Missing store image: {$srcImg}\n");
    exit(1);
}
$dir = dirname($destAbs);
if (!is_dir($dir)) {
    mkdir($dir, 0777, true);
}
if (!@copy($srcImg, $destAbs)) {
    fwrite(STDERR, "Could not copy store image to {$destRel}\n");
    exit(1);
}
$storeFrontPath = str_replace('\\', '/', $destRel);

// Idempotent: remove previous seed for this marker
$existing = $pdo->prepare("SELECT id, unique_freezer_id, store_id FROM freezers WHERE notes = :n LIMIT 1");
$existing->execute(['n' => $marker]);
$old = $existing->fetch(PDO::FETCH_ASSOC);
if ($old) {
    $fid = (int)$old['id'];
    $sid = (int)$old['store_id'];
    echo "Removing previous seed freezer #{$fid} ({$old['unique_freezer_id']})…\n";
    try {
        $pdo->prepare('DELETE FROM kyc_verifications WHERE freezer_id = :fid')->execute(['fid' => $fid]);
    } catch (Throwable $e) {
    }
    try {
        $pdo->prepare('DELETE FROM freezer_placements WHERE freezer_id = :fid')->execute(['fid' => $fid]);
    } catch (Throwable $e) {
    }
    try {
        $pdo->prepare("UPDATE asset_tags SET freezer_id = NULL, status = 'unused', assigned_at = NULL WHERE freezer_id = :fid")->execute(['fid' => $fid]);
    } catch (Throwable $e) {
    }
    $pdo->prepare('DELETE FROM freezers WHERE id = :fid')->execute(['fid' => $fid]);
    $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM freezers WHERE store_id = :sid');
    $cntStmt->execute(['sid' => $sid]);
    if ((int)$cntStmt->fetchColumn() === 0) {
        $pdo->prepare('DELETE FROM stores WHERE id = :sid')->execute(['sid' => $sid]);
        echo "Removed previous store #{$sid}\n";
    }
}

$city = 'Thane';
$pincode = '400601';
$zone = 'WEST';
$locationCode = MasterData::resolveLocationCodeForCity($city, 'THA1');

$outletId = Store::generateOutletId([
    'city' => $city,
    'zone' => $zone,
    'pincode' => $pincode,
    'location_code' => $locationCode,
    'location_type' => 'Retail Store',
]);

$storeId = Store::create([
    'outlet_id' => $outletId,
    'store_name' => 'New Sahyadri Chemist & Druggist',
    'customer_name' => 'Baskin Robbins',
    'distributor_name' => '',
    'contact_person' => '',
    'phone_number' => '',
    'email' => '',
    'aadhar_number' => '',
    'fssai_number' => '',
    'gst_number' => '27AAUFN7491A1ZU',
    'address' => 'Lal Bahadur Shastri Marg, Kolse Wadi, Majiwada, Thane',
    'city' => $city,
    'state' => 'Maharashtra',
    'pincode' => $pincode,
    'zone' => $zone,
    'location_type' => 'Retail Store',
    'latitude' => $lat,
    'longitude' => $lng,
    'gps_accuracy' => 15,
    'gps_captured_at' => date('Y-m-d H:i:s'),
    'location_link' => $mapsUrl,
    'image_store_front' => $storeFrontPath,
    'status' => 'Active',
    'created_by' => $adminId,
]);

$installDate = date('Y-m-d');
$freezerId = Freezer::create([
    'store_id' => $storeId,
    'freezer_type' => 'DF',
    'company_code' => 'RW',
    'model_number' => 'SFR550DDU',
    'capacity_litres' => 550,
    'freezer_condition' => 'WORKING CONDITION',
    'freezer_placed_at' => 'Shop entrance / front',
    'location_code' => $locationCode,
    'pincode' => $pincode,
    'zone' => $zone,
    'install_month_year' => date('my'),
    'installation_date' => $installDate,
    'image_left_side' => null,
    'status' => 'Active',
    'notes' => $marker,
    'created_by' => $adminId,
    'created_by_name' => $adminName,
]);

$row = Freezer::findById($freezerId);
$uid = (string)($row['unique_freezer_id'] ?? '');

echo "Created store #{$storeId} outlet={$outletId}\n";
echo "Created freezer #{$freezerId} id={$uid}\n";
echo "Store front: {$storeFrontPath}\n";
echo "Maps: {$mapsUrl}\n";
echo "Open: profile_view.php?id=" . rawurlencode($uid) . "\n";

