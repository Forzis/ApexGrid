<?php
declare(strict_types=1);

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'db.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'f1_api.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function jsonOut(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function requireAuthUser(PDO $pdo): array
{
    $user = getUserByToken($pdo, getBearerToken());
    if (!$user) {
        jsonOut(['error' => 'unauthorized'], 401);
    }
    return $user;
}

function buildDailyQuizSessionPayload(PDO $pdo, int $userId): array
{
    $today = gmdate('Y-m-d');
    $stmt = $pdo->prepare('SELECT * FROM quiz_sessions WHERE user_id = :uid AND quiz_date = :d LIMIT 1');
    $stmt->execute([':uid' => $userId, ':d' => $today]);
    $session = $stmt->fetch();

    if (!$session) {
        // Pick 3 easy, 3 medium, 3 hard = 9 progressive questions
        $pickTier = function (string $diff, int $count) use ($pdo): array {
            $s = $pdo->prepare('SELECT id FROM quiz_questions WHERE difficulty = :diff ORDER BY RANDOM() LIMIT :lim');
            $s->bindValue(':diff', $diff, PDO::PARAM_STR);
            $s->bindValue(':lim', $count, PDO::PARAM_INT);
            $s->execute();
            return array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN));
        };
        $ids = array_merge($pickTier('easy', 3), $pickTier('medium', 3), $pickTier('hard', 3));
        if (count($ids) < 9) {
            $extra = array_map('intval', $pdo->query('SELECT id FROM quiz_questions ORDER BY RANDOM() LIMIT 9')->fetchAll(PDO::FETCH_COLUMN));
            foreach ($extra as $eid) {
                if (!in_array($eid, $ids, true) && count($ids) < 9) $ids[] = $eid;
            }
        }

        $pdo->prepare(
            'INSERT INTO quiz_sessions (user_id, quiz_date, question_ids_json, answers_json, completed, total_reward, created_at)
             VALUES (:uid, :d, :qids, "[]", 0, 0, :now)'
        )->execute([
            ':uid' => $userId,
            ':d' => $today,
            ':qids' => json_encode($ids),
            ':now' => gmdate('c'),
        ]);

        $stmt->execute([':uid' => $userId, ':d' => $today]);
        $session = $stmt->fetch();
    }

    $questionIds = json_decode($session['question_ids_json'], true) ?: [];
    $answers = json_decode($session['answers_json'], true) ?: [];
    $totalQuestions = count($questionIds);
    $answeredCount = count($answers);
    $completed = (int)$session['completed'] === 1 || $answeredCount >= $totalQuestions;

    $currentQuestion = null;
    if (!$completed && isset($questionIds[$answeredCount])) {
        $qStmt = $pdo->prepare('SELECT * FROM quiz_questions WHERE id = :id');
        $qStmt->execute([':id' => (int)$questionIds[$answeredCount]]);
        $q = $qStmt->fetch();
        if ($q) {
            $currentQuestion = [
                'id' => (int)$q['id'],
                'step' => $answeredCount + 1,
                'reward' => getQuizStepReward($answeredCount),
                'year' => (int)$q['year'],
                'difficulty' => $q['difficulty'],
                'question_ru' => $q['question_ru'],
                'question_en' => $q['question_en'],
                'options_ru' => json_decode($q['options_ru'], true),
                'options_en' => json_decode($q['options_en'], true),
            ];
        }
    }

    $correctCount = 0;
    foreach ($answers as $a) {
        if (!empty($a['is_correct'])) $correctCount++;
    }

    return [
        'date' => $today,
        'totalQuestions' => $totalQuestions,
        'answeredCount' => $answeredCount,
        'correctCount' => $correctCount,
        'completed' => $completed,
        'totalReward' => (int)$session['total_reward'],
        'maxPossibleReward' => 345,
        'answers' => $answers,
        'currentQuestion' => $currentQuestion,
    ];
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

try {
    $pdo = getDb();
} catch (Throwable $e) {
    jsonOut(['error' => 'Database error: ' . $e->getMessage()], 500);
}

// Health
if ($uriPath === '/api/health' && $method === 'GET') {
    jsonOut([
        'ok' => true,
        'php' => PHP_VERSION,
        'sqlite' => true,
        'time' => gmdate('c'),
    ]);
}

// =========================================================================
// Auth Routes (Guest device binding + Email registration / login)
// =========================================================================

if ($uriPath === '/api/auth/guest' && $method === 'POST') {
    $body = readJsonBody();
    $deviceId = trim((string)($body['device_id'] ?? ''));
    if (strlen($deviceId) < 8 || strlen($deviceId) > 128) {
        jsonOut(['error' => 'invalid_device_id'], 400);
    }

    $stmt = $pdo->prepare('SELECT * FROM users WHERE device_id = :did LIMIT 1');
    $stmt->execute([':did' => $deviceId]);
    $user = $stmt->fetch();

    if (!$user) {
        $now = gmdate('c');
        $prefLang = (($body['lang'] ?? 'ru') === 'en') ? 'en' : 'ru';
        $prefTheme = (($body['theme'] ?? 'dark') === 'light') ? 'light' : 'dark';
        $name = trim((string)($body['username'] ?? ''));
        if ($name === '') $name = $prefLang === 'en' ? 'Guest' : 'Гость';
        $pdo->prepare(
            'INSERT INTO users (auth_type, device_id, username, balance, theme, lang, sound_enabled, created_at, updated_at)
             VALUES ("guest", :did, :uname, 1000, :theme, :lang, 1, :now, :now)'
        )->execute([
            ':did' => $deviceId,
            ':uname' => mb_substr($name, 0, 32),
            ':theme' => $prefTheme,
            ':lang' => $prefLang,
            ':now' => $now,
        ]);

        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO transactions (user_id, amount, reason_ru, reason_en, kind, created_at)
             VALUES (:uid, 1000, "Стартовый баланс", "Welcome balance", "bonus", :now)'
        )->execute([':uid' => $uid, ':now' => $now]);

        $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute([':id' => $uid]);
        $user = $stmt->fetch();
    }

    $token = createAuthToken($pdo, (int)$user['id']);
    jsonOut([
        'token' => $token,
        'user' => sanitizeUserForClient($user),
        'transactions' => getUserTransactions($pdo, (int)$user['id']),
    ]);
}

if ($uriPath === '/api/auth/register' && $method === 'POST') {
    $body = readJsonBody();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');
    $username = trim((string)($body['username'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        jsonOut(['error' => 'invalid_email'], 400);
    }
    if (strlen($password) < 6) {
        jsonOut(['error' => 'password_too_short'], 400);
    }
    if ($username === '') {
        $username = explode('@', $email)[0];
    }
    $username = mb_substr($username, 0, 32);

    $exists = $pdo->prepare('SELECT id FROM users WHERE email = :em LIMIT 1');
    $exists->execute([':em' => $email]);
    if ($exists->fetch()) {
        jsonOut(['error' => 'email_already_registered'], 409);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $now = gmdate('c');

    // If caller is currently logged in as a guest, upgrade their guest account to email keeping balance & bets
    $currentGuest = getUserByToken($pdo, getBearerToken());
    if ($currentGuest && $currentGuest['auth_type'] === 'guest') {
        $uid = (int)$currentGuest['id'];
        $pdo->prepare(
            'UPDATE users SET auth_type = "email", email = :em, password_hash = :ph, username = :un, updated_at = :now WHERE id = :id'
        )->execute([':em' => $email, ':ph' => $hash, ':un' => $username, ':now' => $now, ':id' => $uid]);
        $token = getBearerToken() ?: createAuthToken($pdo, $uid);
    } else {
        $prefLang = (($body['lang'] ?? 'ru') === 'en') ? 'en' : 'ru';
        $prefTheme = (($body['theme'] ?? 'dark') === 'light') ? 'light' : 'dark';
        $pdo->prepare(
            'INSERT INTO users (auth_type, email, password_hash, username, balance, theme, lang, sound_enabled, created_at, updated_at)
             VALUES ("email", :em, :ph, :un, 1000, :theme, :lang, 1, :now, :now)'
        )->execute([
            ':em' => $email,
            ':ph' => $hash,
            ':un' => $username,
            ':theme' => $prefTheme,
            ':lang' => $prefLang,
            ':now' => $now,
        ]);

        $uid = (int)$pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO transactions (user_id, amount, reason_ru, reason_en, kind, created_at)
             VALUES (:uid, 1000, "Стартовый баланс", "Welcome balance", "bonus", :now)'
        )->execute([':uid' => $uid, ':now' => $now]);
        $token = createAuthToken($pdo, $uid);
    }

    $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
    $uStmt->execute([':id' => $uid]);
    $user = $uStmt->fetch();

    jsonOut([
        'token' => $token,
        'user' => sanitizeUserForClient($user),
        'transactions' => getUserTransactions($pdo, $uid),
    ]);
}

if ($uriPath === '/api/auth/login' && $method === 'POST') {
    $body = readJsonBody();
    $email = strtolower(trim((string)($body['email'] ?? '')));
    $password = (string)($body['password'] ?? '');

    $stmt = $pdo->prepare('SELECT * FROM users WHERE email = :em LIMIT 1');
    $stmt->execute([':em' => $email]);
    $user = $stmt->fetch();

    if (!$user || !$user['password_hash'] || !password_verify($password, (string)$user['password_hash'])) {
        jsonOut(['error' => 'invalid_credentials'], 401);
    }

    $token = createAuthToken($pdo, (int)$user['id']);
    jsonOut([
        'token' => $token,
        'user' => sanitizeUserForClient($user),
        'transactions' => getUserTransactions($pdo, (int)$user['id']),
    ]);
}

if ($uriPath === '/api/auth/logout' && $method === 'POST') {
    $token = getBearerToken();
    if ($token) {
        $pdo->prepare('DELETE FROM auth_tokens WHERE token = :t')->execute([':t' => $token]);
    }
    jsonOut(['ok' => true]);
}

if ($uriPath === '/api/auth/me' && $method === 'GET') {
    $user = requireAuthUser($pdo);
    jsonOut([
        'user' => sanitizeUserForClient($user),
        'transactions' => getUserTransactions($pdo, (int)$user['id']),
    ]);
}

// =========================================================================
// Profile GET / PATCH (Authenticated)
// =========================================================================

if ($uriPath === '/api/profile' && $method === 'GET') {
    $user = requireAuthUser($pdo);
    jsonOut([
        'profile' => sanitizeUserForClient($user),
        'transactions' => getUserTransactions($pdo, (int)$user['id']),
    ]);
}

if ($uriPath === '/api/profile' && $method === 'PATCH') {
    $user = requireAuthUser($pdo);
    $uid = (int)$user['id'];
    $body = readJsonBody();

    $theme = isset($body['theme']) && in_array($body['theme'], ['dark', 'light'], true) ? $body['theme'] : $user['theme'];
    $lang = isset($body['lang']) && in_array($body['lang'], ['ru', 'en'], true) ? $body['lang'] : $user['lang'];
    $sound = isset($body['sound_enabled']) ? ((int)(bool)$body['sound_enabled']) : (int)$user['sound_enabled'];
    $username = isset($body['username']) && trim((string)$body['username']) !== '' ? mb_substr(trim((string)$body['username']), 0, 32) : $user['username'];

    $favTeamId = array_key_exists('favorite_team_id', $body) ? $body['favorite_team_id'] : $user['favorite_team_id'];
    $favTeamName = array_key_exists('favorite_team_name', $body) ? $body['favorite_team_name'] : $user['favorite_team_name'];
    $favTeamColor = array_key_exists('favorite_team_color', $body) ? $body['favorite_team_color'] : $user['favorite_team_color'];
    $favDriverId = array_key_exists('favorite_driver_id', $body) ? $body['favorite_driver_id'] : $user['favorite_driver_id'];
    $favDriverName = array_key_exists('favorite_driver_name', $body) ? $body['favorite_driver_name'] : $user['favorite_driver_name'];
    $favDriverNum = array_key_exists('favorite_driver_number', $body) ? $body['favorite_driver_number'] : $user['favorite_driver_number'];
    $favDriverPhoto = array_key_exists('favorite_driver_photo', $body) ? $body['favorite_driver_photo'] : $user['favorite_driver_photo'];

    // Server-side guard: selected driver must belong to selected team
    if ($favTeamId && $favDriverId) {
        $ov = getOverviewData($pdo);
        $matchedDriver = null;
        foreach ($ov['driverStandings'] as $d) {
            if ($d['driverId'] === $favDriverId) {
                $matchedDriver = $d;
                break;
            }
        }
        if ($matchedDriver && $matchedDriver['constructorId'] !== $favTeamId) {
            jsonOut(['error' => 'driver_not_in_selected_team'], 400);
        }
    }

    $pdo->prepare(
        'UPDATE users SET
          username = :username,
          theme = :theme,
          lang = :lang,
          sound_enabled = :sound,
          favorite_driver_id = :fd_id,
          favorite_driver_name = :fd_name,
          favorite_driver_number = :fd_num,
          favorite_driver_photo = :fd_photo,
          favorite_team_id = :ft_id,
          favorite_team_name = :ft_name,
          favorite_team_color = :ft_color,
          updated_at = :now
         WHERE id = :uid'
    )->execute([
        ':username' => $username,
        ':theme' => $theme,
        ':lang' => $lang,
        ':sound' => $sound,
        ':fd_id' => $favDriverId,
        ':fd_name' => $favDriverName,
        ':fd_num' => $favDriverNum,
        ':fd_photo' => $favDriverPhoto,
        ':ft_id' => $favTeamId,
        ':ft_name' => $favTeamName,
        ':ft_color' => $favTeamColor,
        ':now' => gmdate('c'),
        ':uid' => $uid,
    ]);

    $uStmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
    $uStmt->execute([':id' => $uid]);
    $updated = $uStmt->fetch();
    jsonOut([
        'profile' => sanitizeUserForClient($updated),
        'transactions' => getUserTransactions($pdo, $uid),
    ]);
}

// =========================================================================
// Public F1 Data Routes
// =========================================================================

if ($uriPath === '/api/f1/overview' && $method === 'GET') {
    jsonOut(getOverviewData($pdo));
}

if (preg_match('#^/api/f1/results/(\d+)$#', $uriPath, $m) && $method === 'GET') {
    $season = isset($_GET['season']) && $_GET['season'] !== '' ? (int)$_GET['season'] : null;
    jsonOut(getRaceResults($pdo, (int)$m[1], $season));
}

if ($uriPath === '/api/f1/sessions' && $method === 'GET') {
    jsonOut(['sessions' => getAvailableSessions($pdo)]);
}

if ($uriPath === '/api/f1/live' && $method === 'GET') {
    $sk = isset($_GET['session_key']) && $_GET['session_key'] !== '' ? (int)$_GET['session_key'] : null;
    $forceSignalR = ($_GET['source'] ?? '') === 'signalr';
    jsonOut(getLiveSessionBundle($pdo, $sk, $forceSignalR));
}

// Same-origin Team Radio MP3 proxy with disk cache + HTTP 206 Range support for Chrome <audio>
if ($uriPath === '/api/f1/radio-audio' && $method === 'GET') {
    $url = trim((string)($_GET['url'] ?? ''));
    if (!preg_match('#^https://livetiming\.formula1\.com/static/.+\.mp3$#i', $url)) {
        jsonOut(['error' => 'invalid_audio_url'], 400);
    }

    $cacheDir = dirname(__DIR__) . '/db/radio_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0775, true);
    }
    $cacheFile = $cacheDir . '/' . sha1($url) . '.mp3';

    $audioData = null;
    if (is_file($cacheFile) && filesize($cacheFile) > 512) {
        $audioData = @file_get_contents($cacheFile);
    }

    if (!is_string($audioData) || $audioData === '') {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_USERAGENT => 'F1FanApp/1.0',
            ];
            if (defined('CURLSSLOPT_NATIVE_CA')) {
                $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
            }
            curl_setopt_array($ch, $opts);
            $audioData = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($audioData === false || $code === 0) {
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                $audioData = curl_exec($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            }
            curl_close($ch);
            if ($code < 200 || $code >= 300) {
                $audioData = false;
            }
        }
        if (is_string($audioData) && strlen($audioData) > 512) {
            @file_put_contents($cacheFile, $audioData);
        }
    }

    if (!is_string($audioData) || $audioData === '') {
        jsonOut(['error' => 'audio_fetch_failed'], 502);
    }

    $totalLen = strlen($audioData);
    header('Content-Type: audio/mpeg');
    header('Accept-Ranges: bytes');
    header('Cache-Control: public, max-age=86400');

    $rangeHeader = trim((string)($_SERVER['HTTP_RANGE'] ?? ''));
    if ($rangeHeader !== '' && preg_match('/^bytes=(\d*)-(\d*)$/i', $rangeHeader, $m)) {
        $start = $m[1] !== '' ? (int)$m[1] : 0;
        $end = $m[2] !== '' ? (int)$m[2] : ($totalLen - 1);
        if ($m[1] === '' && $m[2] !== '') {
            $suffix = (int)$m[2];
            $start = max(0, $totalLen - $suffix);
            $end = $totalLen - 1;
        }
        $end = min($end, $totalLen - 1);
        if ($start > $end || $start >= $totalLen) {
            http_response_code(416);
            header("Content-Range: bytes */{$totalLen}");
            exit;
        }
        $chunkLen = $end - $start + 1;
        http_response_code(206);
        header("Content-Range: bytes {$start}-{$end}/{$totalLen}");
        header('Content-Length: ' . $chunkLen);
        echo substr($audioData, $start, $chunkLen);
        exit;
    }

    header('Content-Length: ' . $totalLen);
    echo $audioData;
    exit;
}

// =========================================================================
// 9-Question Daily Quiz (Authenticated)
// =========================================================================

if ($uriPath === '/api/quiz/session' && $method === 'GET') {
    $user = requireAuthUser($pdo);
    $payload = buildDailyQuizSessionPayload($pdo, (int)$user['id']);
    $payload['balance'] = (int)$user['balance'];
    jsonOut($payload);
}

if ($uriPath === '/api/quiz/answer' && $method === 'POST') {
    $user = requireAuthUser($pdo);
    $uid = (int)$user['id'];
    $body = readJsonBody();
    $qid = (int)($body['question_id'] ?? 0);
    $selectedIdx = (int)($body['selected_index'] ?? -1);
    $today = gmdate('Y-m-d');

    $sStmt = $pdo->prepare('SELECT * FROM quiz_sessions WHERE user_id = :uid AND quiz_date = :d LIMIT 1');
    $sStmt->execute([':uid' => $uid, ':d' => $today]);
    $session = $sStmt->fetch();
    if (!$session) {
        jsonOut(['error' => 'session_not_found'], 404);
    }

    $questionIds = json_decode($session['question_ids_json'], true) ?: [];
    $answers = json_decode($session['answers_json'], true) ?: [];
    $stepIdx = count($answers);

    if ((int)$session['completed'] === 1 || $stepIdx >= count($questionIds)) {
        jsonOut(['error' => 'quiz_already_completed'], 409);
    }
    if ((int)$questionIds[$stepIdx] !== $qid) {
        jsonOut(['error' => 'question_mismatch'], 409);
    }

    $qStmt = $pdo->prepare('SELECT * FROM quiz_questions WHERE id = :id');
    $qStmt->execute([':id' => $qid]);
    $q = $qStmt->fetch();
    if (!$q) {
        jsonOut(['error' => 'question_not_found'], 404);
    }

    $isCorrect = $selectedIdx === (int)$q['correct_index'];
    $reward = $isCorrect ? getQuizStepReward($stepIdx) : 0;

    if ($reward > 0) {
        recordUserTransaction(
            $pdo,
            $uid,
            $reward,
            'Викторина дня',
            'Daily quiz',
            'quiz_win',
            "quiz:{$today}"
        );
    }

    $answers[] = [
        'question_id' => $qid,
        'step' => $stepIdx + 1,
        'selected_index' => $selectedIdx,
        'correct_index' => (int)$q['correct_index'],
        'is_correct' => $isCorrect,
        'reward' => $reward,
    ];

    $newTotalReward = (int)$session['total_reward'] + $reward;
    $nowCompleted = count($answers) >= count($questionIds) ? 1 : 0;

    $pdo->prepare(
        'UPDATE quiz_sessions SET answers_json = :ans, total_reward = :tr, completed = :comp WHERE id = :id'
    )->execute([
        ':ans' => json_encode($answers, JSON_UNESCAPED_UNICODE),
        ':tr' => $newTotalReward,
        ':comp' => $nowCompleted,
        ':id' => (int)$session['id'],
    ]);

    $balStmt = $pdo->prepare('SELECT balance FROM users WHERE id = :id');
    $balStmt->execute([':id' => $uid]);
    $newBalance = (int)$balStmt->fetchColumn();

    jsonOut([
        'is_correct' => $isCorrect,
        'correct_index' => (int)$q['correct_index'],
        'reward' => $reward,
        'explanation_ru' => $q['explanation_ru'],
        'explanation_en' => $q['explanation_en'],
        'balance' => $newBalance,
        'session' => buildDailyQuizSessionPayload($pdo, $uid),
    ]);
}

// =========================================================================
// Predictions (Strict Single-Event Window Logic)
// =========================================================================

if ($uriPath === '/api/predictions' && $method === 'GET') {
    $user = requireAuthUser($pdo);
    $uid = (int)$user['id'];
    $overview = getOverviewData($pdo);
    $activeEvent = $overview['activeEvent'];
    $eventStatus = $overview['eventStatus'];

    // Automatically freeze any open bets once the active event has started
    if ($eventStatus === 'locked' && $activeEvent) {
        $pdo->prepare('UPDATE predictions SET status = "locked" WHERE user_id = :uid AND event_key = :ek AND status = "open"')
            ->execute([':uid' => $uid, ':ek' => $activeEvent['eventKey']]);
    }

    $stmt = $pdo->prepare('SELECT * FROM predictions WHERE user_id = :uid ORDER BY id DESC LIMIT 40');
    $stmt->execute([':uid' => $uid]);
    $preds = $stmt->fetchAll();

    jsonOut([
        'activeEvent' => $activeEvent,
        'lastCompletedEvent' => $overview['lastCompletedEvent'],
        'eventStatus' => $eventStatus,
        'predictions' => $preds,
    ]);
}

if ($uriPath === '/api/predictions' && $method === 'POST') {
    $user = requireAuthUser($pdo);
    $uid = (int)$user['id'];
    $body = readJsonBody();

    $overview = getOverviewData($pdo);
    $activeEvent = $overview['activeEvent'];
    $eventStatus = $overview['eventStatus'];

    if (!$activeEvent || $eventStatus !== 'open') {
        $errCode = $eventStatus === 'too_early' ? 'prediction_too_early' : 'event_window_closed';
        jsonOut(['error' => $errCode, 'opensAtDate' => $activeEvent['opensAtDate'] ?? null], 409);
    }

    $eventKey = trim((string)($body['event_key'] ?? ''));
    if ($eventKey !== $activeEvent['eventKey']) {
        jsonOut(['error' => 'invalid_event_window'], 409);
    }

    $allowedMarkets = $activeEvent['eventType'] === 'qualifying'
        ? ['pole', 'top3', 'q3']
        : ['winner', 'podium', 'fastest_lap'];

    $market = (string)($body['market'] ?? '');
    $driverId = trim((string)($body['driver_id'] ?? ''));
    $stake = (int)($body['stake'] ?? 0);

    if (!in_array($market, $allowedMarkets, true) || $driverId === '' || $stake < 10) {
        jsonOut(['error' => 'invalid_prediction_payload'], 400);
    }

    // Lookup authoritative driver & odds on server so odds cannot be tampered
    $drv = null;
    foreach ($overview['driverStandings'] as $d) {
        if ($d['driverId'] === $driverId) {
            $drv = $d;
            break;
        }
    }
    if (!$drv) {
        jsonOut(['error' => 'driver_not_found'], 404);
    }

    if ((int)$user['balance'] < $stake) {
        jsonOut(['error' => 'insufficient_balance'], 400);
    }

    $odds = (float)($drv['odds'][$market] ?? 2.0);
    $potential = (int)round($stake * $odds);
    $eventRu = $activeEvent['eventType'] === 'qualifying' ? 'Квалификация' : 'Гонка';
    $eventEn = $activeEvent['eventType'] === 'qualifying' ? 'Qualifying' : 'Race';

    $newBalance = recordUserTransaction(
        $pdo,
        $uid,
        -$stake,
        "Прогнозы · {$activeEvent['raceName']}",
        "Predictions · {$activeEvent['raceName']}",
        'prediction_stake',
        "pred:{$activeEvent['eventKey']}"
    );

    $pdo->prepare(
        'INSERT INTO predictions (user_id, event_key, event_type, race_round, race_name, market, driver_id, driver_name, team_color, odds, stake, potential_payout, status, created_at)
         VALUES (:uid, :ek, :et, :r, :rn, :m, :did, :dn, :tc, :odds, :stake, :pot, "open", :now)'
    )->execute([
        ':uid' => $uid,
        ':ek' => $activeEvent['eventKey'],
        ':et' => $activeEvent['eventType'],
        ':r' => (int)$activeEvent['round'],
        ':rn' => $activeEvent['raceName'],
        ':m' => $market,
        ':did' => $drv['driverId'],
        ':dn' => $drv['fullName'],
        ':tc' => $drv['teamColor'],
        ':odds' => $odds,
        ':stake' => $stake,
        ':pot' => $potential,
        ':now' => gmdate('c'),
    ]);

    $stmt = $pdo->prepare('SELECT * FROM predictions WHERE user_id = :uid ORDER BY id DESC LIMIT 40');
    $stmt->execute([':uid' => $uid]);

    jsonOut([
        'ok' => true,
        'balance' => $newBalance,
        'predictions' => $stmt->fetchAll(),
    ]);
}

// =========================================================================
// Driver of the Day (Authenticated)
// =========================================================================

if ($uriPath === '/api/dotd' && $method === 'GET') {
    $user = requireAuthUser($pdo);
    $sk = (int)($_GET['session_key'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM dotd_votes WHERE user_id = :uid AND session_key = :sk');
    $stmt->execute([':uid' => (int)$user['id'], ':sk' => $sk]);
    $vote = $stmt->fetch();
    jsonOut([
        'session_key' => $sk,
        'vote' => $vote ?: null,
    ]);
}

if ($uriPath === '/api/dotd' && $method === 'POST') {
    $user = requireAuthUser($pdo);
    $uid = (int)$user['id'];
    $body = readJsonBody();
    $sk = (int)($body['session_key'] ?? 0);
    $driverNum = (int)($body['driver_number'] ?? 0);
    $driverName = trim((string)($body['driver_name'] ?? ''));

    if ($sk <= 0 || $driverNum <= 0 || $driverName === '') {
        jsonOut(['error' => 'invalid_dotd_payload'], 400);
    }

    // Open during final 10 laps of a live race OR post-race for the latest finished GP
    $liveStatus = detectLiveRaceStatus($pdo);
    if ($liveStatus['isLive']) {
        $currentLap = (int)($body['current_lap'] ?? 0);
        $totalLaps = (int)($body['total_laps'] ?? 58);
        $windowStart = max(1, $totalLaps - 10);
        if ($currentLap < $windowStart) {
            jsonOut(['error' => 'dotd_window_closed', 'opensAtLap' => $windowStart], 403);
        }
    }

    $existsStmt = $pdo->prepare('SELECT * FROM dotd_votes WHERE user_id = :uid AND session_key = :sk');
    $existsStmt->execute([':uid' => $uid, ':sk' => $sk]);
    $alreadyVoted = (bool)$existsStmt->fetch();

    $pdo->prepare(
        'INSERT INTO dotd_votes (user_id, session_key, driver_number, driver_name, voted_at)
         VALUES (:uid, :sk, :num, :name, :at)
         ON CONFLICT(user_id, session_key) DO UPDATE SET driver_number = excluded.driver_number, driver_name = excluded.driver_name, voted_at = excluded.voted_at'
    )->execute([
        ':uid' => $uid,
        ':sk' => $sk,
        ':num' => $driverNum,
        ':name' => $driverName,
        ':at' => gmdate('c'),
    ]);

    $reward = 0;
    if (!$alreadyVoted) {
        $reward = 25;
        recordUserTransaction($pdo, $uid, $reward, 'Гонщик дня', 'Driver of the Day', 'dotd', "dotd:{$sk}");
    }

    $balStmt = $pdo->prepare('SELECT balance FROM users WHERE id = :id');
    $balStmt->execute([':id' => $uid]);
    $newBalance = (int)$balStmt->fetchColumn();

    $vStmt = $pdo->prepare('SELECT * FROM dotd_votes WHERE user_id = :uid AND session_key = :sk');
    $vStmt->execute([':uid' => $uid, ':sk' => $sk]);

    jsonOut([
        'ok' => true,
        'reward' => $reward,
        'balance' => $newBalance,
        'vote' => $vStmt->fetch(),
    ]);
}

jsonOut(['error' => 'Not found', 'path' => $uriPath], 404);
