<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/auth.php';

/**
 * HTML 跳脫（ENT_QUOTES + UTF-8）；null 轉為空字串。
 */
function h(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/**
 * 導向站內路徑，自動補上 BASE_URL。
 */
function redirect(string $path = ''): never
{
    if ($path === '') {
        $location = BASE_URL . '/';
    } elseif ($path === BASE_URL || str_starts_with($path, BASE_URL . '/')) {
        $location = $path;
    } else {
        $location = BASE_URL . '/' . ltrim($path, '/');
    }

    if (!headers_sent()) {
        header('Location: ' . $location, true, 302);
    }
    exit;
}

/**
 * 設定一次性 flash 訊息。
 */
function set_flash(string $type, string $message): void
{
    start_session();
    $_SESSION['flashes'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

/**
 * 取出並清除所有 flash 訊息。
 *
 * @return array<int, array{type:string, message:string}>
 */
function get_flashes(): array
{
    start_session();
    $flashes = $_SESSION['flashes'] ?? [];
    unset($_SESSION['flashes']);
    return is_array($flashes) ? $flashes : [];
}

/**
 * 是否為命令列（CLI）環境。
 */
function is_cli(): bool
{
    return PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg';
}

/**
 * CSV 儲存格防公式注入：
 * 字串首字元為 = + - @ \t \r（或去前導空白後為上述字元）時，前綴單引號。
 */
function csv_safe_value(mixed $value): mixed
{
    if (!is_string($value) || $value === '') {
        return $value;
    }

    $dangerous = ['=', '+', '-', '@', "\t", "\r"];

    if (in_array($value[0], $dangerous, true)) {
        return "'" . $value;
    }

    $trimmed = ltrim($value, ' ');
    if ($trimmed !== '' && $trimmed !== $value && in_array($trimmed[0], $dangerous, true)) {
        return "'" . $value;
    }

    return $value;
}

/**
 * 輸出 CSV 下載：
 * - 含 UTF-8 BOM
 * - 防公式注入
 * - fputcsv 明確傳入全部參數（相容 PHP 8.6，不產生 deprecation warning）
 *
 * @param array<int, string> $headers
 * @param iterable<int, array<int|string, mixed>|object> $rows
 */
function safe_csv_download(string $filename, array $headers, iterable $rows): never
{
    $safeFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?? 'export.csv';
    if ($safeFilename === '') {
        $safeFilename = 'export.csv';
    }
    if (!str_ends_with(strtolower($safeFilename), '.csv')) {
        $safeFilename .= '.csv';
    }

    if (!headers_sent()) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        header('X-Content-Type-Options: nosniff');
    }

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        exit;
    }

    // UTF-8 BOM
    fwrite($out, "\xEF\xBB\xBF");

    $headerFields = array_map('csv_safe_value', array_values($headers));
    fputcsv($out, $headerFields, ',', '"', '', "\r\n");

    foreach ($rows as $row) {
        $fields = array_map('csv_safe_value', array_values((array) $row));
        fputcsv($out, $fields, ',', '"', '', "\r\n");
    }

    fclose($out);
    exit;
}
