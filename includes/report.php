<?php
// Late/absence report: date-range rules and the one query behind both the screen and the Excel export.

function valid_date($d): bool {
    $x = is_string($d) ? DateTime::createFromFormat('!Y-m-d', $d) : false;
    return $x && $x->format('Y-m-d') === $d && $d >= '2000-01-01' && $d <= '2100-12-31';
}

// One row per enrolled student. Counts only saved records inside the range, using the same bounds as
// attendance_totals(): never before the student enrolled, never in the future. No record is not an absence.
function report_rows(mysqli $conn, int $offering_id, string $from, string $to): array {
    $st = $conn->prepare("SELECT sse.enrollment_id, s.student_number, s.first_name, s.middle_name, s.last_name, sa.date, sa.status
        FROM student_subject_enrollments sse
        JOIN students s ON s.student_id = sse.student_id
        LEFT JOIN subject_attendance sa ON sa.enrollment_id = sse.enrollment_id
             AND sa.date >= sse.enrollment_date AND sa.date <= CURDATE() AND sa.date BETWEEN ? AND ?
        WHERE sse.offering_id = ? AND sse.status = 'enrolled'
        ORDER BY s.student_id, sa.date");
    $st->bind_param('ssi', $from, $to, $offering_id);
    $st->execute();
    $rows = [];
    foreach ($st->get_result() as $r) {
        $id = (int)$r['enrollment_id'];
        $rows[$id] ??= [
            'enrollment_id' => $id,
            'number' => (string)$r['student_number'],
            'name' => trim($r['first_name'] . ' ' . ($r['middle_name'] ? mb_substr($r['middle_name'], 0, 1) . '. ' : '') . $r['last_name']),
            'sort' => $r['last_name'] . ' ' . $r['first_name'],
            'recorded' => 0, 'late' => [], 'absent' => [],
        ];
        if ($r['date'] === null) continue;
        $rows[$id]['recorded']++;
        if ($r['status'] === 'late' || $r['status'] === 'absent') $rows[$id][$r['status']][] = $r['date'];
    }
    return array_values($rows);
}
