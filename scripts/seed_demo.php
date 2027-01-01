<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo '403 Forbidden：此腳本僅限命令列（CLI）執行。';
    exit;
}

if (!in_array('--force', $_SERVER['argv'] ?? [], true)) {
    fwrite(
        STDERR,
        '[seed_demo] 警告：此腳本會寫入並覆寫示範資料與帳號，僅供全新示範環境初始化；若確定執行，請加上 --force 參數。' . PHP_EOL
    );
    exit(1);
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/db.php';

/**
 * 取得單一整數 ID，找不到回傳 null。
 */
function seed_fetch_id(PDO $pdo, string $sql, array $params = []): ?int
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $value = $stmt->fetchColumn();
    if ($value === false || $value === null) {
        return null;
    }
    return (int) $value;
}

$demoPasswordEnvs = [
    'admin' => 'PORT_DB_DEMO_ADMIN_PASS',
    'operator' => 'PORT_DB_DEMO_OPERATOR_PASS',
    'viewer' => 'PORT_DB_DEMO_VIEWER_PASS',
];

$demoPasswords = [];
$missingDemoEnv = [];
foreach ($demoPasswordEnvs as $account => $envName) {
    $envValue = getenv($envName);
    if ($envValue === false || $envValue === '') {
        $missingDemoEnv[] = $envName;
        continue;
    }
    $demoPasswords[$account] = $envValue;
}

if ($missingDemoEnv !== []) {
    fwrite(
        STDERR,
        '[seed_demo] 缺少環境變數：' . implode('、', $missingDemoEnv) . '；請設定後再執行（不提供預設密碼）。' . PHP_EOL
    );
    exit(1);
}

$pdo = db();
$tz = new DateTimeZone('Asia/Taipei');
$now = new DateTimeImmutable('now', $tz);
$dt = static fn (DateTimeImmutable $value): string => $value->format('Y-m-d H:i:s');

$pdo->beginTransaction();

try {
    // ================================================================
    // 1. users（3 位示範帳號）
    // ================================================================
    $userSeed = [
        ['username' => 'admin', 'password' => $demoPasswords['admin'], 'display_name' => '系統管理員', 'role' => 'ADMIN'],
        ['username' => 'operator', 'password' => $demoPasswords['operator'], 'display_name' => '港灣營運人員', 'role' => 'OPERATOR'],
        ['username' => 'viewer', 'password' => $demoPasswords['viewer'], 'display_name' => '資料檢視者', 'role' => 'VIEWER'],
    ];
    $userIds = [];
    $selUser = $pdo->prepare('SELECT id, password_hash, display_name, role, is_active FROM users WHERE username = :username LIMIT 1');
    $insUser = $pdo->prepare('INSERT INTO users (username, password_hash, display_name, role, is_active) VALUES (:username, :password_hash, :display_name, :role, 1)');
    $updUser = $pdo->prepare('UPDATE users SET password_hash = :password_hash, display_name = :display_name, role = :role, is_active = 1 WHERE id = :id');

    foreach ($userSeed as $u) {
        $selUser->execute([':username' => $u['username']]);
        $existing = $selUser->fetch();

        if ($existing === false) {
            $insUser->execute([
                ':username' => $u['username'],
                ':password_hash' => password_hash($u['password'], PASSWORD_DEFAULT),
                ':display_name' => $u['display_name'],
                ':role' => $u['role'],
            ]);
            $userIds[$u['username']] = (int) $pdo->lastInsertId();
        } else {
            $userId = (int) $existing['id'];
            $needsUpdate = !password_verify($u['password'], (string) $existing['password_hash'])
                || (string) $existing['display_name'] !== $u['display_name']
                || (string) $existing['role'] !== $u['role']
                || (int) $existing['is_active'] !== 1;

            if ($needsUpdate) {
                $updUser->execute([
                    ':password_hash' => password_hash($u['password'], PASSWORD_DEFAULT),
                    ':display_name' => $u['display_name'],
                    ':role' => $u['role'],
                    ':id' => $userId,
                ]);
            }
            $userIds[$u['username']] = $userId;
        }
    }

    // ================================================================
    // 2. ports（2 座港埠）
    // ================================================================
    $portSeed = [
        ['port_code' => 'TWKHH', 'port_name' => '高雄港', 'lat' => 22.616300, 'lng' => 120.266500],
        ['port_code' => 'TWKEL', 'port_name' => '基隆港', 'lat' => 25.134600, 'lng' => 121.741800],
    ];
    $upsertPort = $pdo->prepare(
        'INSERT INTO ports (port_code, port_name, lat, lng)
         VALUES (:port_code, :port_name, :lat, :lng)
         ON DUPLICATE KEY UPDATE
           port_name = VALUES(port_name),
           lat = VALUES(lat),
           lng = VALUES(lng)'
    );
    $portIds = [];
    foreach ($portSeed as $p) {
        $upsertPort->execute([
            ':port_code' => $p['port_code'],
            ':port_name' => $p['port_name'],
            ':lat' => $p['lat'],
            ':lng' => $p['lng'],
        ]);
        $portIds[$p['port_code']] = seed_fetch_id(
            $pdo,
            'SELECT id FROM ports WHERE port_code = :port_code',
            [':port_code' => $p['port_code']]
        );
    }

    // ================================================================
    // 3. berths（16 座：高雄 10、基隆 6；含 1 座 CLOSED）
    // ================================================================
    $khhOperator = '臺灣港務股份有限公司高雄分公司';
    $kelOperator = '臺灣港務股份有限公司基隆分公司';
    $berthSeed = [
        ['port' => 'TWKHH', 'code' => 'KHH-01', 'name' => '高雄港第一貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 320.00, 'width' => 52.00, 'depth' => 14.50, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-02', 'name' => '高雄港第二貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 365.00, 'width' => 55.00, 'depth' => 15.00, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-03', 'name' => '高雄港第三貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 280.00, 'width' => 48.00, 'depth' => 13.00, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-04', 'name' => '高雄港第四貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 240.00, 'width' => 42.00, 'depth' => 11.50, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-05', 'name' => '高雄港第五貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 400.00, 'width' => 60.00, 'depth' => 16.00, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-06', 'name' => '高雄港第六貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 180.00, 'width' => 36.00, 'depth' => 9.50,  'operator' => $khhOperator, 'status' => 'MAINTENANCE'],
        ['port' => 'TWKHH', 'code' => 'KHH-07', 'name' => '高雄港公務碼頭',     'category' => 'NON_OPERATIONAL', 'length' => 150.00, 'width' => 30.00, 'depth' => 8.00,  'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-08', 'name' => '高雄港親水遊憩碼頭', 'category' => 'NON_OPERATIONAL', 'length' => 200.00, 'width' => 38.00, 'depth' => 10.00, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-09', 'name' => '高雄港第九貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 260.00, 'width' => 45.00, 'depth' => 12.00, 'operator' => $khhOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKHH', 'code' => 'KHH-10', 'name' => '高雄港第十貨櫃碼頭', 'category' => 'OPERATIONAL',     'length' => 300.00, 'width' => 50.00, 'depth' => 13.50, 'operator' => $khhOperator, 'status' => 'CLOSED'],
        ['port' => 'TWKEL', 'code' => 'KEL-01', 'name' => '基隆港東一碼頭',     'category' => 'OPERATIONAL',     'length' => 220.00, 'width' => 40.00, 'depth' => 10.50, 'operator' => $kelOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKEL', 'code' => 'KEL-02', 'name' => '基隆港東二碼頭',     'category' => 'OPERATIONAL',     'length' => 260.00, 'width' => 45.00, 'depth' => 12.00, 'operator' => $kelOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKEL', 'code' => 'KEL-03', 'name' => '基隆港西一碼頭',     'category' => 'OPERATIONAL',     'length' => 180.00, 'width' => 35.00, 'depth' => 9.00,  'operator' => $kelOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKEL', 'code' => 'KEL-04', 'name' => '基隆港西二碼頭',     'category' => 'NON_OPERATIONAL', 'length' => 140.00, 'width' => 28.00, 'depth' => 7.50,  'operator' => $kelOperator, 'status' => 'ACTIVE'],
        ['port' => 'TWKEL', 'code' => 'KEL-05', 'name' => '基隆港西三碼頭',     'category' => 'NON_OPERATIONAL', 'length' => 120.00, 'width' => 25.00, 'depth' => 6.50,  'operator' => $kelOperator, 'status' => 'MAINTENANCE'],
        ['port' => 'TWKEL', 'code' => 'KEL-06', 'name' => '基隆港東三碼頭',     'category' => 'OPERATIONAL',     'length' => 200.00, 'width' => 38.00, 'depth' => 10.00, 'operator' => $kelOperator, 'status' => 'ACTIVE'],
    ];
    $upsertBerth = $pdo->prepare(
        'INSERT INTO berths (port_id, berth_code, berth_name, category, length_m, width_m, depth_m, operator_unit, status)
         VALUES (:port_id, :berth_code, :berth_name, :category, :length_m, :width_m, :depth_m, :operator_unit, :status)
         ON DUPLICATE KEY UPDATE
           port_id = VALUES(port_id),
           berth_name = VALUES(berth_name),
           category = VALUES(category),
           length_m = VALUES(length_m),
           width_m = VALUES(width_m),
           depth_m = VALUES(depth_m),
           operator_unit = VALUES(operator_unit),
           status = VALUES(status)'
    );
    $berthIds = [];
    foreach ($berthSeed as $b) {
        $upsertBerth->execute([
            ':port_id' => $portIds[$b['port']],
            ':berth_code' => $b['code'],
            ':berth_name' => $b['name'],
            ':category' => $b['category'],
            ':length_m' => $b['length'],
            ':width_m' => $b['width'],
            ':depth_m' => $b['depth'],
            ':operator_unit' => $b['operator'],
            ':status' => $b['status'],
        ]);
        $berthIds[$b['code']] = seed_fetch_id(
            $pdo,
            'SELECT id FROM berths WHERE port_id = :port_id AND berth_code = :berth_code',
            [':port_id' => $portIds[$b['port']], ':berth_code' => $b['code']]
        );
    }

    // ================================================================
    // 4. vessels（20 艘：10 艘完整、10 艘模擬公開預報缺欄位）
    // ================================================================
    $completeVessels = [
        ['imo_no' => '9811001', 'call_sign' => 'B-1001', 'vessel_name' => '長榮榮耀',   'vessel_type' => '貨櫃船', 'flag_country' => '巴拿馬',       'length_m' => 400.00, 'draft_m' => 15.80, 'gross_tonnage' => 219000, 'agent_name' => '長榮海運股份有限公司'],
        ['imo_no' => '9811002', 'call_sign' => 'B-1002', 'vessel_name' => '超能輪',     'vessel_type' => '貨櫃船', 'flag_country' => '賴比瑞亞',     'length_m' => 420.00, 'draft_m' => 16.00, 'gross_tonnage' => 225000, 'agent_name' => '超能航運股份有限公司'],
        ['imo_no' => '9811003', 'call_sign' => 'B-1003', 'vessel_name' => '深海號',     'vessel_type' => '油輪',   'flag_country' => '馬紹爾群島',   'length_m' => 240.00, 'draft_m' => 17.50, 'gross_tonnage' => 62000,  'agent_name' => '深海能源運輸股份有限公司'],
        ['imo_no' => '9811004', 'call_sign' => 'B-1004', 'vessel_name' => '海鯨輪',     'vessel_type' => '貨櫃船', 'flag_country' => '中華民國',     'length_m' => 300.00, 'draft_m' => 13.50, 'gross_tonnage' => 75000,  'agent_name' => '海鯨海運股份有限公司'],
        ['imo_no' => '9811005', 'call_sign' => 'B-1005', 'vessel_name' => '晨星輪',     'vessel_type' => '散裝船', 'flag_country' => '香港',         'length_m' => 285.00, 'draft_m' => 12.80, 'gross_tonnage' => 82000,  'agent_name' => '晨星航運有限公司'],
        ['imo_no' => '9811006', 'call_sign' => 'B-1006', 'vessel_name' => '遠洋先鋒',   'vessel_type' => '散裝船', 'flag_country' => '巴拿馬',       'length_m' => 290.00, 'draft_m' => 13.20, 'gross_tonnage' => 89000,  'agent_name' => '先鋒海運股份有限公司'],
        ['imo_no' => '9811007', 'call_sign' => 'B-1007', 'vessel_name' => '港都之星',   'vessel_type' => '客輪',   'flag_country' => '中華民國',     'length_m' => 210.00, 'draft_m' => 8.50,  'gross_tonnage' => 28000,  'agent_name' => '港都郵輪股份有限公司'],
        ['imo_no' => '9811008', 'call_sign' => 'B-1008', 'vessel_name' => '東亞快航',   'vessel_type' => '貨櫃船', 'flag_country' => '新加坡',       'length_m' => 335.00, 'draft_m' => 14.20, 'gross_tonnage' => 110000, 'agent_name' => '東亞快航有限公司'],
        ['imo_no' => '9811009', 'call_sign' => 'B-1009', 'vessel_name' => '藍海勇士',   'vessel_type' => '油輪',   'flag_country' => '賴比瑞亞',     'length_m' => 250.00, 'draft_m' => 14.80, 'gross_tonnage' => 65000,  'agent_name' => '藍海油運股份有限公司'],
        ['imo_no' => '9811010', 'call_sign' => 'B-1010', 'vessel_name' => '福爾摩沙輪', 'vessel_type' => '雜貨船', 'flag_country' => '中華民國',     'length_m' => 165.00, 'draft_m' => 9.20,  'gross_tonnage' => 12000,  'agent_name' => '福爾摩沙航運股份有限公司'],
    ];
    $upsertVessel = $pdo->prepare(
        'INSERT INTO vessels (imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage, agent_name)
         VALUES (:imo_no, :call_sign, :vessel_name, :vessel_type, :flag_country, :length_m, :draft_m, :gross_tonnage, :agent_name)
         ON DUPLICATE KEY UPDATE
           call_sign = VALUES(call_sign),
           vessel_name = VALUES(vessel_name),
           vessel_type = VALUES(vessel_type),
           flag_country = VALUES(flag_country),
           length_m = VALUES(length_m),
           draft_m = VALUES(draft_m),
           gross_tonnage = VALUES(gross_tonnage),
           agent_name = VALUES(agent_name)'
    );
    $vesselIds = [];
    foreach ($completeVessels as $v) {
        $upsertVessel->execute([
            ':imo_no' => $v['imo_no'],
            ':call_sign' => $v['call_sign'],
            ':vessel_name' => $v['vessel_name'],
            ':vessel_type' => $v['vessel_type'],
            ':flag_country' => $v['flag_country'],
            ':length_m' => $v['length_m'],
            ':draft_m' => $v['draft_m'],
            ':gross_tonnage' => $v['gross_tonnage'],
            ':agent_name' => $v['agent_name'],
        ]);
        $vesselIds[$v['vessel_name']] = seed_fetch_id(
            $pdo,
            'SELECT id FROM vessels WHERE imo_no = :imo_no',
            [':imo_no' => $v['imo_no']]
        );
    }

    $incompleteVessels = [
        ['name' => '晨光號',     'call_sign' => 'PUB-001', 'type' => '貨櫃船'],
        ['name' => '海風號',     'call_sign' => 'PUB-002', 'type' => '散裝船'],
        ['name' => '漁光號',     'call_sign' => 'PUB-003', 'type' => '漁業船'],
        ['name' => '安平號',     'call_sign' => 'PUB-004', 'type' => '客輪'],
        ['name' => '旗津號',     'call_sign' => 'PUB-005', 'type' => '雜貨船'],
        ['name' => '西子灣號',   'call_sign' => null,      'type' => null],
        ['name' => '基隆嶼號',   'call_sign' => null,      'type' => null],
        ['name' => '八斗子號',   'call_sign' => null,      'type' => null],
        ['name' => '淡水號',     'call_sign' => null,      'type' => null],
        ['name' => '蘭陽號',     'call_sign' => null,      'type' => null],
    ];
    // NULL imo_no 船舶以 vessel_name + call_sign 判斷是否已存在
    $selIncomplete = $pdo->prepare(
        'SELECT id, vessel_type FROM vessels
          WHERE imo_no IS NULL AND vessel_name = :vessel_name AND call_sign <=> :call_sign
          LIMIT 1'
    );
    $insIncomplete = $pdo->prepare(
        'INSERT INTO vessels (imo_no, call_sign, vessel_name, vessel_type, flag_country, length_m, draft_m, gross_tonnage, agent_name)
         VALUES (NULL, :call_sign, :vessel_name, :vessel_type, NULL, NULL, NULL, NULL, NULL)'
    );
    $updIncomplete = $pdo->prepare('UPDATE vessels SET vessel_type = :vessel_type WHERE id = :id');

    foreach ($incompleteVessels as $v) {
        $selIncomplete->execute([
            ':vessel_name' => $v['name'],
            ':call_sign' => $v['call_sign'],
        ]);
        $existing = $selIncomplete->fetch();

        if ($existing === false) {
            $insIncomplete->execute([
                ':call_sign' => $v['call_sign'],
                ':vessel_name' => $v['name'],
                ':vessel_type' => $v['type'],
            ]);
            $vesselIds[$v['name']] = (int) $pdo->lastInsertId();
        } else {
            $vid = (int) $existing['id'];
            $oldType = $existing['vessel_type'];
            if (($oldType === null && $v['type'] !== null) || ($oldType !== null && (string) $oldType !== (string) $v['type'])) {
                $updIncomplete->execute([':vessel_type' => $v['type'], ':id' => $vid]);
            }
            $vesselIds[$v['name']] = $vid;
        }
    }

    // ================================================================
    // 5. shipping_zones（3 個高雄外海示範 GeoJSON Polygon）
    // ================================================================
    $zoneSeed = [
        [
            'code' => 'KHH-TSS-01',
            'name' => '高雄港外海示範分道通航區',
            'type' => 'TSS',
            'polygon' => [
                [[120.120, 22.560], [120.190, 22.560], [120.190, 22.610], [120.120, 22.610], [120.120, 22.560]],
            ],
        ],
        [
            'code' => 'KHH-ANCH-01',
            'name' => '高雄港外海示範錨泊區',
            'type' => 'ANCHORAGE',
            'polygon' => [
                [[120.060, 22.520], [120.115, 22.520], [120.115, 22.585], [120.060, 22.585], [120.060, 22.520]],
            ],
        ],
        [
            'code' => 'KHH-REST-01',
            'name' => '高雄港外海示範限制區',
            'type' => 'RESTRICTED',
            'polygon' => [
                [[120.200, 22.580], [120.250, 22.580], [120.250, 22.620], [120.200, 22.620], [120.200, 22.580]],
            ],
        ],
    ];
    $upsertZone = $pdo->prepare(
        'INSERT INTO shipping_zones (port_id, zone_code, zone_name, zone_type, geojson, description)
         VALUES (:port_id, :zone_code, :zone_name, :zone_type, :geojson, :description)
         ON DUPLICATE KEY UPDATE
           port_id = VALUES(port_id),
           zone_name = VALUES(zone_name),
           zone_type = VALUES(zone_type),
           geojson = VALUES(geojson),
           description = VALUES(description)'
    );
    foreach ($zoneSeed as $z) {
        $geojson = json_encode(
            ['type' => 'Polygon', 'coordinates' => $z['polygon']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        $upsertZone->execute([
            ':port_id' => $portIds['TWKHH'],
            ':zone_code' => $z['code'],
            ':zone_name' => $z['name'],
            ':zone_type' => $z['type'],
            ':geojson' => $geojson,
            ':description' => '示範範圍，待官方座標覆蓋',
        ]);
    }

    // ================================================================
    // 6. vessel_movements（40 筆：高雄 25、基隆 15）
    //    涵蓋 ON_TIME / SLIGHT_DELAY / MAJOR_DELAY / PENDING
    // ================================================================
    $movePattern = [
        ['delay' => null, 'status' => 'FORECAST'],
        ['delay' => 10,   'status' => 'COMPLETED'],
        ['delay' => 0,    'status' => 'COMPLETED'],
        ['delay' => -15,  'status' => 'COMPLETED'],
        ['delay' => 28,   'status' => 'COMPLETED'],
        ['delay' => 45,   'status' => 'COMPLETED'],
        ['delay' => 75,   'status' => 'COMPLETED'],
        ['delay' => 110,  'status' => 'COMPLETED'],
        ['delay' => 180,  'status' => 'COMPLETED'],
        ['delay' => 300,  'status' => 'COMPLETED'],
        ['delay' => 22,   'status' => 'COMPLETED'],
        ['delay' => null, 'status' => 'FORECAST'],
        ['delay' => 95,   'status' => 'COMPLETED'],
        ['delay' => 140,  'status' => 'COMPLETED'],
        ['delay' => 5,    'status' => 'COMPLETED'],
    ];
    $moveTypes = ['ARRIVAL', 'DEPARTURE', 'SHIFT'];
    $neighborPorts = ['上海', '香港', '釜山', '東京', '新加坡', '廈門', '馬尼拉', '雪梨', '寧波', '深圳', '神戶', '胡志明市'];
    $khhVessels = [
        '長榮榮耀', '超能輪', '深海號', '海鯨輪', '晨星輪', '遠洋先鋒', '港都之星', '東亞快航', '藍海勇士', '福爾摩沙輪',
        '晨光號', '海風號', '漁光號', '安平號', '旗津號', '西子灣號', '基隆嶼號', '八斗子號', '淡水號', '蘭陽號',
    ];
    $khhBerths = ['KHH-01', 'KHH-02', 'KHH-03', 'KHH-04', 'KHH-05', 'KHH-06', 'KHH-07', 'KHH-08', 'KHH-09'];
    $kelVessels = [
        '海鯨輪', '晨星輪', '港都之星', '東亞快航', '藍海勇士', '福爾摩沙輪', '晨光號', '海風號', '漁光號', '安平號',
        '旗津號', '西子灣號', '基隆嶼號', '八斗子號', '淡水號', '蘭陽號',
    ];
    $kelBerths = ['KEL-01', 'KEL-02', 'KEL-03', 'KEL-04', 'KEL-05', 'KEL-06'];

    $upsertMovement = $pdo->prepare(
        'INSERT INTO vessel_movements
           (movement_key, port_id, vessel_id, berth_id, move_type, prev_next_port, scheduled_time, actual_time, delay_minutes, status, data_source, synced_at)
         VALUES
           (:movement_key, :port_id, :vessel_id, :berth_id, :move_type, :prev_next_port, :scheduled_time, :actual_time, :delay_minutes, :status, :data_source, :synced_at)
         ON DUPLICATE KEY UPDATE
           port_id = VALUES(port_id),
           vessel_id = VALUES(vessel_id),
           berth_id = VALUES(berth_id),
           move_type = VALUES(move_type),
           prev_next_port = VALUES(prev_next_port),
           scheduled_time = VALUES(scheduled_time),
           actual_time = VALUES(actual_time),
           delay_minutes = VALUES(delay_minutes),
           status = VALUES(status),
           data_source = VALUES(data_source),
           synced_at = VALUES(synced_at)'
    );

    $movementPlans = [
        ['port' => 'TWKHH', 'prefix' => 'DEMO-MOV-KHH', 'count' => 25, 'vessels' => $khhVessels, 'berths' => $khhBerths],
        ['port' => 'TWKEL', 'prefix' => 'DEMO-MOV-KEL', 'count' => 15, 'vessels' => $kelVessels, 'berths' => $kelBerths],
    ];
    foreach ($movementPlans as $plan) {
        for ($i = 0; $i < $plan['count']; $i++) {
            $pattern = $movePattern[$i % count($movePattern)];
            $delay = $pattern['delay'];
            $vesselName = $plan['vessels'][$i % count($plan['vessels'])];
            $berthCode = ($i % 7 === 6) ? null : $plan['berths'][$i % count($plan['berths'])];

            if ($delay === null) {
                $scheduled = $now
                    ->modify('+' . (($i % 12) + 1) . ' hours')
                    ->modify('+' . (($i % 4) * 15) . ' minutes');
                $actual = null;
                $delayMinutes = null;
                $status = 'FORECAST';
            } else {
                $scheduled = $now->modify('-' . (($i + 1) * 3) . ' hours');
                $actual = $scheduled->modify(($delay >= 0 ? '+' : '-') . abs($delay) . ' minutes');
                $delayMinutes = $delay;
                $status = 'COMPLETED';
            }

            $movementKey = sprintf('%s-%03d', $plan['prefix'], $i + 1);
            $upsertMovement->execute([
                ':movement_key' => $movementKey,
                ':port_id' => $portIds[$plan['port']],
                ':vessel_id' => $vesselIds[$vesselName],
                ':berth_id' => $berthCode !== null ? $berthIds[$berthCode] : null,
                ':move_type' => $moveTypes[$i % count($moveTypes)],
                ':prev_next_port' => $neighborPorts[$i % count($neighborPorts)],
                ':scheduled_time' => $dt($scheduled),
                ':actual_time' => $actual !== null ? $dt($actual) : null,
                ':delay_minutes' => $delayMinutes,
                ':status' => $status,
                ':data_source' => 'DEMO_SEED',
                ':synced_at' => $dt($now),
            ]);
        }
    }

    // ================================================================
    // 7. port_monthly_stats（最近連續 12 個月 x 2 港 = 24 筆）
    // ================================================================
    $monthAnchor = $now->modify('first day of this month')->setTime(0, 0);
    $monthWindow = [];
    for ($back = 11; $back >= 0; $back--) {
        $m = $monthAnchor->modify('-' . $back . ' months');
        $monthWindow[] = [(int) $m->format('Y'), (int) $m->format('n')];
    }

    $upsertStats = $pdo->prepare(
        'INSERT INTO port_monthly_stats
           (port_id, stat_year, stat_month, vessel_calls, gross_tonnage_total, container_teu, cargo_throughput_mt, gate_vehicles, cruise_passengers, data_source)
         VALUES
           (:port_id, :stat_year, :stat_month, :vessel_calls, :gross_tonnage_total, :container_teu, :cargo_throughput_mt, :gate_vehicles, :cruise_passengers, :data_source)
         ON DUPLICATE KEY UPDATE
           vessel_calls = VALUES(vessel_calls),
           gross_tonnage_total = VALUES(gross_tonnage_total),
           container_teu = VALUES(container_teu),
           cargo_throughput_mt = VALUES(cargo_throughput_mt),
           gate_vehicles = VALUES(gate_vehicles),
           cruise_passengers = VALUES(cruise_passengers),
           data_source = VALUES(data_source)'
    );

    $allowedStats = [];
    foreach ($monthWindow as $idx => [$year, $month]) {
        $allowedStats[$year . '-' . sprintf('%02d', $month)] = true;

        // 高雄港
        $upsertStats->execute([
            ':port_id' => $portIds['TWKHH'],
            ':stat_year' => $year,
            ':stat_month' => $month,
            ':vessel_calls' => 980 + $idx * 18 + ($idx % 3) * 7,
            ':gross_tonnage_total' => 52000000 + $idx * 420000,
            ':container_teu' => 148000 + $idx * 2650 + ($idx % 2) * 850,
            ':cargo_throughput_mt' => 7650000 + $idx * 88000,
            ':gate_vehicles' => 42000 + $idx * 350,
            ':cruise_passengers' => 8000 + $idx * 250,
            ':data_source' => 'DEMO_SEED',
        ]);

        // 基隆港
        $upsertStats->execute([
            ':port_id' => $portIds['TWKEL'],
            ':stat_year' => $year,
            ':stat_month' => $month,
            ':vessel_calls' => 520 + $idx * 9,
            ':gross_tonnage_total' => 21000000 + $idx * 160000,
            ':container_teu' => 48500 + $idx * 780 + ($idx % 3) * 310,
            ':cargo_throughput_mt' => 2400000 + $idx * 26000,
            ':gate_vehicles' => 16000 + $idx * 120,
            ':cruise_passengers' => 4500 + $idx * 180,
            ':data_source' => 'DEMO_SEED',
        ]);
    }

    // 清除不在目前 12 個月視窗內的舊 DEMO_SEED 月報（跨月重跑仍保持 24 筆）
    $statRows = $pdo->query("SELECT id, stat_year, stat_month FROM port_monthly_stats WHERE data_source = 'DEMO_SEED'")->fetchAll();
    $delStat = $pdo->prepare('DELETE FROM port_monthly_stats WHERE id = :id');
    foreach ($statRows as $row) {
        $ym = (int) $row['stat_year'] . '-' . sprintf('%02d', (int) $row['stat_month']);
        if (!isset($allowedStats[$ym])) {
            $delStat->execute([':id' => (int) $row['id']]);
        }
    }

    // ================================================================
    // 8. weather_forecasts（未來 48 小時 x 2 港 = 96 筆；含浪高 > 2.5m 時段）
    // ================================================================
    $hourStart = $now->setTime((int) $now->format('G'), 0, 0)->modify('+1 hour');
    $forecastTimestamps = [];
    for ($i = 0; $i < 48; $i++) {
        $forecastTimestamps[] = $hourStart->modify('+' . $i . ' hours')->format('Y-m-d H:i:s');
    }

    $waveSpikes = [
        'TWKHH' => [6 => 3.10, 7 => 3.40, 8 => 2.90, 9 => 2.70, 28 => 3.20, 29 => 3.60, 30 => 2.80, 40 => 2.60],
        'TWKEL' => [7 => 2.80, 8 => 3.10, 20 => 3.30, 21 => 2.75, 29 => 2.95, 30 => 3.40, 31 => 2.65],
    ];
    $wavePhase = ['TWKHH' => 0.0, 'TWKEL' => 1.4];

    $upsertWeather = $pdo->prepare(
        'INSERT INTO weather_forecasts
           (port_id, forecast_time, wave_height_m, wave_direction_deg, wave_period_s, sea_surface_temp_c, data_source, fetched_at)
         VALUES
           (:port_id, :forecast_time, :wave_height_m, :wave_direction_deg, :wave_period_s, :sea_surface_temp_c, :data_source, :fetched_at)
         ON DUPLICATE KEY UPDATE
           wave_height_m = VALUES(wave_height_m),
           wave_direction_deg = VALUES(wave_direction_deg),
           wave_period_s = VALUES(wave_period_s),
           sea_surface_temp_c = VALUES(sea_surface_temp_c),
           data_source = VALUES(data_source),
           fetched_at = VALUES(fetched_at)'
    );

    $allowedWeather = [];
    foreach ($forecastTimestamps as $ts) {
        $allowedWeather[$ts] = true;
    }

    foreach (['TWKHH', 'TWKEL'] as $portCode) {
        $phase = $wavePhase[$portCode];
        $spikes = $waveSpikes[$portCode];

        for ($i = 0; $i < 48; $i++) {
            if (isset($spikes[$i])) {
                $waveHeight = $spikes[$i];
            } else {
                $waveHeight = round(1.10 + 0.65 * sin(($i + 2) * 0.55 + $phase) + (($i % 5) * 0.08), 2);
            }

            $upsertWeather->execute([
                ':port_id' => $portIds[$portCode],
                ':forecast_time' => $forecastTimestamps[$i],
                ':wave_height_m' => $waveHeight,
                ':wave_direction_deg' => round(fmod($i * 7.5 + $phase * 25.0, 360.0), 2),
                ':wave_period_s' => round(5.5 + 2.2 * sin($i * 0.35 + $phase) + ($i % 3) * 0.4, 2),
                ':sea_surface_temp_c' => round(24.5 + 2.0 * sin($i * 0.15 + $phase), 1),
                ':data_source' => 'DEMO_SEED',
                ':fetched_at' => $dt($now),
            ]);
        }
    }

    // 清除不在目前 48 小時視窗內的舊 DEMO_SEED 預報（跨小時重跑仍保持 96 筆）
    $wfRows = $pdo->query("SELECT id, forecast_time FROM weather_forecasts WHERE data_source = 'DEMO_SEED'")->fetchAll();
    $delWf = $pdo->prepare('DELETE FROM weather_forecasts WHERE id = :id');
    foreach ($wfRows as $row) {
        if (!isset($allowedWeather[(string) $row['forecast_time']])) {
            $delWf->execute([':id' => (int) $row['id']]);
        }
    }

    // ================================================================
    // 9. alert_rules（2 條啟用規則）
    //    以「先查詢、值有變才更新」避免重複執行時觸發 trg_alert_rules_au
    // ================================================================
    $ruleSeed = [
        ['code' => 'WAVE-OPERATIONAL',     'category' => 'OPERATIONAL',     'max_wave' => 2.50, 'draft_margin' => 0.50, 'length_ratio' => 1.00, 'active' => 1],
        ['code' => 'WAVE-NON-OPERATIONAL', 'category' => 'NON_OPERATIONAL', 'max_wave' => 1.80, 'draft_margin' => 0.50, 'length_ratio' => 1.00, 'active' => 1],
    ];
    $selRule = $pdo->prepare(
        'SELECT id, berth_category, max_wave_height_m, draft_safety_margin_m, length_ratio_limit, is_active
           FROM alert_rules
          WHERE rule_code = :rule_code
          LIMIT 1'
    );
    $insRule = $pdo->prepare(
        'INSERT INTO alert_rules (rule_code, berth_category, max_wave_height_m, draft_safety_margin_m, length_ratio_limit, is_active)
         VALUES (:rule_code, :berth_category, :max_wave_height_m, :draft_safety_margin_m, :length_ratio_limit, :is_active)'
    );
    $updRule = $pdo->prepare(
        'UPDATE alert_rules
            SET berth_category = :berth_category,
                max_wave_height_m = :max_wave_height_m,
                draft_safety_margin_m = :draft_safety_margin_m,
                length_ratio_limit = :length_ratio_limit,
                is_active = :is_active
          WHERE id = :id'
    );

    foreach ($ruleSeed as $r) {
        $selRule->execute([':rule_code' => $r['code']]);
        $existing = $selRule->fetch();

        if ($existing === false) {
            $insRule->execute([
                ':rule_code' => $r['code'],
                ':berth_category' => $r['category'],
                ':max_wave_height_m' => $r['max_wave'],
                ':draft_safety_margin_m' => $r['draft_margin'],
                ':length_ratio_limit' => $r['length_ratio'],
                ':is_active' => $r['active'],
            ]);
        } else {
            $changed = (string) $existing['berth_category'] !== $r['category']
                || abs((float) $existing['max_wave_height_m'] - $r['max_wave']) > 0.0001
                || abs((float) $existing['draft_safety_margin_m'] - $r['draft_margin']) > 0.0001
                || abs((float) $existing['length_ratio_limit'] - $r['length_ratio']) > 0.0001
                || (int) $existing['is_active'] !== $r['active'];

            if ($changed) {
                $updRule->execute([
                    ':berth_category' => $r['category'],
                    ':max_wave_height_m' => $r['max_wave'],
                    ':draft_safety_margin_m' => $r['draft_margin'],
                    ':length_ratio_limit' => $r['length_ratio'],
                    ':is_active' => $r['active'],
                    ':id' => (int) $existing['id'],
                ]);
            }
        }
    }

    // ================================================================
    // 10. berth_allocations（6 筆；已存在則略過，不再觸發 audit trigger）
    // ================================================================
    $allocSeed = [
        [
            'berth' => 'KHH-01', 'vessel' => '長榮榮耀', 'type' => 'BERTHING', 'status' => 'APPROVED', 'by' => 'admin',
            'start' => $now->modify('-2 hours'), 'end' => $now->modify('+3 hours'),
            'purpose' => '示範：貨櫃輪靠泊作業（已核准）',
        ],
        [
            'berth' => 'KHH-01', 'vessel' => '超能輪', 'type' => 'BERTHING', 'status' => 'PENDING', 'by' => 'operator',
            'start' => $now->modify('+1 hour'), 'end' => $now->modify('+5 hours'),
            'purpose' => '示範：超長船舶靠泊申請（待審）',
        ],
        [
            'berth' => 'KHH-02', 'vessel' => '晨星輪', 'type' => 'BERTHING', 'status' => 'APPROVED', 'by' => 'admin',
            'start' => $now->modify('+4 hours'), 'end' => $now->modify('+10 hours'),
            'purpose' => '示範：散裝輪靠泊作業（已核准）',
        ],
        [
            'berth' => 'KHH-02', 'vessel' => '深海號', 'type' => 'BERTHING', 'status' => 'PENDING', 'by' => 'operator',
            'start' => $now->modify('+6 hours'), 'end' => $now->modify('+9 hours'),
            'purpose' => '示範：深吃水船舶靠泊申請（待審）',
        ],
        [
            'berth' => 'KEL-01', 'vessel' => '東亞快航', 'type' => 'BERTHING', 'status' => 'APPROVED', 'by' => 'admin',
            'start' => $now->modify('+2 hours'), 'end' => $now->modify('+8 hours'),
            'purpose' => '示範：基隆貨櫃輪靠泊作業（已核准）',
        ],
        [
            'berth' => 'KEL-02', 'vessel' => null, 'type' => 'MAINTENANCE', 'status' => 'PENDING', 'by' => 'operator',
            'start' => $now->modify('+12 hours'), 'end' => $now->modify('+16 hours'),
            'purpose' => '示範：碼頭維護作業申請（待審）',
        ],
    ];
    // 固定條件：泊位 + 類型 + 用途標記（不隨執行時間變動）
    $selAlloc = $pdo->prepare(
        'SELECT id FROM berth_allocations
          WHERE berth_id = :berth_id AND allocation_type = :allocation_type AND purpose = :purpose
          LIMIT 1'
    );
    $insAlloc = $pdo->prepare(
        'INSERT INTO berth_allocations
           (berth_id, vessel_id, allocation_type, start_time, end_time, purpose, status, conflict_note, wave_warning, created_by)
         VALUES
           (:berth_id, :vessel_id, :allocation_type, :start_time, :end_time, :purpose, :status, NULL, 0, :created_by)'
    );

    foreach ($allocSeed as $a) {
        $selAlloc->execute([
            ':berth_id' => $berthIds[$a['berth']],
            ':allocation_type' => $a['type'],
            ':purpose' => $a['purpose'],
        ]);
        if ($selAlloc->fetchColumn() !== false) {
            continue;
        }

        $insAlloc->execute([
            ':berth_id' => $berthIds[$a['berth']],
            ':vessel_id' => $a['vessel'] !== null ? $vesselIds[$a['vessel']] : null,
            ':allocation_type' => $a['type'],
            ':start_time' => $dt($a['start']),
            ':end_time' => $dt($a['end']),
            ':purpose' => $a['purpose'],
            ':status' => $a['status'],
            ':created_by' => $userIds[$a['by']],
        ]);
    }

    // ================================================================
    // 11. incidents（5 筆；以 port_id + title 固定條件避免重複）
    // ================================================================
    $incidentSeed = [
        [
            'port' => 'TWKHH', 'berth' => 'KHH-03', 'vessel' => '海鯨輪', 'severity' => 'HIGH',
            'title' => '示範：碼頭繫纜設備異常',
            'description' => '自動化繫纜機出現間歇性訊號異常，已通知維護人員檢查。',
            'status' => 'OPEN', 'by' => 'operator', 'resolution' => null,
            'created' => $now->modify('-1 day'), 'resolved' => null,
        ],
        [
            'port' => 'TWKEL', 'berth' => null, 'vessel' => null, 'severity' => 'MEDIUM',
            'title' => '示範：港區路面積水',
            'description' => '連日降雨造成港區部分路面積水，已派員巡查排水孔。',
            'status' => 'OPEN', 'by' => 'operator', 'resolution' => null,
            'created' => $now->modify('-5 hours'), 'resolved' => null,
        ],
        [
            'port' => 'TWKHH', 'berth' => 'KHH-04', 'vessel' => '深海號', 'severity' => 'CRITICAL',
            'title' => '示範：船舶主機故障請求協助',
            'description' => '船舶進港前通報主機冷卻系統異常，港務單位協調拖船待命。',
            'status' => 'IN_PROGRESS', 'by' => 'admin', 'resolution' => null,
            'created' => $now->modify('-8 hours'), 'resolved' => null,
        ],
        [
            'port' => 'TWKEL', 'berth' => 'KEL-03', 'vessel' => null, 'severity' => 'LOW',
            'title' => '示範：碼頭照明燈具閃爍',
            'description' => '夜間巡檢發現第三碼頭照明燈具閃爍，已安排更換。',
            'status' => 'IN_PROGRESS', 'by' => 'operator', 'resolution' => null,
            'created' => $now->modify('-2 days'), 'resolved' => null,
        ],
        [
            'port' => 'TWKHH', 'berth' => 'KHH-01', 'vessel' => '超能輪', 'severity' => 'MEDIUM',
            'title' => '示範：貨櫃吊具警報已排除',
            'description' => '橋式起重機吊具感測器觸發警報，重新校正後恢復正常。',
            'status' => 'RESOLVED', 'by' => 'admin',
            'resolution' => '已更換感測器並完成測試，設備恢復正常運作。',
            'created' => $now->modify('-3 days'), 'resolved' => $now->modify('-2 days'),
        ],
    ];
    $selIncident = $pdo->prepare('SELECT id FROM incidents WHERE port_id = :port_id AND title = :title LIMIT 1');
    $insIncident = $pdo->prepare(
        'INSERT INTO incidents
           (port_id, berth_id, vessel_id, severity, title, description, status, reported_by, resolution_note, created_at, resolved_at)
         VALUES
           (:port_id, :berth_id, :vessel_id, :severity, :title, :description, :status, :reported_by, :resolution_note, :created_at, :resolved_at)'
    );

    foreach ($incidentSeed as $inc) {
        $selIncident->execute([
            ':port_id' => $portIds[$inc['port']],
            ':title' => $inc['title'],
        ]);
        if ($selIncident->fetchColumn() !== false) {
            continue;
        }

        $insIncident->execute([
            ':port_id' => $portIds[$inc['port']],
            ':berth_id' => $inc['berth'] !== null ? $berthIds[$inc['berth']] : null,
            ':vessel_id' => $inc['vessel'] !== null ? $vesselIds[$inc['vessel']] : null,
            ':severity' => $inc['severity'],
            ':title' => $inc['title'],
            ':description' => $inc['description'],
            ':status' => $inc['status'],
            ':reported_by' => $userIds[$inc['by']],
            ':resolution_note' => $inc['resolution'],
            ':created_at' => $dt($inc['created']),
            ':resolved_at' => $inc['resolved'] !== null ? $dt($inc['resolved']) : null,
        ]);
    }

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, '[seed_demo] 失敗：' . $e->getMessage() . PHP_EOL);
    exit(1);
}

// ====================================================================
// 完成後輸出各表筆數
// ====================================================================
$summaryTables = [
    'users', 'ports', 'berths', 'vessels', 'shipping_zones', 'vessel_movements',
    'weather_forecasts', 'alert_rules', 'berth_allocations', 'incidents',
    'port_monthly_stats', 'audit_logs', 'sync_logs',
];

echo '[seed_demo] 完成（基準時間 Asia/Taipei：' . $dt($now) . '）' . PHP_EOL;
echo str_repeat('-', 36) . PHP_EOL;
printf("%-24s %10s\n", '資料表', '筆數');
echo str_repeat('-', 36) . PHP_EOL;
foreach ($summaryTables as $table) {
    $count = (int) $pdo->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    printf("%-24s %10d\n", $table, $count);
}
echo str_repeat('-', 36) . PHP_EOL;
