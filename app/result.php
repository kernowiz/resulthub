<?php
require 'config.php';
$t0 = microtime(true);

$reg = strtoupper(trim($_GET['reg'] ?? ''));
if ($reg === 'RANDOM') {
    $reg = sprintf('24ADS%05d', random_int(1, TOTAL_STUDENTS));
}

$student = null;
$marks = [];
if (preg_match('/^24ADS\d{5}$/', $reg)) {
    $st = db()->prepare('SELECT reg_no, name, programme, semester FROM students WHERE reg_no = ?');
    $st->execute([$reg]);
    $student = $st->fetch();
    if ($student) {
        $st = db()->prepare('SELECT s.code, s.name, m.internal, m.external
                               FROM marks m JOIN subjects s ON s.code = m.subject_code
                              WHERE m.reg_no = ? ORDER BY s.code');
        $st->execute([$reg]);
        $marks = $st->fetchAll();
    }
}

// Simulated "signed grade sheet" generation: this is the CPU-heavy part of the request.
$sig = $reg;
for ($i = 0; $i < WORK_FACTOR; $i++) {
    $sig = hash('sha256', $sig);
}

function grade(int $t): string {
    return $t >= 90 ? 'O' : ($t >= 80 ? 'A+' : ($t >= 70 ? 'A' : ($t >= 60 ? 'B+' :
           ($t >= 50 ? 'B' : ($t >= 40 ? 'C' : 'F')))));
}

page_header('Result');
if (!$student) {
    echo '<section class="card"><h1>Result not found</h1><p>Check the register number and try again.</p>'
       . '<p><a href="index.php">← Back</a></p></section>';
} else {
    $sum = 0;
    echo '<section class="card"><h1>' . h($student['name']) . '</h1>'
       . '<p class="muted">' . h($student['reg_no']) . ' · ' . h($student['programme'])
       . ' · Semester ' . (int)$student['semester'] . '</p>'
       . '<table><tr><th>Code</th><th>Subject</th><th>Internal /30</th><th>External /70</th><th>Total</th><th>Grade</th></tr>';
    foreach ($marks as $m) {
        $t = (int)$m['internal'] + (int)$m['external'];
        $sum += $t;
        $g = grade($t);
        echo '<tr><td>' . h($m['code']) . '</td><td>' . h($m['name']) . '</td><td>' . (int)$m['internal']
           . '</td><td>' . (int)$m['external'] . '</td><td>' . $t . '</td><td class="g g' . ($g === 'F' ? 'f' : 'p') . '">'
           . $g . '</td></tr>';
    }
    $pct = $marks ? $sum / count($marks) : 0;
    printf('</table><p class="summary">Aggregate: <b>%.1f%%</b> · Overall grade: <b>%s</b></p>', $pct, grade((int)$pct));
    echo '<p class="muted small">Grade-sheet verification code: ' . h(strtoupper(substr($sig, 0, 16))) . '</p>'
       . '<p><a href="result.php?reg=random">Another random result →</a></p></section>';
}
page_footer($t0);
