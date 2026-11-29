<?php
namespace App\Services;

use App\Config\AppConfig;
use App\Models\Store;
use App\Models\Freezer;
use App\Models\MasterData;
use App\Services\FileUploadService;
use Exception;

class ImportExportService {

    /** IoT columns reserved for next phase when AppConfig::IOT_ENABLED is false */
    private static function iotFieldNames(): array {
        return [
            'iot_serial', 'iot_imei', 'iot_sim_number', 'iot_sim_company',
            'iot_type', 'iot_owner', 'iot_model',
            'iot_battery_percentage', 'iot_power_status', 'iot_last_ping_at',
            'image_iot_device',
        ];
    }

    private static function withoutIotColumns(array $columns): array {
        if (AppConfig::IOT_ENABLED) {
            return $columns;
        }
        $iot = array_flip(self::iotFieldNames());
        return array_values(array_filter($columns, static fn($col) => !isset($iot[$col])));
    }

    /**
     * Canonical CSV columns — Freezer ID parts kept in sequence order:
     * TYPE → BRAND → MODEL → LOCATION → MMYY → PIN → (random seq auto) → UNIQUE_ID
     */
    public static function hubColumns(): array {
        return self::withoutIotColumns([
            // Filter sequence: Zone → State → City → PIN → location type
            // location_code / outlet_id / unique_freezer_id / asset_tag_code → auto on import
            'zone',
            'state',
            'city',
            'pincode',
            'location_type',
            // Store identity
            'store_name',
            'customer_name',
            'distributor_name',
            'address',
            // Paste Google Maps share link only — lat/lng auto from link
            'location_link',
            // Operator / compliance
            'contact_person',
            'phone_number',
            'email',
            'aadhar_number',
            'fssai_number',
            'gst_number',
            'store_status',
            // Full names; maps to codes (Deep Freezer→DF, Rockwell→RW). Unique ID + QR auto.
            'freezer_type',
            'company',
            'model_number',
            'installation_date',
            'capacity_litres',
            'freezer_condition',
            'status',
            // SIM ICCID always in template (required); company always Airtel (not a column)
            'sim_number',
            // IoT device (optional — blank = no device; next phase)
            'iot_serial',
            'iot_imei',
            'iot_type',
            'iot_owner',
            'iot_model',
            'notes',
        ]);
    }

    public static function sampleRows(): array {
        // Combined Store + Freezer hub samples (no image columns — photos via app later)
        // location_code / outlet_id / unique_freezer_id / asset_tag_code → auto (not in template)
        $base = [
            'zone' => 'WEST',
            'state' => 'Gujarat',
            'city' => 'Ahmedabad',
            'pincode' => '380009',
            'location_type' => 'Retail Store',
            'store_name' => 'Baskin Robbins - CG Road Hub',
            'customer_name' => 'Baskin Robbins India',
            'distributor_name' => '',
            'address' => 'Shop 12, CG Road',
            'location_link' => 'https://maps.google.com/?q=23.0338,72.5570',
            'contact_person' => 'Store Manager',
            'phone_number' => '9876543210',
            'email' => 'manager@example.com',
            'aadhar_number' => '',
            'fssai_number' => '',
            'gst_number' => '',
            'store_status' => 'Active',
            'freezer_type' => 'Deep Freezer',
            'company' => 'Rockwell',
            'model_number' => 'SFR550DDU',
            'installation_date' => date('Y-m-d'),
            'capacity_litres' => '550',
            'freezer_condition' => 'WORKING CONDITION',
            'status' => 'Active',
            'sim_number' => '89919225034008649389', // ICCID digits required; company always Airtel
            'iot_serial' => 'RF-IOT-99210',
            'iot_imei' => '864201048291048',
            'iot_type' => 'Temperature & GPS',
            'iot_owner' => 'ReeferON Own Device',
            'iot_model' => 'RF-T100',
            'notes' => 'phone + sim_number required · Airtel fixed · IDs/QR auto · photos later in app',
        ];

        $rows = [];
        $rows[] = $base;

        $row2 = $base;
        $row2['iot_serial'] = 'RF-IOT-99211';
        $row2['iot_imei'] = '';
        $row2['sim_number'] = '89919225034008649390';
        $row2['notes'] = '2nd freezer — same store_name/city/PIN → reuse store; IDs auto';
        $rows[] = $row2;

        $row3 = $base;
        $row3['store_name'] = 'Baskin Robbins - SG Highway Hub';
        $row3['address'] = 'Near SG Highway';
        $row3['pincode'] = '380054';
        $row3['sim_number'] = '89919225034008649391';
        $row3['iot_serial'] = 'RF-IOT-99212';
        $row3['iot_imei'] = '';
        $row3['notes'] = 'New store — location_code + outlet_id + Unique ID + QR auto';
        $rows[] = $row3;

        return $rows;
    }

    /**
     * All columns that can create / fill a store profile (matches Store::create).
     * Photos = filename only in uploads/import/.
     */
    public static function storeColumns(): array {
        return [
            // Location filters
            'zone',
            'state',
            'city',
            'pincode',
            'location_type',
            // location_code + outlet_id auto
            'store_name',
            'customer_name',
            'distributor_name',
            'address',
            // Google Maps share link only (lat/lng derived automatically)
            'location_link',
            // Operator / compliance
            'contact_person',
            'phone_number',
            'email',
            'aadhar_number',
            'fssai_number',
            'gst_number',
            'status',
            // Photos → uploads/import/
            'image_store_front',
            'image_aadhar_card',
            'image_aadhar_back',
            // Freezer — Unique ID + QR auto
            'freezer_type',
            'company',
            'model_number',
            'image_left_side',
        ];
    }

    public static function freezerColumns(): array {
        return [
            // Filter / link by location + store (location_code / outlet_id / unique_freezer_id auto)
            'zone',
            'state',
            'city',
            'pincode',
            'store_name',
            // Freezer specs
            'freezer_type',
            'company',
            'model_number',
            'installation_date',
            'capacity_litres',
            'freezer_condition',
            'status',
            // Photos
            'image_left_side',
            'image_right_side',
            'notes',
        ];
    }

    public static function iotColumns(): array {
        return [
            // Filter helpers (optional on IoT sheet)
            'zone',
            'city',
            'outlet_id',
            'store_name',
            'unique_freezer_id',
            'iot_serial',
            'iot_imei',
            'iot_sim_number',
            'iot_sim_company',
            'iot_type',
            'iot_owner',
            'iot_model',
            'image_iot_device',
            'notes',
        ];
    }

    private static function streamCsv(string $filename, array $columns, array $rows): void {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);
        $out = fopen('php://output', 'w');
        fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
        fputcsv($out, $columns);
        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) {
                $line[] = $row[$col] ?? '';
            }
            fputcsv($out, $line);
        }
        fclose($out);
    }

    /** Columns the filler must complete for a valid profile row. */
    public static function hubRequiredColumns(): array {
        return [
            'zone',
            'city',
            'pincode',
            'store_name',
            'address',
            'location_link',
            'phone_number',
            'freezer_type',
            'company',
            'model_number',
            'installation_date',
            'sim_number', // ICCID digits (SIM company always Airtel)
        ];
    }

    /** Import Excel header colors: coral = required, gray = optional. */
    public static function templateColumnSection(string $col): string {
        return in_array($col, self::hubRequiredColumns(), true) ? 'required' : 'optional';
    }

    public static function hubColumnSection(string $col): string {
        static $iot = [
            'iot_serial', 'iot_imei', 'iot_sim_number', 'iot_sim_company',
            'iot_type', 'iot_owner', 'iot_model',
            'iot_battery_percentage', 'iot_power_status', 'iot_last_ping_at',
            'image_iot_device',
        ];
        static $freezer = [
            'freezer_type', 'freezer_type_code', 'company', 'company_code', 'model_number',
            'installation_date', 'install_month_year', 'pincode_last3', 'unit_sequence',
            'unique_freezer_id', 'capacity_litres', 'freezer_condition', 'status',
            'image_left_side', 'image_right_side', 'qr_code_path', 'qr_code_data',
            'sim_number', 'sim_company', 'image_sim', 'image_sim_back',
            'freezer_created_at', 'freezer_updated_at',
            'last_kyc_at', 'next_kyc_due', 'kyc_status',
        ];
        if (in_array($col, $iot, true)) {
            return 'iot';
        }
        if (in_array($col, $freezer, true)) {
            return 'freezer';
        }
        if ($col === 'notes') {
            return 'notes';
        }
        return 'store';
    }

    /**
     * Full export columns — full names + short codes + all store/freezer/IoT fields.
     */
    public static function exportColumns(): array {
        return self::withoutIotColumns([
            // STORE
            'zone',
            'state',
            'city',
            'pincode',
            'location_type',
            'location_code',
            'outlet_id',
            'store_name',
            'customer_name',
            'distributor_name',
            'address',
            'latitude',
            'longitude',
            'gps_accuracy',
            'gps_captured_at',
            'location_link',
            'contact_person',
            'phone_number',
            'email',
            'aadhar_number',
            'fssai_number',
            'gst_number',
            'store_status',
            'image_store_front',
            'image_aadhar_card',
            'image_aadhar_back',
            'store_created_at',
            'store_updated_at',
            // FREEZER — full name then short code
            'freezer_type',
            'freezer_type_code',
            'company',
            'company_code',
            'model_number',
            'installation_date',
            'install_month_year',
            'pincode_last3',
            'unit_sequence',
            'unique_freezer_id',
            'capacity_litres',
            'freezer_condition',
            'status',
            'image_left_side',
            'image_right_side',
            'qr_code_path',
            'qr_code_data',
            'sim_number',
            'sim_company',
            'image_sim',
            'image_sim_back',
            'freezer_created_at',
            'freezer_updated_at',
            // AMC (6-month from install / last AMC)
            'last_kyc_at',
            'next_kyc_due',
            'kyc_status',
            // IOT (next phase)
            'iot_serial',
            'iot_imei',
            'iot_sim_number',
            'iot_sim_company',
            'iot_type',
            'iot_owner',
            'iot_model',
            'iot_battery_percentage',
            'iot_power_status',
            'iot_last_ping_at',
            'image_iot_device',
            'notes',
        ]);
    }

    /** Real .xlsx — only header cell fill colors differ (Store / Freezer / IoT). */
    private static function streamXlsx(
        string $filename,
        array $columns,
        array $rows,
        callable $sectionOf,
        string $sheetName = 'Hub Template'
    ): void {
        (new ExcelXlsxWriter($sectionOf))
            ->setSheetName($sheetName)
            ->setColumns($columns)
            ->setRows($rows)
            ->stream($filename);
    }

    /** Combined Store + Freezer hub template (IoT columns only when enabled). */
    public static function streamTemplate(): void {
        $name = AppConfig::IOT_ENABLED
            ? 'reeferon_hub_store_freezer_iot_template_v4.xlsx'
            : 'reeferon_hub_store_freezer_template_v4.xlsx';
        self::streamXlsx(
            $name,
            self::hubColumns(),
            self::sampleRows(),
            // One header color for all columns (no required/optional split)
            static fn () => 'store'
        );
    }

    /** Same columns as hub Excel, plain CSV for direct import. */
    public static function streamTemplateCsv(): void {
        $name = AppConfig::IOT_ENABLED
            ? 'reeferon_hub_store_freezer_iot_template_v4.csv'
            : 'reeferon_hub_store_freezer_template_v4.csv';
        self::streamCsv(
            $name,
            self::hubColumns(),
            self::sampleRows()
        );
    }

    /** Sample row with every store-profile field filled (or blank = auto). */
    public static function storeSampleRows(): array {
        return [[
            'zone' => 'WEST',
            'state' => 'Gujarat',
            'city' => 'Ahmedabad',
            'pincode' => '380009',
            'location_type' => 'Retail Store',
            'store_name' => 'Baskin Robbins - CG Road Hub',
            'customer_name' => 'Baskin Robbins India',
            'distributor_name' => '',
            'address' => 'Shop 12, CG Road',
            'location_link' => 'https://maps.google.com/?q=23.0338,72.5570',
            'contact_person' => 'Store Manager',
            'phone_number' => '9876543210',
            'email' => 'manager@example.com',
            'aadhar_number' => '',
            'fssai_number' => '',
            'gst_number' => '',
            'status' => 'Active',
            'image_store_front' => 'store_cg_road_front.jpg',
            'image_aadhar_card' => 'manager_aadhar_front.jpg',
            'image_aadhar_back' => 'manager_aadhar_back.jpg',
            'freezer_type' => 'Deep Freezer',
            'company' => 'Rockwell',
            'model_number' => 'SFR550DDU',
            'image_left_side' => '',
        ]];
    }

    public static function streamStoreTemplate(): void {
        self::streamXlsx(
            'reeferon_store_template_v3.xlsx',
            self::storeColumns(),
            self::storeSampleRows(),
            static fn () => 'store'
        );
    }

    /** Store-only CSV — all fields that build a store profile (no freezer columns). */
    public static function streamStoreTemplateCsv(): void {
        self::streamCsv(
            'reeferon_store_template_v3.csv',
            self::storeColumns(),
            self::storeSampleRows()
        );
    }

    public static function streamFreezerTemplate(): void {
        $rows = [];
        foreach ([1, 2, 3] as $i) {
            $rows[] = [
                'zone' => 'WEST',
                'state' => 'Gujarat',
                'city' => 'Ahmedabad',
                'pincode' => '380009',
                'store_name' => 'Baskin Robbins - Sample Hub' . ($i > 1 ? ' ' . $i : ''),
                'freezer_type' => 'Deep Freezer',
                'company' => 'Rockwell',
                'model_number' => 'SFR550DDU',
                'installation_date' => date('Y-m-d'),
                'capacity_litres' => '550',
                'freezer_condition' => 'WORKING CONDITION',
                'status' => 'Active',
                'image_left_side' => "freezer_{$i}_left.jpg",
                'image_right_side' => "freezer_{$i}_right.jpg",
                'notes' => 'IDs auto · match store by name/city/PIN · photos in uploads/import/',
            ];
        }
        self::streamXlsx(
            'reeferon_freezer_template_v2.xlsx',
            self::freezerColumns(),
            $rows,
            static function (string $col): string {
                if (in_array($col, ['zone', 'state', 'city', 'pincode', 'store_name'], true)) {
                    return 'store';
                }
                if ($col === 'notes') {
                    return 'notes';
                }
                return 'freezer';
            }
        );
    }

    public static function streamIotTemplate(): void {
        $row = [
            'zone' => 'WEST',
            'city' => 'Ahmedabad',
            'outlet_id' => '',
            'store_name' => 'Baskin Robbins - Sample Hub',
            'unique_freezer_id' => 'DF-RW-SFR550DDU-AMD1-0326-380009-A7K2M9',
            'iot_serial' => 'RF-IOT-99210',
            'iot_imei' => '864201048291048',
            'iot_sim_number' => '8991000900123456789',
            'iot_sim_company' => 'Jio',
            'iot_type' => 'Temperature & GPS',
            'iot_owner' => 'ReeferON Own Device',
            'iot_model' => 'RF-T100',
            'image_iot_device' => 'iot_AAA001_device.jpg',
            'notes' => 'Link IoT to existing freezer Unique ID',
        ];
        $row2 = [
            'zone' => 'WEST',
            'city' => 'Ahmedabad',
            'outlet_id' => '',
            'store_name' => 'Baskin Robbins - Sample Hub 2',
            'unique_freezer_id' => 'DF-RW-SFR550DDU-AMD1-0326-380009-B8L3N0',
            'iot_serial' => 'RF-IOT-99211',
            'iot_imei' => '',
            'iot_sim_number' => '8991000900123456790',
            'iot_sim_company' => 'Airtel',
            'iot_type' => 'Temperature & GPS',
            'iot_owner' => 'ReeferON Own Device',
            'iot_model' => 'RF-T100',
            'image_iot_device' => 'iot_AAA002_device.jpg',
            'notes' => '',
        ];
        self::streamXlsx(
            'reeferon_iot_template.xlsx',
            self::iotColumns(),
            [$row, $row2],
            static function (string $col): string {
                if (in_array($col, ['iot_serial', 'iot_imei', 'iot_sim_number', 'iot_sim_company', 'iot_type', 'iot_owner', 'iot_model', 'image_iot_device'], true)) {
                    return 'iot';
                }
                if ($col === 'notes') {
                    return 'notes';
                }
                if ($col === 'unique_freezer_id') {
                    return 'freezer';
                }
                return 'store';
            }
        );
    }

    /**
     * Build export filters from request (calendar range + optional field).
     *
     * @param array<string, mixed> $src Usually $_GET
     * @return array<string, mixed>
     */
    public static function filtersFromRequest(array $src = []): array {
        $dateFrom = trim((string)($src['date_from'] ?? ''));
        $dateTo = trim((string)($src['date_to'] ?? ''));
        $dateField = strtolower(trim((string)($src['date_field'] ?? 'installation_date')));
        if (!in_array($dateField, ['installation_date', 'created_at', 'updated_at'], true)) {
            $dateField = 'installation_date';
        }
        $filters = [
            'date_field' => $dateField,
            'date_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) ? $dateFrom : '',
            'date_to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo) ? $dateTo : '',
        ];
        // Swap if user picked reverse range
        if ($filters['date_from'] !== '' && $filters['date_to'] !== '' && $filters['date_from'] > $filters['date_to']) {
            $tmp = $filters['date_from'];
            $filters['date_from'] = $filters['date_to'];
            $filters['date_to'] = $tmp;
        }
        return $filters;
    }

    private static function exportFileStamp(array $filters = []): string {
        $base = date('Ymd_His');
        $from = trim((string)($filters['date_from'] ?? ''));
        $to = trim((string)($filters['date_to'] ?? ''));
        if ($from !== '' && $to !== '') {
            return $from . '_to_' . $to;
        }
        if ($from !== '') {
            return 'from_' . $from . '_' . $base;
        }
        if ($to !== '') {
            return 'to_' . $to . '_' . $base;
        }
        return $base;
    }

    /** Full hub export as .xlsx — all details (full name + short code) + colored headers. */
    public static function streamExport(array $filters = []): void {
        $mappedRows = self::buildExportRows($filters);
        self::streamXlsx(
            'reeferon_hub_export_' . self::exportFileStamp($filters) . '.xlsx',
            self::exportColumns(),
            $mappedRows,
            [self::class, 'hubColumnSection'],
            'Hub Export'
        );
    }

    /** Same full export as CSV (no colors). */
    public static function streamExportCsv(array $filters = []): void {
        $mappedRows = self::buildExportRows($filters);
        self::streamCsv(
            'reeferon_hub_export_' . self::exportFileStamp($filters) . '.csv',
            self::exportColumns(),
            $mappedRows
        );
    }

    /** Full CSV export for Profiles Directory (respects current filters). */
    public static function streamProfilesExportCsv(array $filters = []): void {
        $mappedRows = self::buildExportRows($filters, 5000);
        self::streamCsv(
            'freezer_profiles_full_' . date('Ymd_His') . '.csv',
            self::exportColumns(),
            $mappedRows
        );
    }

    /** Full Excel export for Profiles Directory (respects current filters). */
    public static function streamProfilesExportXlsx(array $filters = []): void {
        $mappedRows = self::buildExportRows($filters, 5000);
        self::streamXlsx(
            'freezer_profiles_full_' . date('Ymd_His') . '.xlsx',
            self::exportColumns(),
            $mappedRows,
            [self::class, 'hubColumnSection'],
            'Profiles Export'
        );
    }

    /**
     * @param array<string, mixed> $filters Optional Profiles Directory filters
     * @return list<array<string, scalar|null>>
     */
    public static function buildExportRows(array $filters = [], int $limit = 3000): array {
        $pdo = \App\Config\Database::getConnection();
        $gap = (int)\App\Models\FreezerLifecycle::KYC_GAP_MONTHS;
        if ($gap < 1) {
            $gap = 12;
        }
        $dueExpr = \App\Models\FreezerLifecycle::kycDueSqlExpr('f', $gap);
        $alertExpr = \App\Models\FreezerLifecycle::kycAlertSqlExpr('f', $gap);

        [$where, $params] = \App\Models\Freezer::exportFilterParts($filters);
        $whereClause = implode(' AND ', $where);
        // Hard cap keeps export memory safe on WAMP.
        $limit = max(1, min(5000, $limit));

        $sql = "SELECT f.*,
                       s.store_name, s.outlet_id, s.customer_name, s.distributor_name,
                       s.contact_person, s.phone_number, s.email AS store_email, s.aadhar_number,
                       s.fssai_number, s.gst_number,
                       s.address AS store_address, s.city AS store_city, s.state AS store_state,
                       s.pincode AS store_pincode, s.zone AS store_zone, s.location_type,
                       s.latitude AS store_latitude, s.longitude AS store_longitude,
                       s.gps_accuracy, s.gps_captured_at, s.location_link AS store_location_link,
                       s.image_store_front, s.image_aadhar_card, s.image_aadhar_back,
                       s.status AS store_status,
                       s.created_at AS store_created_at, s.updated_at AS store_updated_at,
                       i.device_serial AS iot_serial, i.imei_or_mac AS iot_imei,
                       i.sim_number AS iot_sim_number, i.sim_company AS iot_sim_company,
                       i.device_type AS iot_type, i.device_owner AS iot_owner, i.oem_model AS iot_model,
                       i.battery_percentage AS iot_battery_percentage,
                       i.power_status AS iot_power_status, i.last_ping_at AS iot_last_ping_at,
                       (
                           SELECT MAX(k.verified_at) FROM `kyc_verifications` k
                           WHERE k.freezer_id = f.id AND k.store_id = f.store_id
                       ) AS last_kyc_at,
                       {$dueExpr} AS next_kyc_due,
                       {$alertExpr} AS alert_from
                FROM `freezers` f
                INNER JOIN `stores` s ON f.store_id = s.id
                LEFT JOIN `iot_devices` i ON i.freezer_id = f.id
                WHERE {$whereClause}
                ORDER BY f.unit_sequence ASC, f.unique_freezer_id ASC, f.id ASC
                LIMIT {$limit}";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue(':' . $k, $v);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $today = date('Y-m-d');
        $out = [];
        foreach ($rows as $r) {
            $phone = preg_replace('/\D/', '', (string)($r['phone_number'] ?? ''));
            if (strlen($phone) === 12 && str_starts_with($phone, '91')) {
                $phone = substr($phone, 2);
            }
            $phone = strlen($phone) >= 10 ? substr($phone, -10) : $phone;

            $typeCode = strtoupper(trim((string)($r['freezer_type'] ?? '')));
            $brandCode = strtoupper(trim((string)($r['company_code'] ?? '')));
            $nextDue = (string)($r['next_kyc_due'] ?? '');
            $alertFrom = (string)($r['alert_from'] ?? '');
            // Pending from 1 month before due date
            $kycStatus = ($alertFrom !== '' && $alertFrom <= $today) ? 'Pending' : 'OK';

            $mapsLink = trim((string)($r['store_location_link'] ?? ''));
            if ($mapsLink === '' && !empty($r['store_latitude']) && !empty($r['store_longitude'])) {
                $mapsLink = 'https://maps.google.com/?q=' . rawurlencode($r['store_latitude'] . ',' . $r['store_longitude']);
            }

            $out[] = [
                'zone' => $r['store_zone'] ?? 'WEST',
                'state' => $r['store_state'] ?? '',
                'city' => $r['store_city'] ?? '',
                'pincode' => $r['store_pincode'] ?? '',
                'location_type' => $r['location_type'] ?? 'Retail Store',
                'location_code' => $r['location_code'] ?? '',
                'outlet_id' => $r['outlet_id'] ?? '',
                'store_name' => $r['store_name'] ?? '',
                'customer_name' => $r['customer_name'] ?? '',
                'distributor_name' => $r['distributor_name'] ?? '',
                'address' => $r['store_address'] ?? '',
                'latitude' => $r['store_latitude'] ?? '',
                'longitude' => $r['store_longitude'] ?? '',
                'gps_accuracy' => $r['gps_accuracy'] ?? '',
                'gps_captured_at' => $r['gps_captured_at'] ?? '',
                'location_link' => $mapsLink,
                'contact_person' => $r['contact_person'] ?? '',
                'phone_number' => $phone,
                'email' => $r['store_email'] ?? '',
                'aadhar_number' => $r['aadhar_number'] ?? '',
                'fssai_number' => $r['fssai_number'] ?? '',
                'gst_number' => $r['gst_number'] ?? '',
                'store_status' => $r['store_status'] ?? '',
                'image_store_front' => $r['image_store_front'] ?? '',
                'image_aadhar_card' => $r['image_aadhar_card'] ?? '',
                'image_aadhar_back' => $r['image_aadhar_back'] ?? '',
                'store_created_at' => $r['store_created_at'] ?? '',
                'store_updated_at' => $r['store_updated_at'] ?? '',
                'freezer_type' => MasterData::freezerTypeName($typeCode),
                'freezer_type_code' => $typeCode,
                'company' => MasterData::brandName($brandCode),
                'company_code' => $brandCode,
                'model_number' => $r['model_number'] ?? '',
                'installation_date' => $r['installation_date'] ?? '',
                'install_month_year' => $r['install_month_year'] ?? '',
                'pincode_last3' => $r['pincode_last3'] ?? '',
                'unit_sequence' => $r['unit_sequence'] ?? '',
                'unique_freezer_id' => $r['unique_freezer_id'] ?? '',
                'capacity_litres' => $r['capacity_litres'] ?? '',
                'freezer_condition' => $r['freezer_condition'] ?? '',
                'status' => $r['status'] ?? 'Active',
                'image_left_side' => $r['image_left_side'] ?? '',
                'image_right_side' => $r['image_right_side'] ?? '',
                'qr_code_path' => $r['qr_code_path'] ?? '',
                'qr_code_data' => $r['qr_code_data'] ?? '',
                'sim_number' => $r['sim_number'] ?? '',
                'sim_company' => $r['sim_company'] ?? '',
                'image_sim' => $r['image_sim'] ?? '',
                'image_sim_back' => $r['image_sim_back'] ?? '',
                'freezer_created_at' => $r['created_at'] ?? '',
                'freezer_updated_at' => $r['updated_at'] ?? '',
                'last_kyc_at' => $r['last_kyc_at'] ?? '',
                'next_kyc_due' => $nextDue,
                'kyc_status' => $kycStatus,
                'iot_serial' => $r['iot_serial'] ?? '',
                'iot_imei' => $r['iot_imei'] ?? '',
                'iot_sim_number' => $r['iot_sim_number'] ?? '',
                'iot_sim_company' => $r['iot_sim_company'] ?? '',
                'iot_type' => $r['iot_type'] ?? '',
                'iot_owner' => $r['iot_owner'] ?? '',
                'iot_model' => $r['iot_model'] ?? '',
                'iot_battery_percentage' => $r['iot_battery_percentage'] ?? '',
                'iot_power_status' => $r['iot_power_status'] ?? '',
                'iot_last_ping_at' => $r['iot_last_ping_at'] ?? '',
                'image_iot_device' => $r['image_iot_device'] ?? '',
                'notes' => $r['notes'] ?? '',
            ];
        }
        return $out;
    }

    /**
     * Import CSV hub file. Returns summary array.
     */
    public static function importHubCsv(string $tmpPath, int $createdBy): array {
        $fh = fopen($tmpPath, 'r');
        if (!$fh) {
            throw new Exception('Unable to read uploaded CSV file.');
        }

        // Skip BOM
        $bom = fread($fh, 3);
        if ($bom !== chr(0xEF) . chr(0xBB) . chr(0xBF)) {
            rewind($fh);
        }

        $header = fgetcsv($fh);
        if (!$header || count($header) < 5) {
            fclose($fh);
            throw new Exception('CSV header row is missing or invalid.');
        }

        $header = array_map(function ($h) {
            return strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string)$h)));
        }, $header);

        // Store profile columns always required. Freezer columns only if this is a hub template.
        $required = ['store_name', 'address', 'city', 'pincode'];
        foreach ($required as $col) {
            if (!in_array($col, $header, true)) {
                fclose($fh);
                throw new Exception("CSV is missing required column: {$col}");
            }
        }
        $hasFreezerHeader = in_array('freezer_type', $header, true)
            || in_array('model_number', $header, true);
        if ($hasFreezerHeader) {
            foreach (['freezer_type', 'model_number'] as $col) {
                if (!in_array($col, $header, true)) {
                    fclose($fh);
                    throw new Exception("CSV is missing required column: {$col}");
                }
            }
            if (!in_array('company', $header, true) && !in_array('company_code', $header, true)) {
                fclose($fh);
                throw new Exception('CSV is missing required column: company (full name e.g. Rockwell)');
            }
        }

        $created = 0;
        $skipped = 0;
        $errors = [];
        $rowNum = 1;

        while (($data = fgetcsv($fh)) !== false) {
            $rowNum++;
            if (count(array_filter($data, fn($v) => trim((string)$v) !== '')) === 0) {
                continue;
            }

            $row = [];
            foreach ($header as $i => $key) {
                $row[$key] = isset($data[$i]) ? trim((string)$data[$i]) : '';
            }

            try {
                self::importOneRow($row, $createdBy);
                $created++;
            } catch (Exception $e) {
                $skipped++;
                if (count($errors) < 25) {
                    $errors[] = "Row {$rowNum}: " . $e->getMessage();
                }
            }
        }

        fclose($fh);

        return [
            'created' => $created,
            'skipped' => $skipped,
            'errors' => $errors,
            'rows_read' => max(0, $rowNum - 1),
        ];
    }

    private static function importOneRow(array $row, int $createdBy): void {
        $storeName = $row['store_name'] ?? '';
        $address = $row['address'] ?? '';
        $city = $row['city'] ?? '';
        $pincode = preg_replace('/\D/', '', $row['pincode'] ?? '');
        $freezerTypeRaw = trim($row['freezer_type'] ?? '');
        $companyRaw = trim($row['company'] ?? ($row['company_code'] ?? ($row['brand'] ?? '')));
        $modelNumber = trim($row['model_number'] ?? '');
        $leftName = trim((string)($row['image_left_side'] ?? ''));
        $locationCode = MasterData::resolveLocationCodeForCity($city, $row['location_code'] ?? '');

        // Every import row creates store profile + freezer + QR.
        // Missing freezer fields → defaults (Deep Freezer / Rockwell / SFR550DDU).
        if ($storeName === '' || $address === '' || $city === '') {
            throw new Exception('store_name, address and city are required.');
        }
        if (!preg_match('/^\d{6}$/', $pincode)) {
            throw new Exception('pincode must be 6 digits.');
        }
        $phoneDigits = preg_replace('/\D/', '', (string)($row['phone_number'] ?? ''));
        if (strlen($phoneDigits) > 10) {
            $phoneDigits = substr($phoneDigits, -10);
        }
        if (!preg_match('/^[6-9]\d{9}$/', $phoneDigits)) {
            throw new Exception('phone_number (store) is required — 10-digit mobile.');
        }
        $row['phone_number'] = $phoneDigits;

        if ($freezerTypeRaw === '') {
            $freezerTypeRaw = 'Deep Freezer';
        }
        if ($companyRaw === '') {
            $companyRaw = 'Rockwell';
        }
        if ($modelNumber === '') {
            $modelNumber = 'SFR550DDU';
        }

        $freezerType = MasterData::resolveFreezerTypeCode($freezerTypeRaw);
        $companyCode = MasterData::resolveBrandCode($companyRaw);
        if (!$freezerType) {
            throw new Exception("Unknown freezer_type '{$freezerTypeRaw}'. Use full name e.g. Deep Freezer.");
        }
        if (!$companyCode) {
            throw new Exception("Unknown company '{$companyRaw}'. Use full name e.g. Rockwell.");
        }

        $installDate = trim($row['installation_date'] ?? '');
        if ($installDate === '') {
            $installDate = date('Y-m-d');
        } elseif (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $installDate)) {
            [$dd, $mm, $yyyy] = explode('/', $installDate);
            $installDate = "{$yyyy}-{$mm}-{$dd}";
        } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $installDate)) {
            $ts = strtotime($installDate);
            if ($ts === false) {
                throw new Exception('Invalid installation_date. Use YYYY-MM-DD.');
            }
            $installDate = date('Y-m-d', $ts);
        }

        $uniqueId = strtoupper(trim($row['unique_freezer_id'] ?? ''));
        if ($uniqueId !== '' && FreezerIdGenerator::isDuplicate($uniqueId)) {
            throw new Exception("Freezer ID '{$uniqueId}' already exists.");
        }

        $assetTagCode = strtoupper(trim((string)($row['asset_tag_code'] ?? '')));

        $outletId = trim($row['outlet_id'] ?? '');
        $existingStore = $outletId !== '' ? Store::findByOutletId($outletId) : null;

        // Image columns removed from template — photos optional (legacy CSV still accepted)
        $storeFrontName = trim((string)($row['image_store_front'] ?? ''));
        $rightName = trim((string)($row['image_right_side'] ?? ''));
        $iotEnabled = AppConfig::IOT_ENABLED;
        $iotImgName = $iotEnabled ? trim((string)($row['image_iot_device'] ?? '')) : '';

        $imgStoreFront = null;
        $imgLeft = null;
        $imgRight = null;
        $imgIot = null;
        $imgAadhar = null;
        $imgAadharBack = null;
        try {
            if ($storeFrontName !== '') {
                $imgStoreFront = FileUploadService::promoteImportImage($storeFrontName, 'stores', 'store_front');
            } elseif ($existingStore) {
                $imgStoreFront = $existingStore['image_store_front'] ?? null;
            }
            if (trim((string)($row['image_aadhar_card'] ?? '')) !== '') {
                $imgAadhar = FileUploadService::promoteImportImage($row['image_aadhar_card'], 'stores', 'aadhar_front');
            }
            if (trim((string)($row['image_aadhar_back'] ?? '')) !== '') {
                $imgAadharBack = FileUploadService::promoteImportImage($row['image_aadhar_back'], 'stores', 'aadhar_back');
            }
            if ($leftName !== '') {
                $imgLeft = FileUploadService::promoteImportImage($leftName, 'freezers', 'frz_full');
            } elseif ($imgStoreFront) {
                $imgLeft = $imgStoreFront;
            }
            if ($rightName !== '') {
                $imgRight = FileUploadService::promoteImportImage($rightName, 'freezers', 'frz_right');
            }
            if ($iotEnabled && $iotImgName !== '') {
                $imgIot = FileUploadService::promoteImportImage($iotImgName, 'iot', 'iot_dev');
            }
        } catch (\Throwable $e) {
            throw new Exception($e->getMessage());
        }

        // Lat/lng: prefer pasted Google Maps link; CSV lat/lng optional; blank → city-center
        $latIn = trim((string)($row['latitude'] ?? ''));
        $lngIn = trim((string)($row['longitude'] ?? ''));
        $lat = $latIn !== '' ? (float)$latIn : null;
        $lng = $lngIn !== '' ? (float)$lngIn : null;
        $mapsLinkIn = trim((string)($row['location_link'] ?? ''));
        if (($lat === null || $lng === null) && $mapsLinkIn !== '') {
            $parsedMaps = \App\Services\MapsLocationParser::parse($mapsLinkIn);
            if ($parsedMaps) {
                $lat = $parsedMaps['lat'];
                $lng = $parsedMaps['lng'];
                if (!empty($parsedMaps['url'])) {
                    $mapsLinkIn = $parsedMaps['url'];
                    $row['location_link'] = $mapsLinkIn;
                }
            }
        }
        $gpsAccuracy = null;
        $keepExistingGps = false;
        if (($lat === null || $lng === null) && $existingStore) {
            $exLat = $existingStore['latitude'] ?? null;
            $exLng = $existingStore['longitude'] ?? null;
            if ($exLat !== null && $exLat !== '' && $exLng !== null && $exLng !== '') {
                $lat = (float)$exLat;
                $lng = (float)$exLng;
                $gpsAccuracy = isset($existingStore['gps_accuracy']) ? (float)$existingStore['gps_accuracy'] : null;
                $keepExistingGps = true;
            }
        }
        if (!$keepExistingGps && ($lat === null || $lng === null)) {
            $cityGps = MasterData::resolveCityGps($city);
            if ($cityGps) {
                $lat = $cityGps['lat'];
                $lng = $cityGps['lng'];
                $gpsAccuracy = $cityGps['accuracy']; // 5000m = city approx
            }
        }

        // Hub: store_status column. Store CSV: status column.
        if (array_key_exists('store_status', $row)) {
            $storeStatus = trim((string)$row['store_status']) ?: 'Active';
        } else {
            $storeStatus = trim((string)($row['status'] ?? 'Active')) ?: 'Active';
        }

        $storePayload = [
            'outlet_id' => $outletId !== '' ? $outletId : Store::generateOutletId([
                'city' => $city,
                'pincode' => $pincode,
                'location_code' => $row['location_code'] ?? '',
            ]),
            'store_name' => $storeName,
            'customer_name' => $row['customer_name'] ?? 'Baskin Robbins',
            'distributor_name' => $row['distributor_name'] ?? '',
            'contact_person' => $row['contact_person'] ?? '',
            'phone_number' => $row['phone_number'] ?? '',
            'email' => $row['email'] ?? '',
            'aadhar_number' => $row['aadhar_number'] ?? '',
            'fssai_number' => $row['fssai_number'] ?? '',
            'gst_number' => $row['gst_number'] ?? '',
            'address' => $address,
            'city' => $city,
            'state' => trim($row['state'] ?? '') !== '' ? trim($row['state']) : 'Unknown',
            'pincode' => $pincode,
            'zone' => strtoupper(trim($row['zone'] ?? 'WEST')) ?: 'WEST',
            'location_type' => $row['location_type'] ?? 'Retail Store',
            'latitude' => $lat,
            'longitude' => $lng,
            'gps_accuracy' => $gpsAccuracy,
            'location_link' => trim((string)($row['location_link'] ?? '')),
            'image_store_front' => $imgStoreFront,
            'image_aadhar_card' => $imgAadhar,
            'image_aadhar_back' => $imgAadharBack,
            'status' => $storeStatus,
            'created_by' => $createdBy,
        ];

        if ($existingStore) {
            $storeId = (int)$existingStore['id'];
            Store::update($storeId, array_merge($storePayload, [
                'outlet_id' => $existingStore['outlet_id'],
            ]));
        } else {
            if ($outletId !== '' && Store::findByOutletId($outletId)) {
                throw new Exception("Outlet ID '{$outletId}' already exists.");
            }
            $storeId = Store::create($storePayload);
        }

        $freezerPayload = [
            'unique_freezer_id' => $uniqueId !== '' ? $uniqueId : null,
            'store_id' => $storeId,
            'freezer_type' => $freezerType,
            'company_code' => $companyCode,
            'model_number' => $modelNumber,
            'capacity_litres' => ($row['capacity_litres'] ?? '') !== '' ? (int)$row['capacity_litres'] : null,
            'freezer_condition' => $row['freezer_condition'] ?? 'WORKING CONDITION',
            'location_code' => $locationCode,
            'pincode' => $pincode,
            'install_month_year' => date('my', strtotime($installDate)),
            'unit_sequence' => null, // always auto AAA001-style on import (zone sequential)
            'installation_date' => $installDate,
            'image_left_side' => $imgLeft,
            'image_right_side' => $imgRight,
            'image_iot_device' => $imgIot,
            'status' => ($row['status'] ?? '') !== '' ? $row['status'] : 'Active',
            'notes' => $row['notes'] ?? '',
            'created_by' => $createdBy,
            'asset_tag_code' => $assetTagCode !== '' ? $assetTagCode : null,
        ];

        // SIM: ICCID digits required; company always same (Airtel)
        $iccid = preg_replace('/\D/', '', (string)($row['sim_number'] ?? $row['iot_sim_number'] ?? ''));
        if ($iccid === '' || strlen($iccid) < 10) {
            throw new Exception('sim_number (SIM ICCID) is required — digits only.');
        }
        $freezerPayload['sim_number'] = $iccid;
        $freezerPayload['sim_company'] = \App\Config\AppConfig::DEFAULT_SIM_COMPANY;

        if ($iotEnabled) {
            $freezerPayload['iot_serial'] = trim($row['iot_serial'] ?? '');
            $freezerPayload['iot_imei'] = trim($row['iot_imei'] ?? '');
            $freezerPayload['iot_sim_number'] = $iccid;
            $freezerPayload['iot_sim_company'] = \App\Config\AppConfig::DEFAULT_SIM_COMPANY;
            $freezerPayload['iot_type'] = trim($row['iot_type'] ?? '') !== '' ? trim($row['iot_type']) : 'Temperature & GPS';
            $freezerPayload['iot_owner'] = trim($row['iot_owner'] ?? '') !== '' ? trim($row['iot_owner']) : 'ReeferON Own Device';
            $freezerPayload['iot_model'] = trim($row['iot_model'] ?? '') !== '' ? trim($row['iot_model']) : 'RF-T100';
        }

        // Creates Unique Freezer ID + Unique-ID QR (or assigns asset_tag_code sticker).
        // Do NOT call ensureForFreezer here — it would overwrite Unique-ID QR with a new RO-tag.
        Freezer::create($freezerPayload);
    }
}
