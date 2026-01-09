<?php
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: *');
header('Cache-Control: no-store, no-cache, must-revalidate');

$configFile = '/opt/panel-bridge/config.json';
$config = json_decode(file_get_contents($configFile), true);
if (!$config) { echo json_encode(['js' => ['error' => 'Config not found']]); exit; }

function extractMAC() {
    $mac = $_GET['mac'] ?? $_GET['stb_mac'] ?? $_SERVER['HTTP_X_STB_MAC'] ?? $_COOKIE['mac'] ?? null;
    if (!$mac && isset($_GET['metrics'])) {
        $metrics = json_decode($_GET['metrics'], true);
        $mac = $metrics['mac'] ?? null;
    }
    if ($mac) {
        $mac = strtoupper(preg_replace('/[^A-Fa-f0-9]/', '', $mac));
        if (strlen($mac) === 12) $mac = implode(':', str_split($mac, 2));
    }
    return $mac;
}

function getDB($config) {
    try {
        return new PDO("mysql:host={$config['mysql']['host']};dbname={$config['mysql']['database']};charset=utf8mb4",
            $config['mysql']['user'], $config['mysql']['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (Exception $e) { return null; }
}

$action = $_GET['action'] ?? null;
$type = $_GET['type'] ?? null;
$mac = extractMAC();
$pdo = getDB($config);

if (!$pdo) { echo json_encode(['js' => ['error' => 'DB error']]); exit; }

// Initial load
if (!$action && !$type) { echo json_encode(['js' => ['load_portal' => 1]]); exit; }

// Handshake
if ($action === 'handshake' && $type === 'stb') {
    if (!$mac) { echo json_encode(['js' => ['not_valid' => 1]]); exit; }
    $stmt = $pdo->prepare("SELECT * FROM mag_devices WHERE mac = ? LIMIT 1");
    $stmt->execute([$mac]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$device) { echo json_encode(['js' => ['not_valid' => 1, 'error' => 'Not registered']]); exit; }
    $token = bin2hex(random_bytes(16));
    $pdo->prepare("UPDATE mag_devices SET token=?, last_active=? WHERE id=?")->execute([$token, time(), $device['id']]);
    setcookie('mac', urlencode($mac), time() + 86400*365, '/');
    echo json_encode(['js' => ['token' => $token, 'random' => bin2hex(random_bytes(8)), 'not_valid' => 0]]);
    exit;
}

// Profile
if ($action === 'get_profile' && $type === 'stb') {
    $stmt = $pdo->prepare("SELECT * FROM mag_devices WHERE mac = ? LIMIT 1");
    $stmt->execute([$mac]);
    $device = $stmt->fetch(PDO::FETCH_ASSOC);
    $user = null;
    if ($device && $device['user_id']) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
        $stmt->execute([$device['user_id']]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $exp = $user['exp_date'] ?? time() + 86400*365;
    echo json_encode(['js' => [
        'id' => $device['id'] ?? 1, 'name' => $mac ?? 'STB', 'mac' => $mac ?? '',
        'ip' => $_SERVER['REMOTE_ADDR'], 'status' => 0, 'not_valid' => 0,
        'end_date' => date('Y-m-d', $exp), 'tariff_plan_name' => 'IPTV'
    ]]);
    exit;
}

// TV Genres
if ($type === 'itv' && $action === 'get_genres') {
    $cats = $pdo->query("SELECT * FROM stream_categories WHERE category_type='live' ORDER BY cat_order")->fetchAll();
    $r = [];
    foreach ($cats as $c) $r[] = ['id' => $c['id'], 'title' => $c['category_name'], 'alias' => strtolower(str_replace(' ','_',$c['category_name'])), 'censored' => 0];
    if (empty($r)) $r[] = ['id' => 1, 'title' => 'Live TV', 'alias' => 'live_tv', 'censored' => 0];
    echo json_encode(['js' => $r]);
    exit;
}

// All Channels
if ($type === 'itv' && $action === 'get_all_channels') {
    $genre = $_GET['genre'] ?? '*';
    $page = (int)($_GET['p'] ?? 0);
    $q = "SELECT * FROM streams WHERE type=1" . ($genre !== '*' ? " AND category_id=".(int)$genre : "") . " LIMIT 20 OFFSET ".($page*20);
    $streams = $pdo->query($q)->fetchAll();
    $total = $pdo->query("SELECT COUNT(*) as t FROM streams WHERE type=1" . ($genre !== '*' ? " AND category_id=".(int)$genre : ""))->fetch()['t'];
    $data = []; $n = $page*20+1;
    foreach ($streams as $s) {
        if (empty($s['stream_source'])) continue;
        $data[] = ['id'=>$s['id'], 'name'=>$s['stream_display_name'], 'number'=>$n++, 'genre_id'=>$s['category_id']??1,
            'cmd'=>'ffmpeg '.$s['stream_source'], 'logo'=>$s['stream_icon']??'', 'censored'=>0, 'status'=>1, 'fav'=>0];
    }
    echo json_encode(['js' => ['total_items'=>(int)$total, 'max_page_items'=>20, 'data'=>$data]]);
    exit;
}

// Create link
if (($type === 'itv' || $type === 'vod') && $action === 'create_link') {
    $cmd = str_replace('ffmpeg ', '', $_GET['cmd'] ?? '');
    echo json_encode(['js' => ['cmd' => $cmd]]);
    exit;
}

// VOD Categories
if ($type === 'vod' && $action === 'get_categories') {
    $cats = $pdo->query("SELECT * FROM stream_categories WHERE category_type='movie' ORDER BY cat_order")->fetchAll();
    $r = [];
    foreach ($cats as $c) $r[] = ['id' => (string)$c['id'], 'title' => $c['category_name'], 'censored' => 0];
    echo json_encode(['js' => $r]);
    exit;
}

// VOD List
if ($type === 'vod' && $action === 'get_ordered_list') {
    $cat = $_GET['category'] ?? '*';
    $page = (int)($_GET['p'] ?? 0);
    $q = "SELECT * FROM streams WHERE type=2" . ($cat !== '*' ? " AND category_id=".(int)$cat : "") . " LIMIT 14 OFFSET ".($page*14);
    $movies = $pdo->query($q)->fetchAll();
    $total = $pdo->query("SELECT COUNT(*) as t FROM streams WHERE type=2" . ($cat !== '*' ? " AND category_id=".(int)$cat : ""))->fetch()['t'];
    $data = [];
    foreach ($movies as $m) {
        $data[] = ['id'=>$m['id'], 'name'=>$m['stream_display_name'], 'pic'=>$m['stream_icon']??'',
            'cat_id'=>(string)($m['category_id']??''), 'cmd'=>$m['stream_source']?'ffmpeg '.$m['stream_source']:'', 'censored'=>0, 'fav'=>0];
    }
    echo json_encode(['js' => ['total_items'=>(int)$total, 'max_page_items'=>14, 'data'=>$data]]);
    exit;
}

echo json_encode(['js' => ['error' => 'Unknown action']]);
