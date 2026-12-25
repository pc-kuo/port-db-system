<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/db.php';

/**
 * 角色名稱對照（繁體中文）。
 */
function admin_role_label(string $role): string
{
    $labels = [
        'ADMIN' => '系統管理員',
        'OPERATOR' => '港灣營運人員',
        'VIEWER' => '資料檢視者',
    ];
    return $labels[strtoupper($role)] ?? $role;
}

/**
 * 取得 POST 字串並去除前後空白；可設定最大長度（以 UTF-8 字元計）。
 */
function admin_post_string(string $key, int $maxLength = 0): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    if ($maxLength > 0 && mb_strlen($value, 'UTF-8') > $maxLength) {
        $value = mb_substr($value, 0, $maxLength, 'UTF-8');
    }
    return $value;
}

/**
 * 取得 GET 字串並去除前後空白。
 */
function admin_get_string(string $key, int $maxLength = 0): string
{
    $value = $_GET[$key] ?? '';
    if (!is_string($value)) {
        return '';
    }
    $value = trim($value);
    if ($maxLength > 0 && mb_strlen($value, 'UTF-8') > $maxLength) {
        $value = mb_substr($value, 0, $maxLength, 'UTF-8');
    }
    return $value;
}

/**
 * 選填文字欄位：空白一律轉為 NULL。
 */
function admin_nullable_text(string $key, int $maxLength = 0): ?string
{
    $value = admin_post_string($key);
    if ($value === '') {
        return null;
    }
    if ($maxLength > 0 && mb_strlen($value, 'UTF-8') > $maxLength) {
        throw new InvalidArgumentException('欄位長度超過上限（最多 ' . $maxLength . ' 字元）。');
    }
    return $value;
}

/**
 * 解析選填十進位數值；空白回傳 NULL，有值時驗證範圍（含 min/max）。
 */
function admin_nullable_decimal(string $raw, string $label, float $min, float $max): ?string
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!preg_match('/^\d+(?:\.\d+)?$/', $raw)) {
        throw new InvalidArgumentException($label . ' 必須為非負數值。');
    }
    $number = (float) $raw;
    if ($number < $min || $number > $max) {
        throw new InvalidArgumentException(
            $label . ' 必須介於 ' . rtrim(rtrim(number_format($min, 2, '.', ''), '0'), '.')
            . ' 至 ' . rtrim(rtrim(number_format($max, 2, '.', ''), '0'), '.') . ' 之間。'
        );
    }
    return number_format($number, 2, '.', '');
}

/**
 * 解析選填非負整數；空白回傳 NULL。
 */
function admin_nullable_uint(string $raw, string $label, int $max): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    if (!ctype_digit($raw)) {
        throw new InvalidArgumentException($label . ' 必須為非負整數。');
    }
    $value = (int) $raw;
    if ($value > $max) {
        throw new InvalidArgumentException($label . ' 超過允許上限。');
    }
    return $value;
}

/**
 * 解析必填十進位數值並驗證範圍。
 */
function admin_required_decimal(string $raw, string $label, float $min, float $max): string
{
    $parsed = admin_nullable_decimal($raw, $label, $min, $max);
    if ($parsed === null) {
        throw new InvalidArgumentException($label . ' 為必填欄位。');
    }
    return $parsed;
}

/**
 * 驗證日期字串 Y-m-d，合法回傳原字串，否則回傳空字串。
 */
function admin_validate_date(string $value): string
{
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return '';
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($date === false || $date->format('Y-m-d') !== $value) {
        return '';
    }
    return $value;
}

/**
 * 驗證 datetime-local / 一般日期時間字串，回傳 Y-m-d H:i:s。
 */
function admin_parse_datetime(string $raw, string $label): string
{
    $raw = trim($raw);
    if ($raw === '') {
        throw new InvalidArgumentException($label . ' 為必填欄位。');
    }
    $formats = ['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i:s', 'Y-m-d H:i'];
    foreach ($formats as $format) {
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $raw);
        if ($dt !== false && $dt->format($format) === $raw) {
            return $dt->format('Y-m-d H:i:s');
        }
    }
    throw new InvalidArgumentException($label . ' 格式不正確，請重新選擇日期與時間。');
}

/**
 * 將資料庫日期時間轉為 datetime-local 欄位值（Y-m-d\TH:i）。
 */
function admin_datetime_local_value(?string $value): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return '';
    }
    return date('Y-m-d\TH:i', $ts);
}

/**
 * 日期時間顯示（YYYY-MM-DD HH:MM）。
 */
function admin_format_dt(?string $value, string $fallback = '—'): string
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return $value;
    }
    return date('Y-m-d H:i', $ts);
}

/**
 * 日期時間顯示（含秒）。
 */
function admin_format_dt_full(?string $value, string $fallback = '—'): string
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return $value;
    }
    return date('Y-m-d H:i:s', $ts);
}

/**
 * 依型別綁定 PDO 參數（int / null / string）。
 *
 * @param array<string, mixed> $params
 */
function admin_bind_params(PDOStatement $stmt, array $params): void
{
    foreach ($params as $name => $value) {
        if ($value === null) {
            $stmt->bindValue($name, null, PDO::PARAM_NULL);
        } elseif (is_int($value)) {
            $stmt->bindValue($name, $value, PDO::PARAM_INT);
        } elseif (is_bool($value)) {
            $stmt->bindValue($name, $value ? 1 : 0, PDO::PARAM_INT);
        } else {
            $stmt->bindValue($name, (string) $value, PDO::PARAM_STR);
        }
    }
}

/**
 * 是否為 UNIQUE 重複鍵錯誤（MySQL/MariaDB 1062）。
 */
function admin_is_duplicate_key(PDOException $e): bool
{
    return isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1062;
}

/**
 * 是否為外鍵 RESTRICT 阻擋刪除（MySQL/MariaDB 1451）。
 */
function admin_is_fk_restrict(PDOException $e): bool
{
    return isset($e->errorInfo[1]) && (int) $e->errorInfo[1] === 1451;
}

/**
 * 資料庫錯誤的友善訊息（詳細內容只寫入 PHP error log，不輸出 SQLSTATE）。
 */
function admin_log_db_error(Throwable $e, string $context): void
{
    error_log('[port-db-system] ' . $context . ' 失敗：' . $e->getMessage());
}

/**
 * 解析文字為浮點數或 NULL。
 */
function admin_to_float(mixed $value): ?float
{
    if ($value === null || $value === '') {
        return null;
    }
    return (float) $value;
}

/**
 * 數字顯示（固定小數位；NULL 顯示破折號）。
 */
function admin_format_number(mixed $value, int $decimals = 2, string $fallback = '—'): string
{
    if ($value === null || $value === '') {
        return $fallback;
    }
    return number_format((float) $value, $decimals, '.', ',');
}
