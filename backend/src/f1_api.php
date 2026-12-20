<?php
declare(strict_types=1);

require_once __DIR__ . '/f1_livetiming.php';

function fetchJsonCached(PDO $pdo, string $cacheKey, string $url, int $ttlSeconds = 3600, array $extraHeaders = []): ?array
{
    $now = time();
    $stmt = $pdo->prepare('SELECT payload, fetched_at, ttl_seconds FROM api_cache WHERE cache_key = :k');
    $stmt->execute([':k' => $cacheKey]);
    $row = $stmt->fetch();

    if ($row && ($now - (int)$row['fetched_at']) < (int)$row['ttl_seconds']) {
        $decoded = json_decode($row['payload'], true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    $fresh = httpGetJson($url, $extraHeaders);
    if (is_array($fresh)) {
        // Never cache empty API responses for 12-24h (e.g. session just started or results not posted yet)
        $effectiveTtl = (count($fresh) === 0 && $ttlSeconds > 300) ? 300 : $ttlSeconds;
        $encoded = json_encode($fresh, JSON_UNESCAPED_UNICODE);
        if ($encoded !== false) {
            $upsert = $pdo->prepare(
                'INSERT INTO api_cache (cache_key, payload, fetched_at, ttl_seconds)
                 VALUES (:k, :p, :f, :t)
                 ON CONFLICT(cache_key) DO UPDATE SET payload = excluded.payload, fetched_at = excluded.fetched_at, ttl_seconds = excluded.ttl_seconds'
            );
            $upsert->execute([
                ':k' => $cacheKey,
                ':p' => $encoded,
                ':f' => $now,
                ':t' => $effectiveTtl,
            ]);
        }
        return $fresh;
    }

    if ($row) {
        $decoded = json_decode($row['payload'], true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return null;
}

function httpGetJson(string $url, array $extraHeaders = []): ?array
{
    $headers = array_merge([
        'Accept: application/json',
        'User-Agent: F1FanApp/1.0',
    ], $extraHeaders);

    $openF1Key = getenv('OPENF1_API_KEY') ?: '';
    if ($openF1Key !== '' && str_contains($url, 'api.openf1.org')) {
        $headers[] = 'Authorization: Bearer ' . $openF1Key;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 22,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_USERAGENT => 'F1FanApp/1.0',
        ];
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($raw === false || $status === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $raw = curl_exec($ch);
            $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        curl_close($ch);

        if ($raw !== false && $status >= 200 && $status < 300) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return null;
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 22,
            'header' => implode("\r\n", $headers) . "\r\n",
        ],
    ]);
    $raw = @file_get_contents($url, false, $ctx);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

function parseIsoSeconds(?string $iso): float
{
    if (!$iso) return 0.0;
    try {
        $dt = new DateTimeImmutable($iso);
        return (float)$dt->format('U.u');
    } catch (Throwable) {
        return (float)(strtotime($iso) ?: 0);
    }
}

function getTeamColorMap(): array
{
    return [
        'mercedes' => '#27F4D2',
        'ferrari' => '#E8002D',
        'mclaren' => '#FF8000',
        'red_bull' => '#3671C6',
        'aston_martin' => '#229971',
        'alpine' => '#FF87BC',
        'haas' => '#B6BABD',
        'rb' => '#6692FF',
        'racing_bulls' => '#6692FF',
        'williams' => '#1868DB',
        'audi' => '#F50537',
        'sauber' => '#52E252',
        'cadillac' => '#D4AF37',
    ];
}

function resolveTeamColor(?string $constructorId, ?string $name = null): string
{
    $map = getTeamColorMap();
    $cid = strtolower((string)$constructorId);
    if (isset($map[$cid])) {
        return $map[$cid];
    }
    $n = strtolower((string)$name);
    foreach ($map as $key => $hex) {
        if (str_contains($n, str_replace('_', ' ', $key)) || str_contains($n, $key)) {
            return $hex;
        }
    }
    return '#E10600';
}

function translateRaceControlToRu(string $msg): string
{
    $trimmed = trim($msg);
    $upper = strtoupper($trimmed);

    if (preg_match('/^DOUBLE YELLOW IN TRACK SECTOR (\d+)/', $upper, $m)) {
        return "Двойные жёлтые флаги в секторе {$m[1]}";
    }
    if (preg_match('/^YELLOW IN TRACK SECTOR (\d+)/', $upper, $m)) {
        return "Жёлтые флаги в секторе {$m[1]}";
    }
    if (preg_match('/^CLEAR IN TRACK SECTOR (\d+)/', $upper, $m)) {
        return "Трасса чиста в секторе {$m[1]}";
    }
    if (str_contains($upper, 'GREEN LIGHT - PIT EXIT OPEN')) {
        return 'Зелёный свет — выезд с пит-лейн открыт';
    }
    if (str_contains($upper, 'CHEQUERED FLAG')) {
        return 'Клетчатый флаг — финиш гонки';
    }
    if (str_contains($upper, 'VIRTUAL SAFETY CAR DEPLOYED') || str_contains($upper, 'VSC DEPLOYED')) {
        return 'Виртуальный автомобиль безопасности';
    }
    if (str_contains($upper, 'VIRTUAL SAFETY CAR ENDING') || str_contains($upper, 'VSC ENDING')) {
        return 'Завершение режима виртуального автомобиля безопасности';
    }
    if (str_contains($upper, 'SAFETY CAR DEPLOYED')) {
        return 'На трассе автомобиль безопасности';
    }
    if (str_contains($upper, 'SAFETY CAR IN THIS LAP')) {
        return 'Автомобиль безопасности уходит в боксы';
    }
    if (str_contains($upper, 'SAFETY CAR THROUGH THE PIT LANE')) {
        return 'Автомобиль безопасности следует через пит-лейн';
    }
    if (str_contains($upper, 'SAFETY CAR LIGHTS ON')) {
        return 'Огни автомобиля безопасности включены';
    }
    if (str_contains($upper, 'SAFETY CAR LIGHTS OFF')) {
        return 'Огни автомобиля безопасности выключены — рестарт';
    }
    if (str_contains($upper, 'MEDICAL CAR DEPLOYED')) {
        return 'На трассе медицинский автомобиль';
    }
    if (str_contains($upper, 'RED FLAG')) {
        return 'Красный флаг — заезд остановлен';
    }
    if (str_contains($upper, 'TRACK CLEAR')) {
        return 'Трасса чиста — зелёные флаги';
    }
    if (str_contains($upper, 'YELLOW IN PIT LANE')) {
        return 'Жёлтые флаги на пит-лейн';
    }
    if (str_contains($upper, 'PIT LANE CLEAR')) {
        return 'Пит-лейн чист';
    }
    if (str_contains($upper, 'PIT EXIT CLOSED')) {
        return 'Выезд с пит-лейн закрыт';
    }
    if (str_contains($upper, 'PIT EXIT OPEN')) {
        return 'Выезд с пит-лейн открыт';
    }
    if (str_contains($upper, 'PIT LANE ENTRY CLOSED')) {
        return 'Въезд на пит-лейн закрыт';
    }
    if (str_contains($upper, 'PIT LANE ENTRY OPEN')) {
        return 'Въезд на пит-лейн открыт';
    }
    if (preg_match('/^MARSHALS ON TRACK AT TURN (\d+)/', $upper, $m)) {
        return "Маршалы на трассе в повороте {$m[1]}";
    }
    if (str_contains($upper, 'MARSHALS ON TRACK AT PIT LANE')) {
        return 'Маршалы на пит-лейн';
    }
    if (preg_match('/^RECOVERY VEHICLE ON TRACK AT TURN (\d+)/', $upper, $m)) {
        return "Эвакуатор на трассе в повороте {$m[1]}";
    }
    if (preg_match('/WAVED BLUE FLAG FOR CAR (\d+)(?:\s*\(([A-Z]{3})\))?/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "Синий флаг для {$who}";
    }
    if (preg_match('/^CAR (\d+)(?:\s*\(([A-Z]{3})\))?\s+TIME\s+([\d:\.]+)\s+WILL BE REINSTATED/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "{$who} · время круга {$m[3]} восстановлено";
    }
    if (preg_match('/^CAR (\d+)(?:\s*\(([A-Z]{3})\))?\s+LAP\s+(\d+)\s+WILL BE REINSTATED/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "{$who} · круг {$m[3]} восстановлен";
    }
    if (preg_match('/RISK OF RAIN FOR THE F1 RACE IS (\d+)%/', $upper, $m)) {
        return "Вероятность дождя: {$m[1]}%";
    }
    if ($upper === 'RACE START') {
        return 'Старт гонки';
    }
    if ($upper === 'SESSION STARTED') {
        return 'Сессия началась';
    }
    if ($upper === 'SESSION FINISHED') {
        return 'Сессия завершена';
    }
    if ($upper === 'SESSION ABORTED') {
        return 'Сессия прервана';
    }
    if (str_contains($upper, 'EXTRA FORMATION LAP')) {
        return 'Дополнительный прогревочный круг';
    }
    if (str_contains($upper, 'LOW GRIP')) {
        return 'Низкое сцепление с трассой';
    }
    if (str_contains($upper, 'NORMAL GRIP')) {
        return 'Нормальное сцепление с трассой';
    }
    if (str_contains($upper, 'RESUMPTION ORDER')) {
        return 'Порядок рестарта обновлён';
    }
    if (str_contains($upper, 'PUSH CARS TO FRONT')) {
        return 'Порядок возвращения болидов в круг обновлён';
    }
    if (str_contains($upper, 'ALL PASS HOLDERS MAY ACCESS THE PIT LANE')) {
        return 'Доступ на пит-лейн открыт';
    }
    if (str_contains($upper, 'AWNINGS MAY BE USED')) {
        return 'Разрешены навесы на стартовой решётке';
    }
    if (str_contains($upper, 'DRS ENABLED')) {
        return 'Система DRS разрешена';
    }
    if (str_contains($upper, 'DRS DISABLED')) {
        return 'Система DRS отключена';
    }
    if (str_contains($upper, 'OVERTAKE ENABLED')) {
        return 'Режим обгона разрешён';
    }
    if (str_contains($upper, 'OVERTAKE DISABLED')) {
        return 'Режим обгона отключён';
    }
    if (str_contains($upper, 'SLIPPERY IN TRACK SECTOR') && preg_match('/SECTOR (\d+)/', $upper, $m)) {
        return "Скользкое покрытие в секторе {$m[1]}";
    }
    if (preg_match('/^CAR (\d+)(?:\s*\(([A-Z]{3})\))?\s+TIME\s+([\d:\.]+)\s+DELETED.*TURN\s+(\d+)/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "{$who} · время круга {$m[3]} аннулировано за пределы трассы в повороте {$m[4]}";
    }
    if (preg_match('/^CAR (\d+)(?:\s*\(([A-Z]{3})\))?.*DELETED/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "{$who} · время круга аннулировано за нарушение границ трассы";
    }
    if (preg_match('/(\d+)\s+SECOND TIME PENALTY FOR CAR (\d+)(?:\s*\(([A-Z]{3})\))?/', $upper, $m)) {
        $who = !empty($m[3]) ? $m[3] : "№{$m[2]}";
        return "{$who} · штраф +{$m[1]} сек.";
    }
    if (preg_match('/BLACK AND WHITE FLAG FOR CAR (\d+)(?:\s*\(([A-Z]{3})\))?/', $upper, $m)) {
        $who = !empty($m[2]) ? $m[2] : "№{$m[1]}";
        return "{$who} · чёрно-белый флаг, предупреждение";
    }
    $reasonMap = [
        'FAILING TO FOLLOW RACE DIRECTORS INSTRUCTIONS' => 'нарушение инструкций гоночного директора',
        'FAILING TO FOLLOW RACE DIRECTOR\'S INSTRUCTIONS' => 'нарушение инструкций гоночного директора',
        'CAUSING A COLLISION' => 'провоцирование столкновения',
        'FORCING ANOTHER DRIVER OFF THE TRACK' => 'выдавливание соперника за пределы трассы',
        'LEAVING THE TRACK AND GAINING AN ADVANTAGE' => 'выезд за пределы трассы с получением преимущества',
        'LEAVING THE TRACK WITHOUT A JUSTIFIABLE REASON' => 'выезд за пределы трассы',
        'LEAVING THE TRACK' => 'выезд за пределы трассы',
        'GAINING AN ADVANTAGE' => 'получение преимущества',
        'TRACK LIMITS' => 'нарушение границ трассы',
        'PRACTICE START INFRINGEMENT' => 'нарушение правил тренировочного старта',
        'UNSAFE RELEASE' => 'небезопасный выпуск с пит-стопа',
        'SPEEDING IN THE PIT LANE' => 'превышение скорости на пит-лейн',
        'IMPEDING' => 'блокировка соперника',
        'PIT LANE INFRINGEMENT' => 'нарушение на пит-лейн',
        'STARTING PROCEDURE INFRINGEMENT' => 'нарушение стартовой процедуры',
        'FALSE START' => 'фальстарт',
        'CROSSING THE LINE AT PIT ENTRY' => 'пересечение линии на въезде в боксы',
        'CROSSING THE LINE AT PIT EXIT' => 'пересечение линии на выезде из боксов',
        'WILL BE INVESTIGATED AFTER THE RACE' => 'будет рассмотрен после гонки',
        'UNDER INVESTIGATION' => 'расследуется стюардами',
        'REVIEWED NO FURTHER INVESTIGATION' => 'рассмотрен, без дальнейшего расследования',
        'NO FURTHER INVESTIGATION' => 'без дальнейшего расследования',
        'NO FURTHER ACTION' => 'без последствий',
        'REVIEWED' => 'рассмотрен',
        'NOTED' => 'взят на заметку стюардами',
        'PENALTY SERVED' => 'штраф отбыт',
        'ALL CARS' => 'все болиды',
    ];

    if (str_contains($upper, 'INCIDENT') || str_contains($upper, 'FIA STEWARDS') || str_contains($upper, 'INVESTIGATED') || str_contains($upper, 'NOTED') || str_contains($upper, 'REVIEWED')) {
        $clean = preg_replace('/^FIA STEWARDS:\s*/i', '', $trimmed);
        $clean = preg_replace('/TURN\s+(\d+)\s+INCIDENT INVOLVING CARS?\s+/i', 'Инцидент в повороте $1, болид ', $clean);
        $clean = preg_replace('/INCIDENT INVOLVING CARS?\s+/i', 'Инцидент, болид ', $clean);
        $clean = preg_replace('/\bCAR\s+(\d+)\s*\(([A-Z]{3})\)/i', '№$1 $2', $clean);
        $clean = preg_replace('/\b(\d+)\s*\(([A-Z]{3})\)/', '№$1 $2', $clean);
        $clean = preg_replace('/\bTURN\s+(\d+)/i', 'поворот $1', $clean);
        foreach ($reasonMap as $en => $ru) {
            $clean = str_ireplace($en, $ru, $clean);
        }
        $clean = preg_replace('/\s+AND\s+/i', ' и ', $clean);
        $clean = preg_replace('/\s*-\s*/', ' · ', $clean);
        return trim($clean);
    }
    if (str_contains($upper, 'ROLLING START')) {
        return 'Старт с хода';
    }
    if (str_contains($upper, 'STANDING START')) {
        return 'Старт с места';
    }
    if (str_contains($upper, 'LAPPED CARS MAY NOW OVERTAKE')) {
        return 'Круговым разрешено вернуться в один круг с лидером';
    }
    if (str_contains($upper, 'RACE WILL RESUME')) {
        return 'Заезд возобновляется';
    }
    return $trimmed;
}

/**
 * Dynamically builds an F1 season calendar for ANY year by merging Jolpica-F1 and OpenF1:
 * - Automatically reflects race reschedules, date/time shifts, and cancellations (1h TTL).
 * - Works seamlessly when Jolpica hasn't published next year's schedule yet (e.g. 2027 loaded live from OpenF1).
 * - Filters out Pre-Season Testing so only championship Grand Prix rounds appear.
 */
function fetchDynamicSeasonRaces(PDO $pdo, int $year): array
{
    $jolRaw = fetchJsonCached($pdo, "jolpica_{$year}_schedule", "https://api.jolpi.ca/ergast/f1/{$year}.json?limit=30", 3600);
    $jolRaces = $jolRaw['MRData']['RaceTable']['Races'] ?? [];

    $of1Meetings = fetchJsonCached($pdo, "openf1_{$year}_meetings", "https://api.openf1.org/v1/meetings?year={$year}", 3600) ?? [];
    $of1Sessions = fetchJsonCached($pdo, "openf1_{$year}_all_sessions", "https://api.openf1.org/v1/sessions?year={$year}", 3600) ?? [];

    // Index OpenF1 Qualifying & Race sessions by meeting_key
    $sessionsByMeeting = [];
    foreach ($of1Sessions as $s) {
        if (!is_array($s)) continue;
        $mk = (int)($s['meeting_key'] ?? 0);
        if ($mk <= 0) continue;
        $sName = strtolower((string)($s['session_name'] ?? ''));
        if ($sName === 'qualifying') {
            $sessionsByMeeting[$mk]['qualifying'] = $s;
        } elseif ($sName === 'race') {
            $sessionsByMeeting[$mk]['race'] = $s;
        }
    }

    // Build normalized OpenF1 GP rounds (excluding Testing / Pre-Season)
    $of1Gps = [];
    foreach ($of1Meetings as $m) {
        if (!is_array($m)) continue;
        $mName = trim((string)($m['meeting_name'] ?? ''));
        if ($mName === '' || stripos($mName, 'test') !== false) continue;
        $mk = (int)($m['meeting_key'] ?? 0);
        $raceSess = $sessionsByMeeting[$mk]['race'] ?? null;
        $qualiSess = $sessionsByMeeting[$mk]['qualifying'] ?? null;

        $raceStartIso = (string)($raceSess['date_start'] ?? $m['date_start'] ?? '');
        $raceTs = strtotime($raceStartIso) ?: 0;
        if ($raceTs <= 0) continue;

        $qualiStartIso = (string)($qualiSess['date_start'] ?? '');
        $qualiTs = $qualiStartIso !== '' ? (strtotime($qualiStartIso) ?: 0) : 0;

        $of1Gps[] = [
            'season' => $year,
            'raceName' => $mName,
            'circuitName' => (string)($m['circuit_short_name'] ?? $m['location'] ?? ''),
            'locality' => (string)($m['location'] ?? ''),
            'country' => (string)($m['country_name'] ?? ''),
            'date' => gmdate('Y-m-d', $raceTs),
            'time' => gmdate('H:i:s', $raceTs) . 'Z',
            'startTs' => $raceTs,
            'endTs' => !empty($raceSess['date_end']) ? (strtotime((string)$raceSess['date_end']) ?: ($raceTs + 7200)) : ($raceTs + 7200),
            'qualifyingDate' => $qualiTs > 0 ? gmdate('Y-m-d', $qualiTs) : null,
            'qualifyingTime' => $qualiTs > 0 ? (gmdate('H:i:s', $qualiTs) . 'Z') : null,
            'qualifyingStartTs' => $qualiTs > 0 ? $qualiTs : null,
            'qualifyingEndTs' => ($qualiTs > 0 && !empty($qualiSess['date_end'])) ? (strtotime((string)$qualiSess['date_end']) ?: ($qualiTs + 3600)) : ($qualiTs > 0 ? $qualiTs + 3600 : null),
        ];
    }

    usort($of1Gps, fn($a, $b) => $a['startTs'] <=> $b['startTs']);

    // Case 1: Jolpica has the season -> use Jolpica enriched/synced with latest OpenF1 dates (handles reschedules!)
    if (is_array($jolRaces) && count($jolRaces) > 0) {
        $of1ByKey = [];
        foreach ($of1Gps as $og) {
            $k1 = strtolower(preg_replace('/[^a-z]/', '', $og['raceName']));
            $k2 = strtolower(preg_replace('/[^a-z]/', '', $og['locality']));
            if ($k1 !== '') $of1ByKey[$k1] = $og;
            if ($k2 !== '') $of1ByKey[$k2] = $og;
        }

        $out = [];
        foreach ($jolRaces as $r) {
            $rName = (string)($r['raceName'] ?? 'Grand Prix');
            $loc = (string)($r['Circuit']['Location']['locality'] ?? '');
            $k1 = strtolower(preg_replace('/[^a-z]/', '', $rName));
            $k2 = strtolower(preg_replace('/[^a-z]/', '', $loc));
            $of1Match = $of1ByKey[$k1] ?? $of1ByKey[$k2] ?? null;

            $rDate = (string)($r['date'] ?? '');
            $rTime = (string)($r['time'] ?? '13:00:00Z');
            $rStart = $rDate !== '' ? (strtotime("{$rDate}T{$rTime}") ?: 0) : 0;

            $qDate = $r['Qualifying']['date'] ?? null;
            $qTime = $r['Qualifying']['time'] ?? '14:00:00Z';
            $qStart = $qDate ? (strtotime("{$qDate}T{$qTime}") ?: 0) : 0;

            // If OpenF1 shows a rescheduled future date/time for the same GP, prefer OpenF1's live FIA schedule
            if ($of1Match && $of1Match['startTs'] > 0 && abs($of1Match['startTs'] - $rStart) > 3600) {
                $rDate = $of1Match['date'];
                $rTime = $of1Match['time'];
                $rStart = $of1Match['startTs'];
                if ($of1Match['qualifyingStartTs']) {
                    $qDate = $of1Match['qualifyingDate'];
                    $qTime = $of1Match['qualifyingTime'];
                    $qStart = $of1Match['qualifyingStartTs'];
                }
            }

            $out[] = [
                'season' => (int)($r['season'] ?? $year),
                'round' => (int)($r['round'] ?? 0),
                'raceName' => $rName,
                'circuitName' => (string)($r['Circuit']['circuitName'] ?? ''),
                'locality' => $loc,
                'country' => (string)($r['Circuit']['Location']['country'] ?? ''),
                'date' => $rDate,
                'time' => $rTime,
                'startTs' => $rStart,
                'endTs' => $rStart + 7200,
                'qualifyingDate' => $qDate,
                'qualifyingTime' => $qDate ? $qTime : null,
                'qualifyingStartTs' => $qStart > 0 ? $qStart : null,
                'qualifyingEndTs' => $qStart > 0 ? $qStart + 3600 : null,
            ];
        }
        usort($out, fn($a, $b) => $a['startTs'] <=> $b['startTs']);
        foreach ($out as $i => &$row) {
            $row['round'] = $i + 1;
        }
        unset($row);
        return $out;
    }

    // Case 2: Jolpica hasn't published $year yet -> use OpenF1 official FIA calendar directly!
    $out = [];
    foreach ($of1Gps as $i => $og) {
        $og['round'] = $i + 1;
        $out[] = $og;
    }
    return $out;
}

function buildPredictionEventTimeline(array $allSeasonRaces): array
{
    $now = time();
    $events = [];

    foreach ($allSeasonRaces as $r) {
        $season = (int)($r['season'] ?? (int)gmdate('Y'));
        $round = (int)($r['round'] ?? 0);
        $raceName = (string)($r['raceName'] ?? 'Grand Prix');
        $circuit = (string)($r['circuitName'] ?? '');
        $locality = (string)($r['locality'] ?? '');
        $country = (string)($r['country'] ?? '');

        if (!empty($r['qualifyingStartTs'])) {
            $qStart = (int)$r['qualifyingStartTs'];
            $events[] = [
                'eventKey' => "{$season}-R" . str_pad((string)$round, 2, '0', STR_PAD_LEFT) . '-qualifying',
                'eventType' => 'qualifying',
                'season' => $season,
                'round' => $round,
                'raceName' => $raceName,
                'circuitName' => $circuit,
                'locality' => $locality,
                'country' => $country,
                'date' => (string)($r['qualifyingDate'] ?? gmdate('Y-m-d', $qStart)),
                'time' => (string)($r['qualifyingTime'] ?? gmdate('H:i:s', $qStart) . 'Z'),
                'startTs' => $qStart,
                'endTs' => (int)($r['qualifyingEndTs'] ?? ($qStart + 3600)),
                'startIso' => gmdate('c', $qStart),
            ];
        }

        if (!empty($r['startTs'])) {
            $rStart = (int)$r['startTs'];
            $events[] = [
                'eventKey' => "{$season}-R" . str_pad((string)$round, 2, '0', STR_PAD_LEFT) . '-race',
                'eventType' => 'race',
                'season' => $season,
                'round' => $round,
                'raceName' => $raceName,
                'circuitName' => $circuit,
                'locality' => $locality,
                'country' => $country,
                'date' => (string)($r['date'] ?? gmdate('Y-m-d', $rStart)),
                'time' => (string)($r['time'] ?? gmdate('H:i:s', $rStart) . 'Z'),
                'startTs' => $rStart,
                'endTs' => (int)($r['endTs'] ?? ($rStart + 7200)),
                'startIso' => gmdate('c', $rStart),
            ];
        }
    }

    usort($events, fn($a, $b) => $a['startTs'] <=> $b['startTs']);

    $lastCompleted = null;
    $activeEvent = null;
    foreach ($events as $ev) {
        if ($ev['endTs'] <= $now) {
            $lastCompleted = $ev;
        } elseif ($activeEvent === null) {
            $activeEvent = $ev;
        }
    }

    if ($activeEvent === null && count($events) > 0) {
        $activeEvent = end($events);
    }

    if ($activeEvent === null) {
        return [
            'lastCompletedEvent' => $lastCompleted,
            'activeEvent' => null,
            'eventStatus' => 'locked',
        ];
    }

    // Strict 7-day rule: predictions open only within 7 days before event start
    $weekBeforeTs = $activeEvent['startTs'] - (7 * 86400);
    $activeEvent['opensAtTs'] = $weekBeforeTs;
    $activeEvent['opensAtDate'] = gmdate('Y-m-d', $weekBeforeTs);
    $activeEvent['opensAtIso'] = gmdate('c', $weekBeforeTs);

    if ($now >= $activeEvent['startTs']) {
        $eventStatus = 'locked';
    } elseif ($now < $weekBeforeTs) {
        $eventStatus = 'too_early';
    } elseif ($lastCompleted !== null && $now < $lastCompleted['endTs']) {
        $eventStatus = 'locked';
    } else {
        $eventStatus = 'open';
    }

    return [
        'lastCompletedEvent' => $lastCompleted,
        'activeEvent' => $activeEvent,
        'eventStatus' => $eventStatus,
    ];
}

function formatCalendarList(array $races): array
{
    $today = gmdate('Y-m-d');
    $calendar = [];
    foreach ($races as $r) {
        $date = (string)($r['date'] ?? '');
        $isPast = ($date !== '' && $date < $today);
        $calendar[] = [
            'season' => (int)($r['season'] ?? (int)gmdate('Y')),
            'round' => (int)($r['round'] ?? 0),
            'raceName' => (string)($r['raceName'] ?? 'Grand Prix'),
            'circuitName' => (string)($r['circuitName'] ?? ''),
            'locality' => (string)($r['locality'] ?? ''),
            'country' => (string)($r['country'] ?? ''),
            'date' => $date,
            'time' => (string)($r['time'] ?? '13:00:00Z'),
            'qualifyingDate' => $r['qualifyingDate'] ?? null,
            'status' => $isPast ? 'completed' : 'upcoming',
        ];
    }
    // Always true chronological ascending order R01 -> R24; UI scrollable list auto-focuses the active/next round
    usort($calendar, fn($a, $b) => $a['round'] <=> $b['round']);
    return $calendar;
}

function getOverviewData(PDO $pdo): array
{
    $driversRaw = fetchJsonCached($pdo, 'jolpica_current_drivers', 'https://api.jolpi.ca/ergast/f1/current/driverStandings.json', 1800);
    $constructorsRaw = fetchJsonCached($pdo, 'jolpica_current_constructors', 'https://api.jolpi.ca/ergast/f1/current/constructorStandings.json', 1800);

    $driverListRaw = $driversRaw['MRData']['StandingsTable']['StandingsLists'][0]['DriverStandings'] ?? [];
    $standingsSeason = (int)($driversRaw['MRData']['StandingsTable']['StandingsLists'][0]['season'] ?? (int)gmdate('Y'));
    $standingsRound = (int)($driversRaw['MRData']['StandingsTable']['StandingsLists'][0]['round'] ?? 0);

    $currentRaces = fetchDynamicSeasonRaces($pdo, $standingsSeason);
    $nextSeason = $standingsSeason + 1;
    $nextRaces = fetchDynamicSeasonRaces($pdo, $nextSeason);

    $allRaces = array_merge($currentRaces, $nextRaces);
    $eventTimeline = buildPredictionEventTimeline($allRaces);

    $calendarBySeason = [];
    if (count($currentRaces) > 0) {
        $calendarBySeason[(string)$standingsSeason] = formatCalendarList($currentRaces);
    }
    if (count($nextRaces) > 0) {
        $calendarBySeason[(string)$nextSeason] = formatCalendarList($nextRaces);
    }
    $availableSeasons = array_map('intval', array_keys($calendarBySeason));
    rsort($availableSeasons);

    // Primary calendar stays on standingsSeason while races remain, and exposes nextSeason in selector too
    $defaultCalendarSeason = $standingsSeason;
    $calendar = $calendarBySeason[(string)$defaultCalendarSeason] ?? ($calendarBySeason[(string)$nextSeason] ?? []);

    $drivers = [];
    $maxPts = max(1.0, (float)($driverListRaw[0]['points'] ?? 100));
    foreach ($driverListRaw as $d) {
        $drv = $d['Driver'] ?? [];
        $consArr = $d['Constructors'] ?? [];
        $con = count($consArr) > 0 ? $consArr[count($consArr) - 1] : [];
        $cid = $con['constructorId'] ?? '';
        $cname = $con['name'] ?? '';
        $pts = (float)($d['points'] ?? 0);
        $pos = (int)($d['position'] ?? 0);

        $strength = max(0.06, ($pts / $maxPts));
        $winOdds = round(max(1.65, min(28.0, 1.55 / pow($strength, 0.85) + ($pos - 1) * 0.12)), 2);
        $podiumOdds = round(max(1.22, min(11.0, 1.08 + ($winOdds - 1.5) * 0.34)), 2);
        $flOdds = round(max(2.40, min(19.0, 2.2 + ($winOdds - 1.5) * 0.55)), 2);
        $poleOdds = round(max(1.70, min(26.0, $winOdds * 1.04)), 2);
        $top3Odds = round(max(1.24, min(10.5, $podiumOdds * 1.03)), 2);
        $q3Odds = round(max(1.12, min(4.80, 1.06 + ($pos - 1) * 0.11)), 2);

        $drivers[] = [
            'position' => $pos,
            'points' => $pts,
            'wins' => (int)($d['wins'] ?? 0),
            'driverId' => $drv['driverId'] ?? '',
            'code' => $drv['code'] ?? strtoupper(substr((string)($drv['familyName'] ?? 'DRV'), 0, 3)),
            'number' => $drv['permanentNumber'] ?? '',
            'givenName' => $drv['givenName'] ?? '',
            'familyName' => $drv['familyName'] ?? '',
            'fullName' => trim(($drv['givenName'] ?? '') . ' ' . ($drv['familyName'] ?? '')),
            'nationality' => $drv['nationality'] ?? '',
            'constructorId' => $cid,
            'teamName' => $cname,
            'teamColor' => resolveTeamColor($cid, $cname),
            'odds' => [
                'winner' => $winOdds,
                'podium' => $podiumOdds,
                'fastest_lap' => $flOdds,
                'pole' => $poleOdds,
                'top3' => $top3Odds,
                'q3' => $q3Odds,
            ],
            'impliedPct' => 0,
        ];
    }

    // Normalize implied win probabilities across the grid so they sum to ~100%
    $rawProbSum = 0.0;
    foreach ($drivers as $dItem) {
        $rawProbSum += 1.0 / max(1.01, (float)$dItem['odds']['winner']);
    }
    if ($rawProbSum > 0.0) {
        foreach ($drivers as &$dItem) {
            $rawP = 1.0 / max(1.01, (float)$dItem['odds']['winner']);
            $dItem['impliedPct'] = max(1, (int)round(($rawP / $rawProbSum) * 100));
        }
        unset($dItem);
    }

    $constructorListRaw = $constructorsRaw['MRData']['StandingsTable']['StandingsLists'][0]['ConstructorStandings'] ?? [];
    $constructors = [];
    foreach ($constructorListRaw as $c) {
        $con = $c['Constructor'] ?? [];
        $cid = $con['constructorId'] ?? '';
        $cname = $con['name'] ?? '';
        $constructors[] = [
            'position' => (int)($c['position'] ?? 0),
            'points' => (float)($c['points'] ?? 0),
            'wins' => (int)($c['wins'] ?? 0),
            'constructorId' => $cid,
            'name' => $cname,
            'nationality' => $con['nationality'] ?? '',
            'teamColor' => resolveTeamColor($cid, $cname),
        ];
    }

    return [
        'season' => (string)$standingsSeason,
        'nextSeason' => (string)$nextSeason,
        'availableSeasons' => $availableSeasons,
        'round' => $standingsRound,
        'activeEvent' => $eventTimeline['activeEvent'],
        'lastCompletedEvent' => $eventTimeline['lastCompletedEvent'],
        'eventStatus' => $eventTimeline['eventStatus'],
        'favorites' => array_slice($drivers, 0, 4),
        'calendar' => $calendar,
        'calendarBySeason' => $calendarBySeason,
        'driverStandings' => $drivers,
        'constructorStandings' => $constructors,
    ];
}

function getRaceResults(PDO $pdo, int $round, ?int $season = null): array
{
    $year = $season && $season >= 1950 ? $season : (int)gmdate('Y');
    $url = "https://api.jolpi.ca/ergast/f1/{$year}/{$round}/results.json";
    $cacheKey = "jolpica_{$year}_results_{$round}";
    $raw = fetchJsonCached($pdo, $cacheKey, $url, 300);
    $race = $raw['MRData']['RaceTable']['Races'][0] ?? null;
    if (!$race) {
        return ['season' => $year, 'round' => $round, 'available' => false, 'results' => []];
    }
    // Completed race results are immutable — extend cache TTL to 24h
    $pdo->prepare('UPDATE api_cache SET ttl_seconds = 86400 WHERE cache_key = :k')->execute([':k' => $cacheKey]);

    $results = [];
    foreach (($race['Results'] ?? []) as $row) {
        $drv = $row['Driver'] ?? [];
        $con = $row['Constructor'] ?? [];
        $cid = $con['constructorId'] ?? '';
        $results[] = [
            'position' => (int)($row['position'] ?? 0),
            'driverId' => $drv['driverId'] ?? '',
            'code' => $drv['code'] ?? '',
            'fullName' => trim(($drv['givenName'] ?? '') . ' ' . ($drv['familyName'] ?? '')),
            'teamName' => $con['name'] ?? '',
            'teamColor' => resolveTeamColor($cid, $con['name'] ?? ''),
            'laps' => (int)($row['laps'] ?? 0),
            'status' => $row['status'] ?? '',
            'time' => $row['Time']['time'] ?? ($row['status'] ?? ''),
            'points' => (float)($row['points'] ?? 0),
            'fastestLapRank' => (int)($row['FastestLap']['rank'] ?? 0),
        ];
    }

    return [
        'season' => $year,
        'round' => $round,
        'raceName' => $race['raceName'] ?? '',
        'date' => $race['date'] ?? '',
        'available' => count($results) > 0,
        'results' => $results,
    ];
}

function getAvailableSessions(PDO $pdo): array
{
    $now = time();
    $currYear = (int)gmdate('Y');
    $yearsToTry = [$currYear, $currYear - 1];
    $out = [];

    foreach ($yearsToTry as $yr) {
        $ttl = ($yr === $currYear) ? 1800 : 43200;
        $raw = fetchJsonCached($pdo, "openf1_{$yr}_race_sessions", "https://api.openf1.org/v1/sessions?session_type=Race&year={$yr}", $ttl) ?? [];
        if (!is_array($raw)) continue;

        foreach ($raw as $s) {
            if (($s['session_name'] ?? 'Race') !== 'Race') continue;
            $stTs = strtotime((string)($s['date_start'] ?? '')) ?: 0;
            // Only show sessions that have already started or finished (never future scheduled races!)
            if ($stTs <= 0 || $stTs > $now) continue;
            $out[] = [
                'session_key' => (int)$s['session_key'],
                'country_name' => $s['country_name'] ?? '',
                'location' => $s['location'] ?? '',
                'circuit_short_name' => $s['circuit_short_name'] ?? ($s['location'] ?? ''),
                'date_start' => $s['date_start'] ?? '',
                'date_end' => $s['date_end'] ?? '',
                'year' => (int)($s['year'] ?? $yr),
            ];
        }
        if (count($out) >= 12) break;
    }

    usort($out, fn($a, $b) => strcmp($b['date_start'], $a['date_start']));
    return array_slice($out, 0, 12);
}

function detectLiveRaceStatus(PDO $pdo): array
{
    // Primary free detection: official F1 LiveTiming SessionInfo.json (zero API key, 15s TTL)
    $si = fetchF1LiveSessionInfo($pdo);
    if (is_array($si) && !empty($si['Key'])) {
        $status = (string)($si['SessionStatus'] ?? '');
        $isLive = in_array($status, ['Started', 'Aborted'], true);
        $meeting = is_array($si['Meeting'] ?? null) ? $si['Meeting'] : [];
        return [
            'isLive' => $isLive,
            'source' => 'f1_signalrcore',
            'sessionStatus' => $status,
            'liveSession' => [
                'session_key' => (int)$si['Key'],
                'session_name' => (string)($si['Name'] ?? $si['Type'] ?? 'Race'),
                'country_name' => (string)($meeting['Country']['Name'] ?? ''),
                'location' => (string)($meeting['Location'] ?? ''),
                'circuit_short_name' => (string)($meeting['Circuit']['ShortName'] ?? $meeting['Location'] ?? ''),
                'date_start' => (string)($si['StartDate'] ?? ''),
                'date_end' => (string)($si['EndDate'] ?? ''),
            ],
        ];
    }

    // Fallback detection via OpenF1 latest session
    $latest = fetchJsonCached($pdo, 'openf1_latest_session', 'https://api.openf1.org/v1/sessions?session_key=latest', 60);
    $s = is_array($latest) && isset($latest[0]) ? $latest[0] : null;
    if (!$s) {
        return ['isLive' => false, 'source' => 'openf1', 'liveSession' => null];
    }
    $now = time();
    $start = strtotime((string)($s['date_start'] ?? '')) ?: 0;
    $end = strtotime((string)($s['date_end'] ?? '')) ?: 0;
    $isLive = ($start > 0 && $end > 0 && $now >= $start && $now <= $end);

    return [
        'isLive' => $isLive,
        'source' => 'openf1',
        'liveSession' => [
            'session_key' => (int)($s['session_key'] ?? 0),
            'session_name' => $s['session_name'] ?? 'Race',
            'country_name' => $s['country_name'] ?? '',
            'location' => $s['location'] ?? '',
            'circuit_short_name' => $s['circuit_short_name'] ?? ($s['location'] ?? ''),
            'date_start' => $s['date_start'] ?? '',
            'date_end' => $s['date_end'] ?? '',
        ],
    ];
}

function resampleClosedArcLength(array $rawPts, int $targetCount = 240): array
{
    $n = count($rawPts);
    if ($n < 3) return $rawPts;

    // Ensure closed loop
    $pts = $rawPts;
    $first = $pts[0];
    $last = $pts[$n - 1];
    if (hypot($first[0] - $last[0], $first[1] - $last[1]) > 1e-6) {
        $pts[] = $first;
    }

    $cum = [0.0];
    $totalLen = 0.0;
    for ($i = 1; $i < count($pts); $i++) {
        $d = hypot($pts[$i][0] - $pts[$i - 1][0], $pts[$i][1] - $pts[$i - 1][1]);
        $totalLen += $d;
        $cum[] = $totalLen;
    }
    if ($totalLen <= 1e-9) return $rawPts;

    $out = [];
    $seg = 0;
    for ($k = 0; $k < $targetCount; $k++) {
        $targetD = ($k / $targetCount) * $totalLen;
        while ($seg < count($cum) - 2 && $cum[$seg + 1] < $targetD) {
            $seg++;
        }
        $segLen = max(1e-9, $cum[$seg + 1] - $cum[$seg]);
        $t = max(0.0, min(1.0, ($targetD - $cum[$seg]) / $segLen));
        $p0 = $pts[$seg];
        $p1 = $pts[$seg + 1];
        $out[] = [
            $p0[0] + ($p1[0] - $p0[0]) * $t,
            $p0[1] + ($p1[1] - $p0[1]) * $t,
        ];
    }

    // Normalize preserving exact aspect ratio into [0.06 .. 0.94]
    $minX = $out[0][0]; $maxX = $out[0][0];
    $minY = $out[0][1]; $maxY = $out[0][1];
    foreach ($out as [$x, $y]) {
        if ($x < $minX) $minX = $x;
        if ($x > $maxX) $maxX = $x;
        if ($y < $minY) $minY = $y;
        if ($y > $maxY) $maxY = $y;
    }

    $span = max(1e-6, max($maxX - $minX, $maxY - $minY));
    $padX = ($span - ($maxX - $minX)) / 2;
    $padY = ($span - ($maxY - $minY)) / 2;

    $norm = [];
    foreach ($out as [$x, $y]) {
        $norm[] = [
            round(0.06 + 0.88 * (($x - $minX + $padX) / $span), 4),
            round(0.06 + 0.88 * (($y - $minY + $padY) / $span), 4),
        ];
    }
    return $norm;
}

function buildRealCircuitPoints(PDO $pdo, array $sessionMeta): array
{
    $geo = fetchJsonCached(
        $pdo,
        'github_f1_circuits_geojson',
        'https://raw.githubusercontent.com/bacinger/f1-circuits/master/f1-circuits.geojson',
        604800
    );

    $features = $geo['features'] ?? [];
    if (!is_array($features) || count($features) === 0) {
        return [];
    }

    $haystack = strtolower(trim(
        ($sessionMeta['circuit_short_name'] ?? '') . ' ' .
        ($sessionMeta['location'] ?? '') . ' ' .
        ($sessionMeta['country_name'] ?? '')
    ));

    $aliasToId = [
        'yas marina' => 'ae-2009',
        'abu dhabi' => 'ae-2009',
        'monza' => 'it-1922',
        'imola' => 'it-1953',
        'melbourne' => 'au-1953',
        'albert park' => 'au-1953',
        'sakhir' => 'bh-2002',
        'bahrain' => 'bh-2002',
        'shanghai' => 'cn-2004',
        'china' => 'cn-2004',
        'barcelona' => 'es-1991',
        'catalunya' => 'es-1991',
        'madrid' => 'es-2026',
        'madring' => 'es-2026',
        'monaco' => 'mc-1929',
        'monte carlo' => 'mc-1929',
        'montreal' => 'ca-1978',
        'spielberg' => 'at-1969',
        'red bull ring' => 'at-1969',
        'silverstone' => 'gb-1948',
        'budapest' => 'hu-1986',
        'hungaroring' => 'hu-1986',
        'spa' => 'be-1925',
        'francorchamps' => 'be-1925',
        'singapore' => 'sg-2008',
        'marina bay' => 'sg-2008',
        'suzuka' => 'jp-1962',
        'austin' => 'us-2012',
        'americas' => 'us-2012',
        'mexico' => 'mx-1962',
        'sao paulo' => 'br-1940',
        'são paulo' => 'br-1940',
        'interlagos' => 'br-1940',
        'brazil' => 'br-1940',
        'zandvoort' => 'nl-1948',
        'jeddah' => 'sa-2021',
        'miami' => 'us-2022',
        'lusail' => 'qa-2004',
        'losail' => 'qa-2004',
        'qatar' => 'qa-2004',
        'baku' => 'az-2016',
        'las vegas' => 'us-2023',
        'sepang' => 'my-1999',
        'malaysia' => 'my-1999',
    ];

    $targetId = null;
    foreach ($aliasToId as $needle => $cid) {
        if (str_contains($haystack, $needle)) {
            $targetId = $cid;
            break;
        }
    }

    $matchedFeature = null;
    foreach ($features as $f) {
        $props = $f['properties'] ?? [];
        if ($targetId && ($props['id'] ?? '') === $targetId) {
            $matchedFeature = $f;
            break;
        }
    }

    if (!$matchedFeature) {
        foreach ($features as $f) {
            $props = $f['properties'] ?? [];
            $loc = strtolower((string)($props['Location'] ?? ''));
            $name = strtolower((string)($props['Name'] ?? ''));
            if (($loc !== '' && str_contains($haystack, $loc)) || ($name !== '' && str_contains($haystack, $name))) {
                $matchedFeature = $f;
                break;
            }
        }
    }

    if (!$matchedFeature) {
        return [];
    }

    $coords = $matchedFeature['geometry']['coordinates'] ?? [];
    if (!is_array($coords) || count($coords) < 10) {
        return [];
    }

    // Equirectangular projection corrected by cos(avgLat) so circuit proportions match reality
    $latSum = 0.0;
    foreach ($coords as $c) {
        $latSum += (float)$c[1];
    }
    $cosLat = cos(deg2rad($latSum / count($coords)));

    $xy = [];
    foreach ($coords as $c) {
        $lon = (float)$c[0];
        $lat = (float)$c[1];
        $xy[] = [$lon * $cosLat, -$lat];
    }

    return resampleClosedArcLength($xy, 240);
}

function getLiveSessionBundle(PDO $pdo, ?int $requestedSessionKey = null, bool $forceSignalR = false): array
{
    $liveStatus = detectLiveRaceStatus($pdo);
    $sessions = getAvailableSessions($pdo);

    // Free Real-Time Live Feed via persistent local SignalR Core SSE bridge (1 connection/race, ~2ms local read, 0ms cache lag!)
    if (($liveStatus['isLive'] && $requestedSessionKey === null) || $forceSignalR) {
        // 1) Read straight from local persistent Live Bridge (zero upstream F1 calls -> zero artificial cache delay!)
        $bridgeSnap = fetchSnapshotFromLocalBridge($forceSignalR);
        if (is_array($bridgeSnap) && !empty($bridgeSnap['TimingData'])) {
            $liveBundle = buildBundleFromF1SignalRSnapshot($pdo, $bridgeSnap, $sessions, $liveStatus['isLive']);
            if (!empty($liveBundle['available'])) {
                return $liveBundle;
            }
        }

        // 2) Fallback only if local bridge process is offline: use 4s cached direct SignalR snapshot
        $liveCacheKey = $forceSignalR ? 'f1_signalrcore_test_v1' : 'f1_signalrcore_live_v1';
        $cachedLive = fetchBundleFromCache($pdo, $liveCacheKey);
        if (is_array($cachedLive) && !empty($cachedLive['available'])) {
            $cachedLive['sessions'] = $sessions;
            return $cachedLive;
        }

        $snap = fetchF1SignalRCoreSnapshot($forceSignalR);
        if (is_array($snap) && !empty($snap['TimingData'])) {
            $liveBundle = buildBundleFromF1SignalRSnapshot($pdo, $snap, $sessions, $liveStatus['isLive']);
            if (!empty($liveBundle['available'])) {
                saveBundleToCache($pdo, $liveCacheKey, $liveBundle, $forceSignalR ? 10 : 4);
                return $liveBundle;
            }
        }
    }

    $sessionMeta = null;
    if ($requestedSessionKey !== null) {
        foreach ($sessions as $s) {
            if ($s['session_key'] === $requestedSessionKey) {
                $sessionMeta = $s;
                break;
            }
        }
    } elseif ($liveStatus['isLive'] && !empty($liveStatus['liveSession']['session_key'])) {
        $sessionMeta = $liveStatus['liveSession'];
    }

    if ($sessionMeta === null && count($sessions) > 0) {
        $sessionMeta = $sessions[0];
    }
    if ($sessionMeta === null) {
        return ['available' => false, 'isLive' => false, 'sessions' => []];
    }

    $sk = (int)$sessionMeta['session_key'];
    $isThisSessionLive = $liveStatus['isLive']
        && !empty($liveStatus['liveSession']['session_key'])
        && (int)$liveStatus['liveSession']['session_key'] === $sk;

    // Live sessions use a short 4-second TTL so intervals, positions, flags, and new team radios arrive immediately;
    // finished/archived sessions stay cached for 24 hours.
    $bundleKey = $isThisSessionLive ? "openf1_live_bundle_v9_{$sk}" : "openf1_bundle_v9_{$sk}";
    $feedTtl = $isThisSessionLive ? 4 : 86400;

    $cached = fetchBundleFromCache($pdo, $bundleKey);
    if (is_array($cached)) {
        $cached['isLive'] = $isThisSessionLive;
        $cached['sessions'] = $sessions;
        return $cached;
    }

    $driversRaw = fetchJsonCached($pdo, "openf1_drivers_{$sk}", "https://api.openf1.org/v1/drivers?session_key={$sk}", 86400) ?? [];
    $weatherRaw = fetchJsonCached($pdo, "openf1_weather_{$sk}", "https://api.openf1.org/v1/weather?session_key={$sk}", $isThisSessionLive ? 15 : 86400) ?? [];
    $rcRaw = fetchJsonCached($pdo, "openf1_rc_{$sk}", "https://api.openf1.org/v1/race_control?session_key={$sk}", $feedTtl) ?? [];
    $pitsRaw = fetchJsonCached($pdo, "openf1_pits_{$sk}", "https://api.openf1.org/v1/pit?session_key={$sk}", $feedTtl) ?? [];
    $stintsRaw = fetchJsonCached($pdo, "openf1_stints_{$sk}", "https://api.openf1.org/v1/stints?session_key={$sk}", $feedTtl) ?? [];
    $radioRaw = fetchJsonCached($pdo, "openf1_radio_{$sk}", "https://api.openf1.org/v1/team_radio?session_key={$sk}", $feedTtl) ?? [];
    $posRaw = fetchJsonCached($pdo, "openf1_pos_{$sk}", "https://api.openf1.org/v1/position?session_key={$sk}", $feedTtl) ?? [];
    $lapsRaw = fetchJsonCached($pdo, "openf1_laps_{$sk}", "https://api.openf1.org/v1/laps?session_key={$sk}", $feedTtl) ?? [];
    $intervalsRaw = fetchJsonCached($pdo, "openf1_intervals_{$sk}", "https://api.openf1.org/v1/intervals?session_key={$sk}", $feedTtl) ?? [];

    $drivers = [];
    foreach ($driversRaw as $d) {
        $num = (int)($d['driver_number'] ?? 0);
        if ($num <= 0) continue;
        $hex = $d['team_colour'] ? ('#' . ltrim((string)$d['team_colour'], '#')) : '#E10600';
        $drivers[$num] = [
            'driver_number' => $num,
            'name_acronym' => $d['name_acronym'] ?? (string)$num,
            'full_name' => $d['full_name'] ?? '',
            'first_name' => $d['first_name'] ?? '',
            'last_name' => $d['last_name'] ?? '',
            'team_name' => $d['team_name'] ?? '',
            'team_colour' => $hex,
            'headshot_url' => $d['headshot_url'] ?? '',
        ];
    }

    // Real GPS circuit layout from GitHub f1-circuits.geojson (arc-length resampled)
    $trackPoints = buildRealCircuitPoints($pdo, $sessionMeta);
    if (count($trackPoints) < 20) {
        // Fallback smooth circuit if an unknown track appears
        $rawFb = [];
        for ($i = 0; $i < 120; $i++) {
            $a = ($i / 120) * M_PI * 2;
            $rawFb[] = [0.42 * cos($a) + 0.08 * cos(2 * $a), 0.34 * sin($a) + 0.06 * sin(3 * $a)];
        }
        $trackPoints = resampleClosedArcLength($rawFb, 240);
    }

    // Index real laps (date_start + sector durations + lap_duration) to compute continuous progress & genuine gaps
    $maxLap = 0;
    $lapDurSum = 0.0;
    $lapDurCount = 0;
    $lapTimes = [];
    $lapStartSec = []; // [driver][lap] => float epoch seconds
    $lapEndSec = [];   // [driver][lap] => float epoch seconds
    $lapSectors = [];  // [driver][lap] => [s1, s2, s3]
    $driverMaxLap = [];

    foreach ($lapsRaw as $l) {
        $num = (int)($l['driver_number'] ?? 0);
        $lap = (int)($l['lap_number'] ?? 0);
        if ($lap > $maxLap) $maxLap = $lap;
        if ($lap <= 0 || $num <= 0) continue;
        if (!isset($driverMaxLap[$num]) || $lap > $driverMaxLap[$num]) {
            $driverMaxLap[$num] = $lap;
        }

        $dur = $l['lap_duration'] !== null ? round((float)$l['lap_duration'], 3) : null;
        $lapTimes[$num][$lap] = $dur;
        if ($dur !== null && $dur > 55 && $dur < 140) {
            $lapDurSum += $dur;
            $lapDurCount++;
        }

        $s1 = $l['duration_sector_1'] !== null ? (float)$l['duration_sector_1'] : null;
        $s2 = $l['duration_sector_2'] !== null ? (float)$l['duration_sector_2'] : null;
        $s3 = $l['duration_sector_3'] !== null ? (float)$l['duration_sector_3'] : null;
        $lapSectors[$num][$lap] = [$s1, $s2, $s3];

        $stSec = parseIsoSeconds($l['date_start'] ?? null);
        if ($stSec > 0) {
            $lapStartSec[$num][$lap] = $stSec;
            if ($dur !== null && $dur > 0) {
                $lapEndSec[$num][$lap] = $stSec + $dur;
            }
        }
    }

    // Refine lap end time using exact next-lap date_start where available
    foreach ($lapStartSec as $num => $lapsMap) {
        foreach ($lapsMap as $lap => $stSec) {
            if (isset($lapsMap[$lap + 1])) {
                $lapEndSec[$num][$lap] = $lapsMap[$lap + 1];
            } elseif (!isset($lapEndSec[$num][$lap]) && $lap > 1 && isset($lapEndSec[$num][$lap - 1]) && isset($lapTimes[$num][$lap])) {
                $lapEndSec[$num][$lap] = $lapEndSec[$num][$lap - 1] + $lapTimes[$num][$lap];
            }
        }
    }

    // Build per-driver piecewise-linear timeline (t => cumulative laps) from real sector timestamps
    $driverTimeKnots = []; // [driver] => array of [ts, cumLap]
    foreach ($drivers as $num => $_drv) {
        $knots = [];
        $dMax = $driverMaxLap[$num] ?? 0;
        for ($lap = 1; $lap <= $dMax; $lap++) {
            $t0 = $lapStartSec[$num][$lap] ?? null;
            $t3 = $lapEndSec[$num][$lap] ?? null;
            if ($t0 === null && $t3 !== null && isset($lapTimes[$num][$lap])) {
                $t0 = $t3 - $lapTimes[$num][$lap];
            }
            if ($t0 === null) continue;
            if ($t3 === null || $t3 <= $t0) {
                $t3 = $t0 + ($lapTimes[$num][$lap] ?? 90.0);
            }
            $dur = max(1.0, $t3 - $t0);
            $knots[] = [$t0, (float)($lap - 1)];

            [$s1, $s2, $s3] = $lapSectors[$num][$lap] ?? [null, null, null];
            if ($s1 !== null && $s2 !== null && $s1 > 0 && $s2 > 0 && ($s1 + $s2) < $dur) {
                $s3Val = ($s3 !== null && $s3 > 0) ? $s3 : max(1.0, $dur - $s1 - $s2);
                $sumS = $s1 + $s2 + $s3Val;
                $knots[] = [$t0 + $s1, ($lap - 1) + ($s1 / $sumS)];
                $knots[] = [$t0 + $s1 + $s2, ($lap - 1) + (($s1 + $s2) / $sumS)];
            }
            $knots[] = [$t3, (float)$lap];
        }
        usort($knots, fn($a, $b) => $a[0] <=> $b[0]);
        $driverTimeKnots[$num] = $knots;
    }

    // Index real OpenF1 /intervals telemetry samples per driver
    $intervalsByDriver = [];
    foreach ($intervalsRaw as $iv) {
        $num = (int)($iv['driver_number'] ?? 0);
        if ($num <= 0 || !isset($drivers[$num])) continue;
        $ts = parseIsoSeconds($iv['date'] ?? null);
        if ($ts <= 0) continue;

        $rawGap = $iv['gap_to_leader'] ?? null;
        $gapSec = null;
        $lapsDown = 0;
        if (is_numeric($rawGap)) {
            $gapSec = max(0.0, round((float)$rawGap, 3));
        } elseif (is_string($rawGap) && preg_match('/\+(\d+)\s*LAP/i', $rawGap, $m)) {
            $lapsDown = (int)$m[1];
        }

        $rawInt = $iv['interval'] ?? null;
        $intSec = is_numeric($rawInt) ? max(0.0, round((float)$rawInt, 3)) : null;

        $intervalsByDriver[$num][] = [$ts, $gapSec, $intSec, $lapsDown];
    }
    foreach ($intervalsByDriver as &$ivList) {
        usort($ivList, fn($a, $b) => $a[0] <=> $b[0]);
    }
    unset($ivList);

    foreach ($stintsRaw as $st) {
        $le = (int)($st['lap_end'] ?? 0);
        if ($le > $maxLap) $maxLap = $le;
    }
    if ($maxLap <= 0) $maxLap = 58;
    $avgLapSeconds = $lapDurCount > 0 ? round($lapDurSum / $lapDurCount, 1) : 88.0;

    $stintsByDriver = [];
    foreach ($stintsRaw as $st) {
        $num = (int)($st['driver_number'] ?? 0);
        $stintsByDriver[$num][] = [
            'lap_start' => (int)($st['lap_start'] ?? 1),
            'lap_end' => (int)($st['lap_end'] ?? $maxLap),
            'compound' => strtoupper((string)($st['compound'] ?? 'MEDIUM')),
        ];
    }

    $pitsByDriver = [];
    $pitEvents = [];
    foreach ($pitsRaw as $p) {
        $num = (int)($p['driver_number'] ?? 0);
        $lap = (int)($p['lap_number'] ?? 0);
        $dur = round((float)($p['pit_duration'] ?? 0), 1);
        $stop = round((float)($p['stop_duration'] ?? 0), 1);
        $pitsByDriver[$num][] = $lap;
        $drv = $drivers[$num] ?? null;
        $pitEvents[] = [
            'id' => "pit-{$num}-{$lap}",
            'type' => 'pit',
            'lap' => $lap,
            'date' => $p['date'] ?? '',
            'driver_number' => $num,
            'driver_acronym' => $drv['name_acronym'] ?? (string)$num,
            'driver_name' => $drv['full_name'] ?? ('#' . $num),
            'team_colour' => $drv['team_colour'] ?? '#E10600',
            'pit_duration' => $dur,
            'stop_duration' => $stop,
            'message_ru' => ($drv['name_acronym'] ?? "№$num") . " · пит-стоп {$dur} с, стоянка {$stop} с",
            'message_en' => ($drv['name_acronym'] ?? "#$num") . " · pit stop {$dur}s, stationary {$stop}s",
        ];
    }

    $posEventsByDriver = [];
    foreach ($posRaw as $pe) {
        $num = (int)($pe['driver_number'] ?? 0);
        if ($num <= 0) continue;
        $posEventsByDriver[$num][] = [
            'ts' => parseIsoSeconds($pe['date'] ?? null),
            'pos' => (int)($pe['position'] ?? 99),
        ];
    }
    foreach ($posEventsByDriver as &$list) {
        usort($list, fn($a, $b) => $a['ts'] <=> $b['ts']);
    }
    unset($list);

    $startTs = parseIsoSeconds($sessionMeta['date_start'] ?? null);
    $endTs = parseIsoSeconds($sessionMeta['date_end'] ?? null);
    if ($endTs <= $startTs) $endTs = $startTs + 5400;

    // Build genuine lap-by-lap standings with REAL gaps in seconds from OpenF1 lap timestamps
    $lapStandings = [];
    $lapWindows = [];   // [lap] => [lapStartTs, lapEndTs, lapDur]
    $lapDurations = []; // [(string)lap] => float
    $prevLeaderEnd = null;

    for ($lap = 1; $lap <= $maxLap; $lap++) {
        // Determine leader start & finish time of this lap
        $leaderStart = null;
        $leaderEnd = null;
        foreach ($drivers as $num => $drv) {
            if (isset($lapStartSec[$num][$lap])) {
                if ($leaderStart === null || $lapStartSec[$num][$lap] < $leaderStart) {
                    $leaderStart = $lapStartSec[$num][$lap];
                }
            }
            if (isset($lapEndSec[$num][$lap])) {
                if ($leaderEnd === null || $lapEndSec[$num][$lap] < $leaderEnd) {
                    $leaderEnd = $lapEndSec[$num][$lap];
                }
            }
        }
        $lapTs = $leaderEnd ?? ($startTs + ($lap / $maxLap) * ($endTs - $startTs));
        $winStart = $prevLeaderEnd ?? $leaderStart ?? ($lapTs - $avgLapSeconds);
        $winEnd = ($leaderEnd !== null && $leaderEnd > $winStart + 20) ? $leaderEnd : ($winStart + $avgLapSeconds);
        $lapDur = round(max(55.0, min(220.0, $winEnd - $winStart)), 2);
        $lapWindows[$lap] = [$winStart, $winEnd, $lapDur];
        $lapDurations[(string)$lap] = $lapDur;
        $prevLeaderEnd = $winEnd;

        $rows = [];
        foreach ($drivers as $num => $drv) {
            $pos = 99;
            if (!empty($posEventsByDriver[$num])) {
                foreach ($posEventsByDriver[$num] as $pe) {
                    if ($pe['ts'] <= $lapTs + 15) $pos = $pe['pos'];
                    else break;
                }
                if ($pos === 99) $pos = $posEventsByDriver[$num][0]['pos'];
            }

            $compound = 'MEDIUM';
            if (!empty($stintsByDriver[$num])) {
                foreach ($stintsByDriver[$num] as $st) {
                    if ($lap >= $st['lap_start'] && $lap <= $st['lap_end']) {
                        $compound = $st['compound'];
                        break;
                    }
                }
            }

            $pitCount = 0;
            if (!empty($pitsByDriver[$num])) {
                foreach ($pitsByDriver[$num] as $pl) {
                    if ($pl <= $lap) $pitCount++;
                }
            }

            $dMax = $driverMaxLap[$num] ?? $maxLap;
            $retired = $lap > $dMax;
            $realGapSec = null;
            if (!$retired && $leaderEnd !== null && isset($lapEndSec[$num][$lap])) {
                $realGapSec = max(0.0, round($lapEndSec[$num][$lap] - $leaderEnd, 3));
            }

            $rows[] = [
                'driver_number' => $num,
                'position' => $pos,
                'compound' => $compound,
                'pits' => $pitCount,
                'lap_duration' => $lapTimes[$num][$lap] ?? null,
                'real_gap_sec' => $realGapSec,
                'retired' => $retired,
            ];
        }

        // Order active cars by real gap (if available) or official position, retired cars at bottom
        usort($rows, function ($a, $b) {
            if ($a['retired'] !== $b['retired']) return $a['retired'] <=> $b['retired'];
            if ($a['real_gap_sec'] !== null && $b['real_gap_sec'] !== null) {
                $cmp = $a['real_gap_sec'] <=> $b['real_gap_sec'];
                if ($cmp !== 0) return $cmp;
            }
            return $a['position'] <=> $b['position'] ?: $a['driver_number'] <=> $b['driver_number'];
        });

        $prevGap = 0.0;
        foreach ($rows as $idx => &$r) {
            $r['position'] = $idx + 1;
            if ($r['retired']) {
                $r['gap_sec'] = null;
                $r['laps_down'] = 0;
                $r['gap_ru'] = 'Сход';
                $r['gap_en'] = 'OUT';
            } elseif ($idx === 0) {
                $r['gap_sec'] = 0.0;
                $r['laps_down'] = 0;
                $r['gap_ru'] = 'Лидер';
                $r['gap_en'] = 'Leader';
                $prevGap = 0.0;
            } else {
                $g = $r['real_gap_sec'] !== null ? $r['real_gap_sec'] : round($prevGap + 1.2, 3);
                $lapsDown = (int)floor($g / max(60.0, $avgLapSeconds));
                $r['gap_sec'] = $g;
                $r['laps_down'] = $lapsDown;
                if ($lapsDown >= 1) {
                    $r['gap_ru'] = $lapsDown === 1 ? '+1 круг' : ($lapsDown <= 4 ? "+{$lapsDown} круга" : "+{$lapsDown} кругов");
                    $r['gap_en'] = $lapsDown === 1 ? '+1 lap' : "+{$lapsDown} laps";
                } else {
                    $r['gap_ru'] = '+' . number_format($g, 3) . ' с';
                    $r['gap_en'] = '+' . number_format($g, 3) . 's';
                }
                $prevGap = $g;
            }
            unset($r['real_gap_sec']);
        }
        unset($r);
        $lapStandings[(string)$lap] = $rows;
    }

    // Build high-frequency sub-lap telemetry checkpoints (8 real measurement points per lap)
    // combining OpenF1 /intervals, /laps sector knots, and /position for smooth continuous gap updates
    $checkpointsPerLap = 8;
    $lapTelemetry = [];
    $posPtr = [];
    $ivPtr = [];
    $knotPtr = [];
    foreach ($drivers as $num => $_drv) {
        $posPtr[$num] = 0;
        $ivPtr[$num] = 0;
        $knotPtr[$num] = 0;
    }

    for ($lap = 1; $lap <= $maxLap; $lap++) {
        [$winStart, $winEnd, $lapDur] = $lapWindows[$lap];
        $lapRowsMap = [];
        foreach ($lapStandings[(string)$lap] as $lr) {
            $lapRowsMap[$lr['driver_number']] = $lr;
        }
        $prevLapRowsMap = [];
        if ($lap > 1 && isset($lapStandings[(string)($lap - 1)])) {
            foreach ($lapStandings[(string)($lap - 1)] as $lr) {
                $prevLapRowsMap[$lr['driver_number']] = $lr;
            }
        }

        $cpList = [];
        for ($k = 0; $k < $checkpointsPerLap; $k++) {
            $frac = $k / $checkpointsPerLap;
            $t = $winStart + $frac * ($winEnd - $winStart);

            // Leader continuous lap coordinate at timestamp t
            $leaderLapCoord = ($lap - 1) + $frac;
            $samples = [];

            foreach ($drivers as $num => $_drv) {
                $lr = $lapRowsMap[$num] ?? null;
                $retired = $lr ? (bool)$lr['retired'] : ($lap > ($driverMaxLap[$num] ?? $maxLap));

                // Advance official position pointer to latest <= t
                $officialPos = $lr ? (int)$lr['position'] : 99;
                if (!empty($posEventsByDriver[$num])) {
                    $pList = $posEventsByDriver[$num];
                    $pIdx = $posPtr[$num];
                    $pLen = count($pList);
                    while ($pIdx + 1 < $pLen && $pList[$pIdx + 1]['ts'] <= $t) {
                        $pIdx++;
                    }
                    $posPtr[$num] = $pIdx;
                    if ($pList[$pIdx]['ts'] <= $t + 5) {
                        $officialPos = $pList[$pIdx]['pos'];
                    }
                }

                // Advance real /intervals pointer to latest measurement <= t
                $ivGap = null;
                $ivInt = null;
                $ivLapsDown = 0;
                if (!empty($intervalsByDriver[$num])) {
                    $iList = $intervalsByDriver[$num];
                    $iIdx = $ivPtr[$num];
                    $iLen = count($iList);
                    while ($iIdx + 1 < $iLen && $iList[$iIdx + 1][0] <= $t) {
                        $iIdx++;
                    }
                    $ivPtr[$num] = $iIdx;
                    if ($iList[$iIdx][0] <= $t + 8) {
                        $ivGap = $iList[$iIdx][1];
                        $ivInt = $iList[$iIdx][2];
                        $ivLapsDown = $iList[$iIdx][3];
                    }
                }

                // Evaluate continuous sector-interpolated lap coordinate from /laps knots
                $knotGap = null;
                if (!empty($driverTimeKnots[$num])) {
                    $kList = $driverTimeKnots[$num];
                    $kIdx = $knotPtr[$num];
                    $kLen = count($kList);
                    while ($kIdx + 1 < $kLen && $kList[$kIdx + 1][0] <= $t) {
                        $kIdx++;
                    }
                    $knotPtr[$num] = $kIdx;
                    $dLapFloat = null;
                    if ($t <= $kList[0][0]) {
                        $dLapFloat = $kList[0][1];
                    } elseif ($kIdx + 1 < $kLen) {
                        [$tA, $lA] = $kList[$kIdx];
                        [$tB, $lB] = $kList[$kIdx + 1];
                        $dtK = max(0.001, $tB - $tA);
                        $alpha = max(0.0, min(1.0, ($t - $tA) / $dtK));
                        $dLapFloat = $lA + ($lB - $lA) * $alpha;
                    } else {
                        $dLapFloat = $kList[$kLen - 1][1];
                    }
                    if ($dLapFloat !== null) {
                        $knotGap = max(0.0, ($leaderLapCoord - $dLapFloat) * $lapDur);
                    }
                }

                // Choose best real-time gap measurement:
                // 1) Real /intervals numeric gap_to_leader when on lead lap
                // 2) For lapped cars or missing interval sample, sector-interpolated knot gap (or lap interpolation)
                $gapSec = null;
                $lapsDown = $ivLapsDown;
                if (!$retired) {
                    if ($ivGap !== null && $ivLapsDown === 0) {
                        $gapSec = $ivGap;
                    } elseif ($knotGap !== null) {
                        $gapSec = round($knotGap, 3);
                        if ($lapsDown === 0 && $gapSec >= $lapDur) {
                            $lapsDown = (int)floor($gapSec / max(60.0, $lapDur));
                        }
                    } else {
                        $gEnd = ($lr && $lr['gap_sec'] !== null) ? (float)$lr['gap_sec'] : (($officialPos - 1) * 1.2);
                        $prevLr = $prevLapRowsMap[$num] ?? null;
                        $gStart = ($prevLr && $prevLr['gap_sec'] !== null) ? (float)$prevLr['gap_sec'] : $gEnd;
                        $gapSec = round(max(0.0, $gStart + ($gEnd - $gStart) * $frac), 3);
                        $lapsDown = (int)floor($gapSec / max(60.0, $lapDur));
                    }
                }

                $samples[] = [
                    'num' => $num,
                    'pos' => $officialPos,
                    'gap' => $gapSec,
                    'int' => $ivInt,
                    'ld' => $lapsDown,
                    'ret' => $retired ? 1 : 0,
                ];
            }

            // Sort by retired, then laps_down, then official position / gap so track & table order always match
            usort($samples, function ($a, $b) {
                if ($a['ret'] !== $b['ret']) return $a['ret'] <=> $b['ret'];
                if ($a['ld'] !== $b['ld']) return $a['ld'] <=> $b['ld'];
                if ($a['gap'] !== null && $b['gap'] !== null && abs($a['gap'] - $b['gap']) > 0.35) {
                    return $a['gap'] <=> $b['gap'];
                }
                return $a['pos'] <=> $b['pos'] ?: (($a['gap'] ?? 9999) <=> ($b['gap'] ?? 9999));
            });

            // Enforce strict physical monotonicity of gaps along rank P1..PN so cars never invert on track
            $compact = [];
            $prevGap = 0.0;
            foreach ($samples as $idx => $s) {
                $rank = $idx + 1;
                if ($s['ret'] === 1) {
                    $compact[] = [$s['num'], $rank, null, null, 0, 1];
                } elseif ($idx === 0) {
                    $compact[] = [$s['num'], 1, 0.0, 0.0, 0, 0];
                    $prevGap = 0.0;
                } else {
                    $g = $s['gap'] !== null ? (float)$s['gap'] : round($prevGap + 0.8, 3);
                    if ($s['ld'] > 0 && $g < $s['ld'] * $lapDur) {
                        $g = round($s['ld'] * $lapDur + fmod($g, max(60.0, $lapDur)), 3);
                    }
                    if ($g < $prevGap + 0.05) {
                        $g = round($prevGap + 0.05, 3);
                    }
                    $interval = round($g - $prevGap, 3);
                    $ld = max($s['ld'], (int)floor($g / max(60.0, $lapDur)));
                    $compact[] = [$s['num'], $rank, round($g, 3), $interval, $ld, 0];
                    $prevGap = $g;
                }
            }
            $cpList[] = $compact;
        }
        $lapTelemetry[(string)$lap] = $cpList;
    }

    // Translated Race Control events
    $rcEvents = [];
    foreach ($rcRaw as $idx => $rc) {
        $msg = trim((string)($rc['message'] ?? ''));
        $cat = (string)($rc['category'] ?? '');
        $flag = strtoupper((string)($rc['flag'] ?? ''));
        $lap = (int)($rc['lap_number'] ?? 1);
        if ($msg === '') continue;
        $upper = strtoupper($msg);
        $isInteresting = $cat === 'SafetyCar'
            || str_contains($upper, 'PENALTY')
            || str_contains($upper, 'INVESTIGATION')
            || str_contains($upper, 'NOTED')
            || str_contains($upper, 'INCIDENT')
            || str_contains($upper, 'COLLISION')
            || str_contains($upper, 'STOPPED')
            || str_contains($upper, 'DELETED')
            || in_array($flag, ['YELLOW', 'DOUBLE YELLOW', 'RED', 'CHEQUERED', 'GREEN'], true);
        if (!$isInteresting) continue;

        $kind = 'flag';
        if ($cat === 'SafetyCar') $kind = 'safety_car';
        elseif (str_contains($upper, 'PENALTY')) $kind = 'penalty';
        elseif (str_contains($upper, 'INVESTIGATION') || str_contains($upper, 'NOTED') || str_contains($upper, 'INCIDENT') || str_contains($upper, 'COLLISION') || str_contains($upper, 'DELETED')) $kind = 'incident';

        $rcEvents[] = [
            'id' => "rc-{$idx}",
            'type' => $kind,
            'flag' => $flag,
            'lap' => max(1, min($maxLap, $lap)),
            'date' => $rc['date'] ?? '',
            'message_ru' => translateRaceControlToRu($msg),
            'message_en' => $msg,
        ];
    }

    $events = array_merge($pitEvents, $rcEvents);
    usort($events, fn($a, $b) => $a['lap'] <=> $b['lap'] ?: strcmp((string)$a['date'], (string)$b['date']));

    $radios = [];
    $seenUrls = [];
    $preRaceCount = 0;
    $postRaceCount = 0;
    $raceStartTs = $lapWindows[1][0] ?? $startTs;
    $raceEndTs = $lapWindows[$maxLap][1] ?? $endTs;

    // Sort chronologically so exact timestamps & pre/post race staggering stay in true order
    usort($radioRaw, fn($a, $b) => strcmp((string)($a['date'] ?? ''), (string)($b['date'] ?? '')));

    foreach ($radioRaw as $idx => $tr) {
        $num = (int)($tr['driver_number'] ?? 0);
        $drv = $drivers[$num] ?? null;
        $recUrl = trim((string)($tr['recording_url'] ?? ''));
        if (!$drv || $recUrl === '' || isset($seenUrls[$recUrl])) continue;
        $seenUrls[$recUrl] = true;

        $ts = parseIsoSeconds($tr['date'] ?? null);
        $lap = 1;
        $lapProg = 0.05;
        $phase = 'race';

        if ($ts > 0 && $ts < $raceStartTs) {
            // Pre-race grid / formation lap radio: stagger cleanly at the opening of Lap 1
            $phase = 'pre';
            $lap = 1;
            $lapProg = min(0.65, round(0.02 + $preRaceCount * 0.14, 3));
            $preRaceCount++;
        } elseif ($ts >= $raceEndTs) {
            // Cool-down / celebration radio at the end of the final lap
            $phase = 'post';
            $lap = $maxLap;
            $lapProg = min(0.98, round(0.86 + $postRaceCount * 0.04, 3));
            $postRaceCount++;
        } elseif ($ts > 0) {
            // OpenF1 team_radio `date` marks clip publish/end (~5s after driver begins speaking);
            // offset by -5s so audio starts right as the car approaches/enters the exact corner on the map!
            $triggerTs = max($raceStartTs, $ts - 5.0);
            $matched = false;
            for ($l = 1; $l <= $maxLap; $l++) {
                [$wStart, $wEnd] = $lapWindows[$l];
                if ($triggerTs >= $wStart && $triggerTs < $wEnd) {
                    $lap = $l;
                    $lapProg = round(max(0.0, min(0.98, ($triggerTs - $wStart) / max(1.0, $wEnd - $wStart))), 3);
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $progress = max(0.0, min(0.999, ($triggerTs - $raceStartTs) / max(1.0, $raceEndTs - $raceStartTs)));
                $exact = 1.0 + $progress * max(0, $maxLap - 1);
                $lap = max(1, min($maxLap, (int)floor($exact)));
                $lapProg = round(max(0.0, min(0.98, $exact - $lap)), 3);
            }
        }

        // Compute the SPEAKING DRIVER's actual sector & track position at trigger time from their real /laps knots
        $driverSector = $lapProg < 0.334 ? 1 : ($lapProg < 0.667 ? 2 : 3);
        if ($phase === 'race' && $ts > 0 && !empty($driverTimeKnots[$num])) {
            $triggerTs = max($raceStartTs, $ts - 5.0);
            $kList = $driverTimeKnots[$num];
            $kLen = count($kList);
            if ($triggerTs >= $kList[0][0] && $triggerTs <= $kList[$kLen - 1][0]) {
                for ($ki = 0; $ki < $kLen - 1; $ki++) {
                    if ($triggerTs >= $kList[$ki][0] && $triggerTs <= $kList[$ki + 1][0]) {
                        $dtK = max(0.001, $kList[$ki + 1][0] - $kList[$ki][0]);
                        $aK = max(0.0, min(1.0, ($triggerTs - $kList[$ki][0]) / $dtK));
                        $dLapFloat = $kList[$ki][1] + ($kList[$ki + 1][1] - $kList[$ki][1]) * $aK;
                        $dFrac = $dLapFloat - floor($dLapFloat);
                        $driverSector = $dFrac < 0.334 ? 1 : ($dFrac < 0.667 ? 2 : 3);
                        break;
                    }
                }
            }
        }

        $sector = $driverSector;
        $racePos = round($lap + $lapProg, 3);

        $radios[] = [
            'id' => "radio-{$idx}",
            'lap' => $lap,
            'lap_progress' => $lapProg,
            'sector' => $sector,
            'race_pos' => $racePos,
            'phase' => $phase,
            'date' => $tr['date'] ?? '',
            'driver_number' => $num,
            'driver_acronym' => $drv['name_acronym'],
            'driver_name' => $drv['full_name'],
            'team_name' => $drv['team_name'],
            'team_colour' => $drv['team_colour'],
            'recording_url' => $recUrl,
            'transcript_ru' => buildRadioContext($drv['name_acronym'], $lap, $maxLap, 'ru', $phase),
            'transcript_en' => buildRadioContext($drv['name_acronym'], $lap, $maxLap, 'en', $phase),
        ];
    }

    $weatherSamples = [];
    $wCount = count($weatherRaw);
    if ($wCount > 0) {
        $step = max(1, (int)floor($wCount / 20));
        for ($i = 0; $i < $wCount; $i += $step) {
            $w = $weatherRaw[$i];
            $weatherSamples[] = [
                'date' => $w['date'] ?? '',
                'air_temp' => round((float)($w['air_temperature'] ?? 24), 1),
                'track_temp' => round((float)($w['track_temperature'] ?? 31), 1),
                'humidity' => round((float)($w['humidity'] ?? 55), 0),
                'wind_speed' => round((float)($w['wind_speed'] ?? 2.0), 1),
                'rainfall' => (int)($w['rainfall'] ?? 0),
            ];
        }
    } else {
        $weatherSamples[] = [
            'date' => $sessionMeta['date_start'] ?? '',
            'air_temp' => 24.5,
            'track_temp' => 30.2,
            'humidity' => 54,
            'wind_speed' => 1.8,
            'rainfall' => 0,
        ];
    }

    // Compute exact current live lap & sub-lap progress when a real race is underway
    $liveCurrentLap = 1;
    $liveCurrentProgress = 0.0;
    if ($isThisSessionLive) {
        $liveCurrentLap = $maxLap;
        $lastWin = $lapWindows[$maxLap] ?? null;
        if ($lastWin) {
            $elapsed = microtime(true) - $lastWin[0];
            $liveCurrentProgress = round(max(0.0, min(0.98, $elapsed / max(55.0, $lastWin[2]))), 3);
        }
    }

    $bundle = [
        'available' => true,
        'isLive' => $isThisSessionLive,
        'serverTime' => gmdate('c'),
        'liveCurrentLap' => $liveCurrentLap,
        'liveCurrentProgress' => $liveCurrentProgress,
        'session' => $sessionMeta,
        'sessions' => $sessions,
        'totalLaps' => $maxLap,
        'avgLapSeconds' => $avgLapSeconds,
        'checkpointsPerLap' => $checkpointsPerLap,
        'lapDurations' => $lapDurations,
        'drivers' => array_values($drivers),
        'trackPoints' => $trackPoints,
        'weather' => $weatherSamples,
        'events' => $events,
        'teamRadio' => $radios,
        'lapStandings' => $lapStandings,
        'lapTelemetry' => $lapTelemetry,
    ];

    saveBundleToCache($pdo, $bundleKey, $bundle, $feedTtl);
    return $bundle;
}

function buildRadioContext(string $acronym, int $lap, int $totalLaps, string $lang, string $phase = 'race'): string
{
    if ($phase === 'pre') {
        return $lang === 'ru'
            ? "{$acronym} · Прогревочный круг и подготовка к старту"
            : "{$acronym} · Formation lap and grid preparation";
    }
    if ($phase === 'post') {
        return $lang === 'ru'
            ? "{$acronym} · После финиша: круг почёта и эмоции по радио"
            : "{$acronym} · Post-race cooldown lap radio";
    }
    if ($lap <= 3) {
        return $lang === 'ru'
            ? "{$acronym} · Старт и первые круги: прогрев шин и темп · круг {$lap} из {$totalLaps}"
            : "{$acronym} · Opening stint: tyre warm-up and pace · lap {$lap} of {$totalLaps}";
    }
    if ($lap >= $totalLaps - 8) {
        return $lang === 'ru'
            ? "{$acronym} · Финальный отрезок: состояние резины и борьба до финиша · круг {$lap} из {$totalLaps}"
            : "{$acronym} · Closing stint: tyre life and final push · lap {$lap} of {$totalLaps}";
    }
    return $lang === 'ru'
        ? "{$acronym} · Переговоры с инженером по тактике и пит-стопу · круг {$lap} из {$totalLaps}"
        : "{$acronym} · Strategy and pit window call with race engineer · lap {$lap} of {$totalLaps}";
}

function fetchBundleFromCache(PDO $pdo, string $cacheKey): ?array
{
    $stmt = $pdo->prepare('SELECT payload, fetched_at, ttl_seconds FROM api_cache WHERE cache_key = :k');
    $stmt->execute([':k' => $cacheKey]);
    $row = $stmt->fetch();
    if ($row && (time() - (int)$row['fetched_at']) < (int)$row['ttl_seconds']) {
        $decoded = json_decode($row['payload'], true);
        if (is_array($decoded)) return $decoded;
    }
    return null;
}

function saveBundleToCache(PDO $pdo, string $cacheKey, array $bundle, int $ttl): void
{
    $encoded = json_encode($bundle, JSON_UNESCAPED_UNICODE);
    if ($encoded === false) return;
    $pdo->prepare(
        'INSERT INTO api_cache (cache_key, payload, fetched_at, ttl_seconds)
         VALUES (:k, :p, :f, :t)
         ON CONFLICT(cache_key) DO UPDATE SET payload = excluded.payload, fetched_at = excluded.fetched_at, ttl_seconds = excluded.ttl_seconds'
    )->execute([
        ':k' => $cacheKey,
        ':p' => $encoded,
        ':f' => time(),
        ':t' => $ttl,
    ]);
}
