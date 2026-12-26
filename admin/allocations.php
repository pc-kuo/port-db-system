<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/csrf.php';
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/admin_helpers.php';
require_once __DIR__ . '/../includes/marine_helpers.php';

/**
 * 核准排程交易：鎖定碼頭列、執行封閉／撞期／規格檢核、計算海象警示，通過後寫入並 commit。
 * 任一硬性檢核失敗會 rollBack() 並回傳具體中文原因。
 *
 * @param array{
 *   berth_id:int, vessel_id:?int, allocation_type:string,
 *   start_time:string, end_time:string, purpose:string, status:string,
 *   conflict_note:?string
 * } $data
 * @return array{ok:bool, message:string, wave_warning:int}
 */
function allocation_approve_transaction(PDO $pdo, array $data, int $selfId, int $userId, bool $isUpdate): array
{
    $fmt = static fn (mixed $v): string => admin_format_number($v, 2, '—');

    $pdo->beginTransaction();
    try {
        // 鎖定目標碼頭資料列，避免同時段併發核准造成超賣
        $stmt = $pdo->prepare(
            'SELECT id, port_id, berth_code, category, length_m, depth_m, status
               FROM berths
              WHERE id = :id
              FOR UPDATE'
        );
        $stmt->bindValue(':id', $data['berth_id'], PDO::PARAM_INT);
        $stmt->execute();
        $berth = $stmt->fetch();

        if ($berth === false) {
            $pdo->rollBack();
            return ['ok' => false, 'message' => '核准攔截：找不到指定的碼頭資料。', 'wave_warning' => 0];
        }

        // ① 封閉碼頭攔截（BERTHING 不可配置於 CLOSED 碼頭）
        if ($data['allocation_type'] === 'BERTHING' && (string) $berth['status'] === 'CLOSED') {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => '核准攔截：碼頭 ' . $berth['berth_code'] . ' 目前狀態為 CLOSED（封閉中），不可核准 BERTHING 船舶靠泊排程。',
                'wave_warning' => 0,
            ];
        }

        // ② 時間區間與同時段重疊撞期檢核
        if (strtotime($data['end_time']) <= strtotime($data['start_time'])) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => '核准攔截：結束時間必須大於開始時間，請重新確認排程時段。',
                'wave_warning' => 0,
            ];
        }

        $stmt = $pdo->prepare(
            "SELECT id, purpose, start_time, end_time
               FROM berth_allocations
              WHERE berth_id = :berth_id
                AND status = 'APPROVED'
                AND id <> :self_id
                AND start_time < :new_end
                AND end_time > :new_start
              ORDER BY start_time ASC, id ASC
              LIMIT 1"
        );
        $stmt->bindValue(':berth_id', $data['berth_id'], PDO::PARAM_INT);
        $stmt->bindValue(':self_id', $selfId, PDO::PARAM_INT);
        $stmt->bindValue(':new_end', $data['end_time'], PDO::PARAM_STR);
        $stmt->bindValue(':new_start', $data['start_time'], PDO::PARAM_STR);
        $stmt->execute();
        $conflict = $stmt->fetch();

        if ($conflict !== false) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => '核准攔截：與已核准排程 #' . $conflict['id'] . ' 撞期（用途：' . $conflict['purpose']
                    . '；時段：' . $conflict['start_time'] . ' ～ ' . $conflict['end_time'] . '）。'
                    . '建議將本筆狀態改為 REJECTED，並在 conflict_note 欄位填寫衝突說明後儲存。',
                'wave_warning' => 0,
            ];
        }

        // 讀取啟用中預警規則（階段 8F：WMO Sea State Code 分級，berth_category = ALL）
        $stmt = $pdo->prepare(
            "SELECT id, rule_code, berth_category, max_wave_height_m, draft_safety_margin_m, length_ratio_limit
               FROM alert_rules
              WHERE is_active = 1
                AND berth_category = 'ALL'
              ORDER BY max_wave_height_m ASC, id ASC"
        );
        $stmt->execute();
        $rules = $stmt->fetchAll();

        if ($rules === []) {
            $pdo->rollBack();
            return [
                'ok' => false,
                'message' => '系統目前無啟用的浪高／安全規則，已暫停核准',
                'wave_warning' => 0,
            ];
        }

        $waveWarning = 0;
        $warningMessage = '';

        if ($rules !== []) {
            // 規格檢核基準明確選取最嚴格值：船長比例上限取最小、吃水安全餘裕取最大（同值以 id 較小者穩定決勝）
            $skippedChecks = [];
            $lengthBaselineRule = null;
            $draftBaselineRule = null;
            foreach ($rules as $candidate) {
                $candidateId = (int) $candidate['id'];
                if (
                    $lengthBaselineRule === null
                    || (float) $candidate['length_ratio_limit'] < (float) $lengthBaselineRule['length_ratio_limit']
                    || (
                        (float) $candidate['length_ratio_limit'] === (float) $lengthBaselineRule['length_ratio_limit']
                        && $candidateId < (int) $lengthBaselineRule['id']
                    )
                ) {
                    $lengthBaselineRule = $candidate;
                }
                if (
                    $draftBaselineRule === null
                    || (float) $candidate['draft_safety_margin_m'] > (float) $draftBaselineRule['draft_safety_margin_m']
                    || (
                        (float) $candidate['draft_safety_margin_m'] === (float) $draftBaselineRule['draft_safety_margin_m']
                        && $candidateId < (int) $draftBaselineRule['id']
                    )
                ) {
                    $draftBaselineRule = $candidate;
                }
            }

            // ③ 船舶長度與吃水規格檢核（僅於船舶與碼頭對應欄位皆非 NULL 時檢核）
            if ($data['vessel_id'] !== null) {
                $stmt = $pdo->prepare(
                    'SELECT id, vessel_name, length_m, draft_m
                       FROM vessels
                      WHERE id = :id
                      LIMIT 1'
                );
                $stmt->bindValue(':id', $data['vessel_id'], PDO::PARAM_INT);
                $stmt->execute();
                $vessel = $stmt->fetch();

                if ($vessel === false) {
                    $pdo->rollBack();
                    return ['ok' => false, 'message' => '核准攔截：找不到指定的船舶資料。', 'wave_warning' => 0];
                }

                $lengthRatio = (float) $lengthBaselineRule['length_ratio_limit'];
                if ($berth['length_m'] !== null && $vessel['length_m'] !== null) {
                    $vesselLength = (float) $vessel['length_m'];
                    $berthLength = (float) $berth['length_m'];
                    $lengthLimit = $berthLength * $lengthRatio;
                    if ($vesselLength > $lengthLimit) {
                        $pdo->rollBack();
                        return [
                            'ok' => false,
                            'message' => '核准攔截：船舶「' . $vessel['vessel_name'] . '」船長 ' . $fmt($vesselLength)
                                . ' m 超過碼頭 ' . $berth['berth_code'] . ' 上限（碼頭長度 ' . $fmt($berthLength)
                                . ' m × 船長比例上限 ' . $fmt($lengthRatio) . ' ＝ ' . $fmt($lengthLimit)
                                . ' m，規則 ' . $lengthBaselineRule['rule_code'] . '）。',
                            'wave_warning' => 0,
                        ];
                    }
                } else {
                    $skippedChecks[] = '船長';
                }

                if ($berth['depth_m'] !== null && $vessel['draft_m'] !== null) {
                    $vesselDraft = (float) $vessel['draft_m'];
                    $safetyMargin = (float) $draftBaselineRule['draft_safety_margin_m'];
                    $berthDepth = (float) $berth['depth_m'];
                    $requiredDepth = $vesselDraft + $safetyMargin;
                    if ($requiredDepth > $berthDepth) {
                        $pdo->rollBack();
                        return [
                            'ok' => false,
                            'message' => '核准攔截：船舶「' . $vessel['vessel_name'] . '」吃水 ' . $fmt($vesselDraft)
                                . ' m ＋ 安全餘裕 ' . $fmt($safetyMargin) . ' m ＝ ' . $fmt($requiredDepth)
                                . ' m，超過碼頭 ' . $berth['berth_code'] . ' 可用水深 ' . $fmt($berthDepth)
                                . ' m（規則 ' . $draftBaselineRule['rule_code'] . '）。',
                            'wave_warning' => 0,
                        ];
                    }
                } else {
                    $skippedChecks[] = '吃水';
                }
            }

            // ④ 海象預警（軟性）：查詢排程時段內最大預報浪高，超過任一分級門檻僅標記 wave_warning = 1 後仍可核准
            $stmt = $pdo->prepare(
                'SELECT MAX(wave_height_m)
                   FROM weather_forecasts
                  WHERE port_id = :port_id
                    AND forecast_time BETWEEN :start_time AND :end_time'
            );
            $stmt->bindValue(':port_id', (int) $berth['port_id'], PDO::PARAM_INT);
            $stmt->bindValue(':start_time', $data['start_time'], PDO::PARAM_STR);
            $stmt->bindValue(':end_time', $data['end_time'], PDO::PARAM_STR);
            $stmt->execute();
            $maxWaveRaw = $stmt->fetchColumn();
            $maxWave = admin_to_float($maxWaveRaw);
            $matchedRule = null;
            if ($maxWave !== null) {
                foreach ($rules as $candidate) {
                    if ($maxWave > (float) $candidate['max_wave_height_m']) {
                        $matchedRule = $candidate;
                    }
                }
            }
            if ($matchedRule !== null) {
                $waveWarning = 1;
                $warningMessage = '海象警示：排程時段內預報最大浪高 ' . $fmt($maxWave) . ' m，超過規則「'
                    . $matchedRule['rule_code'] . '」門檻 ' . $fmt($matchedRule['max_wave_height_m'])
                    . ' m，已自動標記 wave_warning = 1。';
            }
        }

        if ($isUpdate) {
            $stmt = $pdo->prepare(
                'UPDATE berth_allocations
                    SET berth_id = :berth_id,
                        vessel_id = :vessel_id,
                        allocation_type = :allocation_type,
                        start_time = :start_time,
                        end_time = :end_time,
                        purpose = :purpose,
                        status = :status,
                        conflict_note = :conflict_note,
                        wave_warning = :wave_warning
                  WHERE id = :id'
            );
            $stmt->bindValue(':id', $selfId, PDO::PARAM_INT);
        } else {
            $stmt = $pdo->prepare(
                'INSERT INTO berth_allocations
                    (berth_id, vessel_id, allocation_type, start_time, end_time, purpose, status, conflict_note, wave_warning, created_by)
                 VALUES
                    (:berth_id, :vessel_id, :allocation_type, :start_time, :end_time, :purpose, :status, :conflict_note, :wave_warning, :created_by)'
            );
            $stmt->bindValue(':created_by', $userId, PDO::PARAM_INT);
        }

        $stmt->bindValue(':berth_id', $data['berth_id'], PDO::PARAM_INT);
        if ($data['vessel_id'] === null) {
            $stmt->bindValue(':vessel_id', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':vessel_id', $data['vessel_id'], PDO::PARAM_INT);
        }
        $stmt->bindValue(':allocation_type', $data['allocation_type'], PDO::PARAM_STR);
        $stmt->bindValue(':start_time', $data['start_time'], PDO::PARAM_STR);
        $stmt->bindValue(':end_time', $data['end_time'], PDO::PARAM_STR);
        $stmt->bindValue(':purpose', $data['purpose'], PDO::PARAM_STR);
        $stmt->bindValue(':status', 'APPROVED', PDO::PARAM_STR);
        if ($data['conflict_note'] === null) {
            $stmt->bindValue(':conflict_note', null, PDO::PARAM_NULL);
        } else {
            $stmt->bindValue(':conflict_note', $data['conflict_note'], PDO::PARAM_STR);
        }
        $stmt->bindValue(':wave_warning', $waveWarning, PDO::PARAM_INT);
        $stmt->execute();

        $pdo->commit();

        $skipNote = '';
        if ($skippedChecks !== []) {
            $skipNote = '（因缺船長／吃水資料已略過該項自動比對：' . implode('、', $skippedChecks) . '）';
        }

        if ($warningMessage !== '') {
            $message = '排程已核准。' . $warningMessage . $skipNote;
        } elseif ($skipNote !== '') {
            $message = '排程已核准。' . $skipNote;
        } else {
            $message = '排程已核准，未偵測到撞期、規格或海象警示。';
        }
        return ['ok' => true, 'message' => $message, 'wave_warning' => $waveWarning];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        admin_log_db_error($e, '核准排程交易');
        return [
            'ok' => false,
            'message' => '核准交易執行失敗，已取消本次變更，請稍後再試；若持續發生請聯絡系統管理員。',
            'wave_warning' => 0,
        ];
    }
}

start_session();
require_login();
$user = require_role(['ADMIN', 'OPERATOR']);
$userId = (int) $user['id'];

$pageTitle = '船席指泊排程';
$pdo = db();

$allocationTypeLabels = [
    'BERTHING' => '船舶靠泊（BERTHING）',
    'MAINTENANCE' => '維修封閉（MAINTENANCE）',
];
$statusLabels = [
    'PENDING' => '待審核',
    'APPROVED' => '已核准',
    'REJECTED' => '已駁回',
    'COMPLETED' => '已完成',
    'CANCELLED' => '已取消',
];
$statusBadgeClasses = [
    'PENDING' => 'port-status-badge status-pending',
    'APPROVED' => 'port-status-badge status-approved',
    'REJECTED' => 'port-status-badge status-rejected',
    'COMPLETED' => 'port-status-badge status-completed',
    'CANCELLED' => 'port-status-badge status-cancelled',
];

$formErrors = [];
$formData = [
    'id' => 0,
    'berth_id' => '',
    'vessel_id' => '',
    'allocation_type' => 'BERTHING',
    'start_time' => date('Y-m-d\TH:i', time() + 3600),
    'end_time' => date('Y-m-d\TH:i', time() + 3 * 3600),
    'purpose' => '',
    'status' => 'PENDING',
    'conflict_note' => '',
];
$editId = 0;

// 取得碼頭與船舶選項（供表單與快速檢核示例使用）
$berthOptions = [];
$vesselOptions = [];
try {
    $stmt = $pdo->prepare(
        'SELECT b.id, b.port_id, b.berth_code, b.berth_name, b.category, b.length_m, b.depth_m, b.status,
                p.port_code, p.port_name
           FROM berths b
           JOIN ports p ON p.id = b.port_id
          ORDER BY p.id ASC, b.berth_code ASC'
    );
    $stmt->execute();
    $berthOptions = $stmt->fetchAll();

    $stmt = $pdo->prepare(
        'SELECT id, imo_no, vessel_name, length_m, draft_m
           FROM vessels
          ORDER BY vessel_name ASC, id ASC'
    );
    $stmt->execute();
    $vesselOptions = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '排程選項載入');
    set_flash('danger', '無法載入碼頭或船舶選項，請稍後再試。');
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    verify_csrf();
    $action = admin_post_string('action');

    if ($action === 'delete') {
        $deleteId = (int) admin_post_string('id');
        if ($deleteId <= 0) {
            set_flash('danger', '刪除失敗：找不到指定的排程資料。');
            redirect('admin/allocations.php');
        }
        try {
            $stmt = $pdo->prepare('DELETE FROM berth_allocations WHERE id = :id');
            $stmt->bindValue(':id', $deleteId, PDO::PARAM_INT);
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                set_flash('success', '排程資料已刪除。');
            } else {
                set_flash('warning', '找不到要刪除的排程資料，可能已被移除。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '刪除排程 #' . $deleteId);
            set_flash('danger', '刪除排程時發生資料庫錯誤，請稍後再試。');
        }
        redirect('admin/allocations.php');
    }

    if ($action === 'status') {
        $id = (int) admin_post_string('id');
        $newStatus = strtoupper(admin_post_string('new_status'));
        $noteRaw = admin_post_string('conflict_note');
        if (mb_strlen($noteRaw, 'UTF-8') > 255) {
            set_flash('danger', '衝突／駁回說明最多 255 個字元，請縮短後再試。');
            redirect('admin/allocations.php');
        }
        $note = $noteRaw !== '' ? $noteRaw : null;

        if ($id <= 0 || !array_key_exists($newStatus, $statusLabels)) {
            set_flash('danger', '狀態切換失敗：參數不正確。');
            redirect('admin/allocations.php');
        }

        try {
            $stmt = $pdo->prepare('SELECT * FROM berth_allocations WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            $existing = $stmt->fetch();
            if ($existing === false) {
                set_flash('danger', '狀態切換失敗：找不到指定的排程資料。');
                redirect('admin/allocations.php');
            }

            if ($newStatus === 'APPROVED') {
                $payload = [
                    'berth_id' => (int) $existing['berth_id'],
                    'vessel_id' => $existing['vessel_id'] !== null ? (int) $existing['vessel_id'] : null,
                    'allocation_type' => (string) $existing['allocation_type'],
                    'start_time' => (string) $existing['start_time'],
                    'end_time' => (string) $existing['end_time'],
                    'purpose' => (string) $existing['purpose'],
                    'status' => 'APPROVED',
                    'conflict_note' => $note,
                ];
                $result = allocation_approve_transaction($pdo, $payload, $id, $userId, true);
                if ($result['ok']) {
                    set_flash($result['wave_warning'] === 1 ? 'warning' : 'success', $result['message']);
                } else {
                    set_flash('danger', $result['message']);
                }
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE berth_allocations
                        SET status = :status,
                            conflict_note = :conflict_note,
                            wave_warning = 0
                      WHERE id = :id'
                );
                $stmt->bindValue(':status', $newStatus, PDO::PARAM_STR);
                if ($note === null) {
                    $stmt->bindValue(':conflict_note', null, PDO::PARAM_NULL);
                } else {
                    $stmt->bindValue(':conflict_note', $note, PDO::PARAM_STR);
                }
                $stmt->bindValue(':id', $id, PDO::PARAM_INT);
                $stmt->execute();
                set_flash('success', '排程狀態已更新為「' . $statusLabels[$newStatus] . '」。');
            }
        } catch (Throwable $e) {
            admin_log_db_error($e, '切換排程狀態 #' . $id);
            set_flash('danger', '切換排程狀態時發生資料庫錯誤，請稍後再試。');
        }
        redirect('admin/allocations.php');
    }

    if ($action === 'save') {
        $formData['id'] = (int) admin_post_string('id');
        $formData['berth_id'] = admin_post_string('berth_id');
        $formData['vessel_id'] = admin_post_string('vessel_id');
        $formData['allocation_type'] = strtoupper(admin_post_string('allocation_type'));
        $formData['start_time'] = admin_post_string('start_time');
        $formData['end_time'] = admin_post_string('end_time');
        $formData['purpose'] = admin_post_string('purpose');
        $formData['status'] = strtoupper(admin_post_string('status'));
        $formData['conflict_note'] = admin_post_string('conflict_note');
        $editId = (int) $formData['id'];

        try {
            if ($formData['berth_id'] === '' || !ctype_digit($formData['berth_id'])) {
                throw new InvalidArgumentException('請選擇有效的碼頭。');
            }
            $berthId = (int) $formData['berth_id'];

            $vesselId = null;
            if ($formData['vessel_id'] !== '') {
                if (!ctype_digit($formData['vessel_id'])) {
                    throw new InvalidArgumentException('船舶參數不正確。');
                }
                $vesselId = (int) $formData['vessel_id'];
            }

            if (!array_key_exists($formData['allocation_type'], $allocationTypeLabels)) {
                throw new InvalidArgumentException('排程類型不正確。');
            }
            if (!array_key_exists($formData['status'], $statusLabels)) {
                throw new InvalidArgumentException('排程狀態不正確。');
            }
            if ($formData['purpose'] === '') {
                throw new InvalidArgumentException('用途說明為必填欄位。');
            }
            if (mb_strlen($formData['purpose'], 'UTF-8') > 255) {
                throw new InvalidArgumentException('用途說明最多 255 個字元。');
            }

            $startTime = admin_parse_datetime($formData['start_time'], '開始時間');
            $endTime = admin_parse_datetime($formData['end_time'], '結束時間');
            $conflictNote = admin_nullable_text('conflict_note', 255);

            // 非 APPROVED 狀態下先確認碼頭與船舶存在，避免外鍵錯誤
            if ($formData['status'] !== 'APPROVED') {
                $stmt = $pdo->prepare('SELECT id FROM berths WHERE id = :id LIMIT 1');
                $stmt->bindValue(':id', $berthId, PDO::PARAM_INT);
                $stmt->execute();
                if ($stmt->fetchColumn() === false) {
                    throw new InvalidArgumentException('找不到指定的碼頭資料。');
                }
                if ($vesselId !== null) {
                    $stmt = $pdo->prepare('SELECT id FROM vessels WHERE id = :id LIMIT 1');
                    $stmt->bindValue(':id', $vesselId, PDO::PARAM_INT);
                    $stmt->execute();
                    if ($stmt->fetchColumn() === false) {
                        throw new InvalidArgumentException('找不到指定的船舶資料。');
                    }
                }
            }

            $payload = [
                'berth_id' => $berthId,
                'vessel_id' => $vesselId,
                'allocation_type' => $formData['allocation_type'],
                'start_time' => $startTime,
                'end_time' => $endTime,
                'purpose' => $formData['purpose'],
                'status' => $formData['status'],
                'conflict_note' => $conflictNote,
            ];

            if ($formData['status'] === 'APPROVED') {
                $result = allocation_approve_transaction($pdo, $payload, $editId, $userId, $editId > 0);
                if ($result['ok']) {
                    set_flash($result['wave_warning'] === 1 ? 'warning' : 'success', $result['message']);
                    redirect('admin/allocations.php');
                }
                $formErrors[] = $result['message'];
            } else {
                $params = [
                    ':berth_id' => $berthId,
                    ':vessel_id' => $vesselId,
                    ':allocation_type' => $formData['allocation_type'],
                    ':start_time' => $startTime,
                    ':end_time' => $endTime,
                    ':purpose' => $formData['purpose'],
                    ':status' => $formData['status'],
                    ':conflict_note' => $conflictNote,
                ];
                if ($editId > 0) {
                    $params[':id'] = $editId;
                    $stmt = $pdo->prepare(
                        'UPDATE berth_allocations
                            SET berth_id = :berth_id,
                                vessel_id = :vessel_id,
                                allocation_type = :allocation_type,
                                start_time = :start_time,
                                end_time = :end_time,
                                purpose = :purpose,
                                status = :status,
                                conflict_note = :conflict_note,
                                wave_warning = 0
                          WHERE id = :id'
                    );
                    admin_bind_params($stmt, $params);
                    $stmt->execute();
                    set_flash('success', '排程資料已更新為「' . $statusLabels[$formData['status']] . '」。');
                } else {
                    $params[':created_by'] = $userId;
                    $stmt = $pdo->prepare(
                        'INSERT INTO berth_allocations
                            (berth_id, vessel_id, allocation_type, start_time, end_time, purpose, status, conflict_note, wave_warning, created_by)
                         VALUES
                            (:berth_id, :vessel_id, :allocation_type, :start_time, :end_time, :purpose, :status, :conflict_note, 0, :created_by)'
                    );
                    admin_bind_params($stmt, $params);
                    $stmt->execute();
                    set_flash('success', '排程資料已新增為「' . $statusLabels[$formData['status']] . '」。');
                }
                redirect('admin/allocations.php');
            }
        } catch (InvalidArgumentException $e) {
            $formErrors[] = $e->getMessage();
        } catch (PDOException $e) {
            admin_log_db_error($e, '儲存排程資料');
            $formErrors[] = '儲存排程資料時發生資料庫錯誤，請確認輸入內容後再試；若持續發生請聯絡系統管理員。';
        } catch (Throwable $e) {
            admin_log_db_error($e, '儲存排程資料');
            $formErrors[] = '儲存排程資料時發生未預期的錯誤，請稍後再試。';
        }
    }
} else {
    $editIdRaw = admin_get_string('edit');
    if ($editIdRaw !== '' && ctype_digit($editIdRaw)) {
        $editId = (int) $editIdRaw;
        try {
            $stmt = $pdo->prepare('SELECT * FROM berth_allocations WHERE id = :id LIMIT 1');
            $stmt->bindValue(':id', $editId, PDO::PARAM_INT);
            $stmt->execute();
            $editRow = $stmt->fetch();
            if ($editRow === false) {
                set_flash('warning', '找不到要編輯的排程資料。');
                redirect('admin/allocations.php');
            }
            $formData = [
                'id' => (int) $editRow['id'],
                'berth_id' => (string) $editRow['berth_id'],
                'vessel_id' => $editRow['vessel_id'] !== null ? (string) $editRow['vessel_id'] : '',
                'allocation_type' => (string) $editRow['allocation_type'],
                'start_time' => admin_datetime_local_value((string) $editRow['start_time']),
                'end_time' => admin_datetime_local_value((string) $editRow['end_time']),
                'purpose' => (string) $editRow['purpose'],
                'status' => (string) $editRow['status'],
                'conflict_note' => $editRow['conflict_note'] !== null ? (string) $editRow['conflict_note'] : '',
            ];
        } catch (Throwable $e) {
            admin_log_db_error($e, '載入排程編輯資料');
            set_flash('danger', '無法載入排程資料，請稍後再試。');
            redirect('admin/allocations.php');
        }
    }
}

$isEditMode = $editId > 0;

// 快速衝突檢核示例資料（由資料庫動態取得）
$demoApproved = null;
$demoClosedBerth = null;
$demoLongVessel = null;
$demoDeepVessel = null;
try {
    $stmt = $pdo->prepare(
        "SELECT a.id, a.berth_id, a.start_time, a.end_time, a.purpose,
                b.berth_code, b.berth_name, p.port_name, v.vessel_name
           FROM berth_allocations a
           JOIN berths b ON b.id = a.berth_id
           JOIN ports p ON p.id = b.port_id
           LEFT JOIN vessels v ON v.id = a.vessel_id
          WHERE a.status = 'APPROVED'
          ORDER BY a.id ASC
          LIMIT 1"
    );
    $stmt->execute();
    $demoApproved = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare(
        "SELECT id, berth_code, berth_name, status
           FROM berths
          WHERE status = 'CLOSED'
          ORDER BY id ASC
          LIMIT 1"
    );
    $stmt->execute();
    $demoClosedBerth = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare(
        'SELECT id, vessel_name, length_m, draft_m
           FROM vessels
          WHERE length_m IS NOT NULL
          ORDER BY length_m DESC, id ASC
          LIMIT 1'
    );
    $stmt->execute();
    $demoLongVessel = $stmt->fetch() ?: null;

    $stmt = $pdo->prepare(
        'SELECT id, vessel_name, length_m, draft_m
           FROM vessels
          WHERE draft_m IS NOT NULL
          ORDER BY draft_m DESC, id ASC
          LIMIT 1'
    );
    $stmt->execute();
    $demoDeepVessel = $stmt->fetch() ?: null;
} catch (Throwable $e) {
    admin_log_db_error($e, '快速檢核示例資料查詢');
}

$allocations = [];
$listError = null;
try {
    $stmt = $pdo->prepare(
        'SELECT a.id, a.berth_id, a.vessel_id, a.allocation_type, a.start_time, a.end_time,
                a.purpose, a.status, a.conflict_note, a.wave_warning, a.created_by,
                b.berth_code, b.berth_name, p.port_name,
                v.vessel_name, u.display_name AS creator_name
           FROM berth_allocations a
           JOIN berths b ON b.id = a.berth_id
           JOIN ports p ON p.id = b.port_id
           LEFT JOIN vessels v ON v.id = a.vessel_id
           LEFT JOIN users u ON u.id = a.created_by
          ORDER BY a.start_time DESC, a.id DESC'
    );
    $stmt->execute();
    $allocations = $stmt->fetchAll();
} catch (Throwable $e) {
    admin_log_db_error($e, '排程列表查詢');
    $listError = '無法載入排程列表，請稍後再試。';
}

require __DIR__ . '/../includes/header.php';
?>
<div class="row g-4">
  <div class="col-12 col-lg-3">
    <?php require __DIR__ . '/../includes/admin_nav.php'; ?>
  </div>
  <div class="col-12 col-lg-9">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div>
        <h1 class="port-section-title fs-4 mb-1"><i class="bi bi-calendar2-check me-2"></i>船席指泊排程</h1>
        <p class="text-muted small mb-0">核准（APPROVED）前自動以交易鎖定碼頭，依序檢核封閉狀態、撞期、船長／吃水與海象預警（WMO Sea State Code 浪高分級）。</p>
      </div>
      <?php if ($isEditMode): ?>
        <a href="<?= h(BASE_URL . '/admin/allocations.php') ?>" class="btn btn-sm btn-outline-secondary">
          <i class="bi bi-plus-lg me-1"></i>切換為新增排程
        </a>
      <?php endif; ?>
    </div>

    <div class="port-demo-panel mb-4">
      <div class="d-flex align-items-center gap-2 mb-2">
        <span class="port-demo-icon"><i class="bi bi-lightning-charge-fill"></i></span>
        <div>
          <div class="fw-bold text-dark">快速衝突檢核示例</div>
          <div class="small text-muted">以下資料由資料庫即時取得，可用於對照三種攔截與海象警示。</div>
        </div>
      </div>
      <div class="row g-2 small">
        <div class="col-12 col-xl-4">
          <div class="port-demo-item">
            <div class="fw-semibold text-primary-emphasis">① 現有已核准排程（撞期測試）</div>
            <?php if ($demoApproved !== null): ?>
              排程 <code>#<?= h((string) $demoApproved['id']) ?></code>：<?= h((string) $demoApproved['port_name']) ?>／<?= h((string) $demoApproved['berth_code']) ?>
              <?= $demoApproved['vessel_name'] !== null ? '／' . h((string) $demoApproved['vessel_name']) : '' ?><br>
              時段：<?= h(admin_format_dt_full((string) $demoApproved['start_time'])) ?> ～ <?= h(admin_format_dt_full((string) $demoApproved['end_time'])) ?><br>
              <span class="text-muted">用途：<?= h((string) $demoApproved['purpose']) ?></span>
            <?php else: ?>
              <span class="text-muted">目前沒有 APPROVED 排程</span>
            <?php endif; ?>
          </div>
        </div>
        <div class="col-12 col-xl-4">
          <div class="port-demo-item">
            <div class="fw-semibold text-danger-emphasis">② 封閉中碼頭（CLOSED 攔截）</div>
            <?php if ($demoClosedBerth !== null): ?>
              碼頭 <code>#<?= h((string) $demoClosedBerth['id']) ?></code>：<?= h((string) $demoClosedBerth['berth_code']) ?>（<?= h((string) $demoClosedBerth['berth_name']) ?>）<br>
              狀態：<span class="port-status-badge status-closed">CLOSED 封閉中</span><br>
              <span class="text-muted">對 BERTHING 排程核准時將被交易鎖定攔截。</span>
            <?php else: ?>
              <span class="text-muted">目前沒有 CLOSED 碼頭</span>
            <?php endif; ?>
          </div>
        </div>
        <div class="col-12 col-xl-4">
          <div class="port-demo-item">
            <div class="fw-semibold text-warning-emphasis">③ 超長／深吃水船舶（規格檢核）</div>
            <?php if ($demoLongVessel !== null): ?>
              超長：<code>#<?= h((string) $demoLongVessel['id']) ?></code> <?= h((string) $demoLongVessel['vessel_name']) ?>
              （船長 <?= h(admin_format_number($demoLongVessel['length_m'], 2, '—')) ?> m）<br>
            <?php endif; ?>
            <?php if ($demoDeepVessel !== null): ?>
              深吃水：<code>#<?= h((string) $demoDeepVessel['id']) ?></code> <?= h((string) $demoDeepVessel['vessel_name']) ?>
              （吃水 <?= h(admin_format_number($demoDeepVessel['draft_m'], 2, '—')) ?> m）
            <?php endif; ?>
            <div class="text-muted mt-1">搭配較短或較淺碼頭、且無撞期的時段核准即可觸發規格攔截。</div>
          </div>
        </div>
      </div>
    </div>

    <?php if ($formErrors !== []): ?>
      <div class="port-conflict-box mb-4" role="alert">
        <div class="fw-bold mb-1"><i class="bi bi-shield-exclamation me-1"></i>排程檢核未通過</div>
        <ul class="mb-0 ps-3">
          <?php foreach ($formErrors as $msg): ?>
            <li><?= h($msg) ?></li>
          <?php endforeach; ?>
        </ul>
        <div class="small mt-2 text-muted">若為撞期或一般駁回，可將狀態改選「已駁回（REJECTED）」並填寫衝突／駁回說明後儲存。</div>
      </div>
    <?php endif; ?>

    <div class="card port-card mb-4">
      <div class="port-card-header">
        <i class="bi <?= $isEditMode ? 'bi-pencil-square' : 'bi-plus-circle' ?> me-1"></i>
        <?= $isEditMode ? '編輯排程（#' . h((string) $editId) . '）' : '新增指泊／維修排程' ?>
      </div>
      <div class="card-body">
        <form method="post" action="<?= h(BASE_URL . '/admin/allocations.php') ?>" data-once>
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="save">
          <input type="hidden" name="id" value="<?= h((string) $formData['id']) ?>">
          <div class="row g-3">
            <div class="col-md-4">
              <label for="berth_id" class="form-label">碼頭 <span class="text-danger">*</span></label>
              <select class="form-select" id="berth_id" name="berth_id" required>
                <option value="">請選擇碼頭</option>
                <?php foreach ($berthOptions as $bo): ?>
                  <option value="<?= h((string) $bo['id']) ?>" <?= (string) $bo['id'] === (string) $formData['berth_id'] ? 'selected' : '' ?>>
                    <?= h((string) $bo['port_name'] . '／' . (string) $bo['berth_code'] . '（' . (string) $bo['status'] . '，長 ' . admin_format_number($bo['length_m'], 0, '—') . 'm，深 ' . admin_format_number($bo['depth_m'], 1, '—') . 'm）') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="vessel_id" class="form-label">船舶（維修可留空）</label>
              <select class="form-select" id="vessel_id" name="vessel_id">
                <option value="">（無船舶／維修封閉）</option>
                <?php foreach ($vesselOptions as $vo): ?>
                  <option value="<?= h((string) $vo['id']) ?>" <?= (string) $vo['id'] === (string) $formData['vessel_id'] ? 'selected' : '' ?>>
                    <?= h((string) $vo['vessel_name'] . '（#' . (string) $vo['id'] . '，長 ' . admin_format_number($vo['length_m'], 0, '—') . 'm，吃水 ' . admin_format_number($vo['draft_m'], 2, '—') . 'm）') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="allocation_type" class="form-label">排程類型 <span class="text-danger">*</span></label>
              <select class="form-select" id="allocation_type" name="allocation_type" required>
                <?php foreach ($allocationTypeLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['allocation_type'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-4">
              <label for="start_time" class="form-label">開始時間 <span class="text-danger">*</span></label>
              <input type="datetime-local" class="form-control" id="start_time" name="start_time" value="<?= h($formData['start_time']) ?>" required>
            </div>
            <div class="col-md-4">
              <label for="end_time" class="form-label">結束時間 <span class="text-danger">*</span></label>
              <input type="datetime-local" class="form-control" id="end_time" name="end_time" value="<?= h($formData['end_time']) ?>" required>
            </div>
            <div class="col-md-4">
              <label for="status" class="form-label">狀態 <span class="text-danger">*</span></label>
              <select class="form-select" id="status" name="status" required>
                <?php foreach ($statusLabels as $value => $label): ?>
                  <option value="<?= h($value) ?>" <?= $formData['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="col-md-6">
              <label for="purpose" class="form-label">用途說明 <span class="text-danger">*</span></label>
              <input type="text" class="form-control" id="purpose" name="purpose" maxlength="255"
                     value="<?= h($formData['purpose']) ?>" placeholder="例如：貨櫃輪靠泊作業" required>
            </div>
            <div class="col-md-6">
              <label for="conflict_note" class="form-label">衝突／駁回說明（conflict_note）</label>
              <input type="text" class="form-control" id="conflict_note" name="conflict_note" maxlength="255"
                     value="<?= h($formData['conflict_note']) ?>" placeholder="駁回或撞期時可填寫原因，最多 255 字">
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 mt-3">
            <button type="submit" class="btn btn-port-primary">
              <i class="bi bi-save me-1"></i><?= $isEditMode ? '更新排程' : '新增排程' ?>
            </button>
            <?php if ($isEditMode): ?>
              <a href="<?= h(BASE_URL . '/admin/allocations.php') ?>" class="btn btn-outline-secondary">取消編輯</a>
            <?php endif; ?>
          </div>
          <div class="small text-muted mt-2">
            <i class="bi bi-info-circle me-1"></i>狀態選擇「已核准（APPROVED）」時，系統會啟動 Transaction、鎖定碼頭列並執行全部檢核；未通過將回滾且不儲存。
          </div>
        </form>
      </div>
    </div>

    <div class="card port-card">
      <div class="port-card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
        <span><i class="bi bi-list-ul me-1"></i>排程清單</span>
        <span class="small fw-normal text-muted">共 <?= h((string) count($allocations)) ?> 筆</span>
      </div>
      <div class="card-body p-0">
        <?php if ($listError !== null): ?>
          <div class="alert alert-danger m-3 mb-0" role="alert"><?= h($listError) ?></div>
        <?php elseif ($allocations === []): ?>
          <div class="port-empty-state">
            <i class="bi bi-calendar-x"></i>目前尚無正式靠泊排程紀錄
          </div>
        <?php else: ?>
          <div class="table-responsive">
            <table class="table table-hover port-table port-table-sm mb-0">
              <thead>
                <tr>
                  <th>#</th>
                  <th>港口／碼頭</th>
                  <th>船舶／類型</th>
                  <th>起迄時間</th>
                  <th>用途／衝突說明</th>
                  <th>狀態／警示</th>
                  <th class="text-end">操作</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach ($allocations as $a): ?>
                  <tr>
                    <td><code><?= h((string) $a['id']) ?></code></td>
                    <td class="text-nowrap">
                      <?= h((string) $a['port_name']) ?>／<?= h((string) $a['berth_code']) ?><br>
                      <span class="small text-muted"><?= h((string) $a['berth_name']) ?></span>
                    </td>
                    <td class="small">
                      <?= $a['vessel_name'] !== null ? h((string) $a['vessel_name']) : '<span class="text-muted">（無船舶）</span>' ?><br>
                      <span class="text-muted"><?= h($allocationTypeLabels[(string) $a['allocation_type']] ?? (string) $a['allocation_type']) ?></span>
                    </td>
                    <td class="small text-nowrap">
                      <?= h(admin_format_dt((string) $a['start_time'])) ?><br>
                      <span class="text-muted">至 <?= h(admin_format_dt((string) $a['end_time'])) ?></span>
                    </td>
                    <td class="small">
                      <?= h((string) $a['purpose']) ?>
                      <?php if ($a['conflict_note'] !== null && $a['conflict_note'] !== ''): ?>
                        <div class="text-danger mt-1"><i class="bi bi-chat-left-text me-1"></i><?= h((string) $a['conflict_note']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="small">
                      <span class="<?= h($statusBadgeClasses[(string) $a['status']] ?? 'port-status-badge status-cancelled') ?>">
                        <?= h($statusLabels[(string) $a['status']] ?? (string) $a['status']) ?>
                      </span>
                      <?php if ((int) $a['wave_warning'] === 1): ?>
                        <div class="mt-1"><span class="port-status-badge status-wave"><i class="bi bi-tsunami me-1"></i>大浪警告</span></div>
                      <?php endif; ?>
                      <?php if ($a['creator_name'] !== null): ?>
                        <div class="text-muted mt-1">建立：<?= h((string) $a['creator_name']) ?></div>
                      <?php endif; ?>
                    </td>
                    <td class="text-end" style="min-width: 250px;">
                      <a href="<?= h(BASE_URL . '/admin/allocations.php?edit=' . (string) $a['id']) ?>" class="btn btn-sm btn-outline-primary mb-1" title="編輯">
                        <i class="bi bi-pencil"></i>
                      </a>
                      <form method="post" action="<?= h(BASE_URL . '/admin/allocations.php') ?>" class="d-inline"
                            data-confirm="確定要刪除排程 #<?= h((string) $a['id']) ?> 嗎？">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= h((string) $a['id']) ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger mb-1" title="刪除">
                          <i class="bi bi-trash"></i>
                        </button>
                      </form>
                      <form method="post" action="<?= h(BASE_URL . '/admin/allocations.php') ?>" class="mt-1 d-flex flex-wrap gap-1 justify-content-end">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <input type="hidden" name="id" value="<?= h((string) $a['id']) ?>">
                        <select name="new_status" class="form-select form-select-sm" style="width: auto;" aria-label="切換狀態">
                          <?php foreach ($statusLabels as $value => $label): ?>
                            <option value="<?= h($value) ?>" <?= (string) $a['status'] === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                          <?php endforeach; ?>
                        </select>
                        <input type="text" name="conflict_note" class="form-control form-control-sm" maxlength="255"
                               style="width: 150px;" placeholder="衝突／駁回說明"
                               value="<?= h($a['conflict_note'] !== null ? (string) $a['conflict_note'] : '') ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">套用</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
