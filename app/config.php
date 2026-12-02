<?php
// Settings come from environment variables (Docker) and fall back to the values below (EC2).
// ===================== EC2: EDIT THE FALLBACK VALUES =====================
define('DB_HOST', getenv('DB_HOST') ?: 'REPLACE-WITH-RDS-ENDPOINT');
define('DB_NAME', getenv('DB_NAME') ?: 'resultsdb');
define('DB_USER', getenv('DB_USER') ?: 'admin');
define('DB_PASS', getenv('DB_PASS') ?: 'REPLACE-WITH-YOUR-DB-PASSWORD');
// =========================================================================

// TLS to the database: used automatically when this CA file exists (required by RDS).
// Set DB_SSL_CA="" to disable (e.g. a local MariaDB container).
define('DB_SSL_CA', getenv('DB_SSL_CA') !== false ? getenv('DB_SSL_CA') : '/etc/ssl/certs/rds-global-bundle.pem');

// CPU work per result page (simulates generating a signed grade sheet).
// Tune so ONE request takes ~100-150 ms on a t3.micro (see "Render time" in the footer).
define('WORK_FACTOR', (int)(getenv('WORK_FACTOR') ?: 60000));
define('TOTAL_STUDENTS', 20000);

// "ec2" = show instance ID/AZ from EC2 metadata; "hostname" = show container/host name
define('SERVER_INFO', getenv('SERVER_INFO') ?: 'ec2');

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                 PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                 PDO::ATTR_TIMEOUT => 3];
        if (DB_SSL_CA !== '' && is_readable(DB_SSL_CA)) {
            $opts[PDO::MYSQL_ATTR_SSL_CA] = DB_SSL_CA;
        }
        $pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4',
                       DB_USER, DB_PASS, $opts);
    }
    return $pdo;
}

// Which server answered this request?
function server_info(): array {
    if (SERVER_INFO !== 'ec2') {
        $host = gethostname() ?: 'unknown';
        return ['id' => $host, 'az' => 'docker', 'ip' => gethostbyname($host)];
    }
    // EC2 instance metadata (IMDSv2), a local call of about 1 ms
    $ctx = stream_context_create(['http' => ['method' => 'PUT', 'timeout' => 1,
        'header' => "X-aws-ec2-metadata-token-ttl-seconds: 60\r\n"]]);
    $tok = @file_get_contents('http://169.254.169.254/latest/api/token', false, $ctx);
    $get = function (string $p) use ($tok): string {
        if (!$tok) return 'local';
        $c = stream_context_create(['http' => ['timeout' => 1,
            'header' => "X-aws-ec2-metadata-token: $tok\r\n"]]);
        return @file_get_contents("http://169.254.169.254/latest/meta-data/$p", false, $c) ?: 'unknown';
    };
    return ['id' => $get('instance-id'), 'az' => $get('placement/availability-zone'),
            'ip' => $get('local-ipv4')];
}

function server_color(string $id): string {
    return 'hsl(' . (hexdec(substr(md5($id), 0, 6)) % 360) . ',65%,42%)';
}

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

function page_header(string $title): void {
    $s = server_info();
    $c = server_color($s['id']);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . h($title) . ' · ResultHub</title><link rel="stylesheet" href="style.css"></head><body>'
       . '<div class="server" style="background:' . $c . '">Served by <b>' . h($s['id']) . '</b>'
       . ' · ' . h($s['az']) . ' · ' . h($s['ip']) . '</div>'
       . '<header><a href="index.php" class="logo">ResultHub</a><span>Demo University · Semester Results</span></header><main>';
}

function page_footer(float $t0): void {
    printf('</main><footer>Render time: <b>%d ms</b> · Classroom demo with fictional data</footer></body></html>',
        (microtime(true) - $t0) * 1000);
}
