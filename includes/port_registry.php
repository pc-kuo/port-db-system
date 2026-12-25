<?php
declare(strict_types=1);

/**
 * 共用港口登錄模組（階段 8B）。
 *
 * 所有查詢皆使用 PDO Prepared Statements；供 8C 同步腳本、API 與後台共用。
 * 本檔不直接輸出 HTML，遭 HTTP 直接存取時由 includes/.htaccess 阻擋。
 */

/**
 * 取得全部港口，依 sort_order、port_code 排序。
 *
 * @return array<int, array<string, mixed>>
 */
function get_all_ports(PDO $pdo, bool $onlyWithMonthlyStats = false): array
{
    $sql = $onlyWithMonthlyStats
        ? 'SELECT * FROM `ports` WHERE `has_monthly_stats` = 1 ORDER BY `sort_order` ASC, `port_code` ASC'
        : 'SELECT * FROM `ports` ORDER BY `sort_order` ASC, `port_code` ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * 以系統港口代碼取得單一港口。
 *
 * @return array<string, mixed>|null
 */
function get_port_by_code(PDO $pdo, string $portCode): ?array
{
    $portCode = strtoupper(trim($portCode));
    if ($portCode === '') {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM `ports` WHERE `port_code` = :port_code LIMIT 1');
    $stmt->bindValue(':port_code', $portCode, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * 取得全部合法港口代碼（不含 ALL）。
 *
 * @return array<int, string>
 */
function get_valid_port_codes(PDO $pdo): array
{
    $stmt = $pdo->prepare('SELECT `port_code` FROM `ports` ORDER BY `sort_order` ASC, `port_code` ASC');
    $stmt->execute();
    $codes = $stmt->fetchAll(PDO::FETCH_COLUMN);

    return array_map(static fn ($code): string => (string) $code, $codes);
}

/**
 * 檢查港口代碼是否有效；可選擇是否允許 ALL。
 */
function is_valid_port_code(PDO $pdo, string $portCode, bool $allowAll = true): bool
{
    $portCode = strtoupper(trim($portCode));
    if ($portCode === '') {
        return false;
    }
    if ($allowAll && $portCode === 'ALL') {
        return true;
    }

    return in_array($portCode, get_valid_port_codes($pdo), true);
}

/**
 * 以 tpnet 內部代碼取得港口。
 *
 * @return array<string, mixed>|null
 */
function get_port_by_tpnet_code(PDO $pdo, string $tpnetCode): ?array
{
    $tpnetCode = strtoupper(trim($tpnetCode));
    if ($tpnetCode === '') {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM `ports` WHERE `tpnet_code` = :tpnet_code LIMIT 1');
    $stmt->bindValue(':tpnet_code', $tpnetCode, PDO::PARAM_STR);
    $stmt->execute();
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * 取得 CWA 代表測站；$portCode 為 null 時回傳全部港口。
 *
 * @return array<int, array<string, mixed>>
 */
function get_port_cwa_stations(PDO $pdo, ?string $portCode = null): array
{
    $filterPortCode = null;
    if ($portCode !== null) {
        $filterPortCode = strtoupper(trim($portCode));
        if ($filterPortCode === '') {
            return [];
        }
    }

    $sql = 'SELECT s.`id`, p.`port_code`, p.`port_name`, s.`port_id`, s.`obs_type`,
                   s.`station_id`, s.`station_name`, s.`distance_km`, s.`is_primary`,
                   s.`data_source`, s.`notes`, s.`updated_at`
              FROM `port_cwa_stations` s
              JOIN `ports` p ON p.`id` = s.`port_id`
             WHERE (:filter_port_code IS NULL OR p.`port_code` = :port_code)
             ORDER BY p.`sort_order` ASC, p.`port_code` ASC, s.`obs_type` ASC,
                      s.`is_primary` DESC, s.`station_id` ASC';
    $stmt = $pdo->prepare($sql);
    if ($filterPortCode === null) {
        $stmt->bindValue(':filter_port_code', null, PDO::PARAM_NULL);
        $stmt->bindValue(':port_code', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':filter_port_code', $filterPortCode, PDO::PARAM_STR);
        $stmt->bindValue(':port_code', $filterPortCode, PDO::PARAM_STR);
    }
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * 取得外部開放資料來源登錄；可依港口代碼、來源類別篩選。
 *
 * @return array<int, array<string, mixed>>
 */
function get_port_data_sources(PDO $pdo, ?string $portCode = null, ?string $category = null): array
{
    $filterPortCode = null;
    if ($portCode !== null) {
        $filterPortCode = strtoupper(trim($portCode));
        if ($filterPortCode === '') {
            return [];
        }
    }

    $filterCategory = null;
    if ($category !== null) {
        $filterCategory = strtoupper(trim($category));
        if ($filterCategory === '') {
            return [];
        }
    }

    $sql = 'SELECT s.`id`, p.`port_code`, p.`port_name`, s.`port_id`, s.`source_category`,
                   s.`dataset_code`, s.`source_url`, s.`file_encoding`, s.`availability`,
                   s.`is_enabled`, s.`notes`, s.`updated_at`
              FROM `port_data_sources` s
              JOIN `ports` p ON p.`id` = s.`port_id`
             WHERE (:filter_port_code IS NULL OR p.`port_code` = :port_code)
               AND (:filter_category IS NULL OR s.`source_category` = :category)
             ORDER BY p.`sort_order` ASC, p.`port_code` ASC, s.`source_category` ASC';
    $stmt = $pdo->prepare($sql);

    if ($filterPortCode === null) {
        $stmt->bindValue(':filter_port_code', null, PDO::PARAM_NULL);
        $stmt->bindValue(':port_code', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':filter_port_code', $filterPortCode, PDO::PARAM_STR);
        $stmt->bindValue(':port_code', $filterPortCode, PDO::PARAM_STR);
    }
    if ($filterCategory === null) {
        $stmt->bindValue(':filter_category', null, PDO::PARAM_NULL);
        $stmt->bindValue(':category', null, PDO::PARAM_NULL);
    } else {
        $stmt->bindValue(':filter_category', $filterCategory, PDO::PARAM_STR);
        $stmt->bindValue(':category', $filterCategory, PDO::PARAM_STR);
    }
    $stmt->execute();

    return $stmt->fetchAll();
}

/**
 * 將 99641 原始港口名稱解析為系統港口代碼。
 *
 * 支援「臺／台」異體字、頭尾空白、全形斜線／斜線分隔同義名稱、
 * 以及港口名稱後的「碼頭區」後綴（例如「澎湖港龍門尖山碼頭區」）。
 * 無法辨識或帶有「港外」／結尾「外」者回傳 null，不做模糊猜測。
 *
 * @param array<int, array<string, mixed>> $ports
 */
function resolve_99641_port_code(string $rawPortName, array $ports): ?string
{
    $normalize = static function (string $value): string {
        $value = trim($value);
        $value = preg_replace('/[\x{3000}\s]+/u', '', $value) ?? '';
        $value = str_replace(['臺', '／'], ['台', '/'], $value);

        return $value;
    };

    $name = $normalize($rawPortName);
    if ($name === '') {
        return null;
    }
    // 明確排除港外／結尾為「外」者，避免「高雄港外」被誤判為高雄港。
    if (str_contains($name, '港外') || str_ends_with($name, '外')) {
        return null;
    }

    // 容許以斜線併列同義名稱（例如「臺中港/台中港」），僅在全部解析為同一港口時採用。
    if (str_contains($name, '/')) {
        $parts = array_values(array_filter(
            explode('/', $name),
            static fn (string $part): bool => $part !== ''
        ));
        if ($parts === []) {
            return null;
        }
        $resolved = null;
        foreach ($parts as $part) {
            $code = resolve_99641_port_code($part, $ports);
            if ($code === null) {
                return null;
            }
            if ($resolved === null) {
                $resolved = $code;
            } elseif ($resolved !== $code) {
                return null;
            }
        }

        return $resolved;
    }

    $aliases = [];
    foreach ($ports as $port) {
        if (!is_array($port)) {
            continue;
        }
        $code = trim((string) ($port['port_code'] ?? ''));
        if ($code === '') {
            continue;
        }
        foreach (['port_name', 'monthly_stats_name'] as $field) {
            $value = trim((string) ($port[$field] ?? ''));
            if ($value === '') {
                continue;
            }
            $normalizedValue = $normalize($value);
            if ($normalizedValue === '') {
                continue;
            }
            $aliases[$normalizedValue] = $code;
            $withoutParenthetical = preg_replace('/[（(][^）)]*[）)]$/u', '', $normalizedValue) ?? $normalizedValue;
            if ($withoutParenthetical !== '' && $withoutParenthetical !== $normalizedValue) {
                $aliases[$withoutParenthetical] = $code;
            }
        }
    }

    // 先比對完整名稱；長字串優先，避免短別名搶先匹配。
    uksort($aliases, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    if (isset($aliases[$name])) {
        return $aliases[$name];
    }

    foreach ($aliases as $alias => $code) {
        if ($alias === '' || !str_starts_with($name, $alias)) {
            continue;
        }
        $suffix = mb_substr($name, mb_strlen($alias));
        if ($suffix !== '' && preg_match('/^.+碼頭區$/u', $suffix) === 1) {
            return $code;
        }
    }

    return null;
}
