<?php
declare(strict_types=1);

/**
 * Free Real-Time Formula 1 Live Timing Client (ASP.NET Core SignalR over HTTP LongPolling)
 * Connects directly to https://livetiming.formula1.com/signalrcore with ZERO paid API keys.
 * Provides live TimingData, Gaps/Intervals, Mini-Sectors, Tyres, Pits, Weather, TrackStatus,
 * RaceControlMessages, DriverList, and TeamRadio MP3 links during live F1 sessions.
 */

function stripUtf8Bom(string $raw): string
{
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        return substr($raw, 3);
    }
    return $raw;
}

function parseLapTimeStringToSeconds(?string $str): ?float
{
    if (!$str) return null;
    $s = trim($str);
    if ($s === '') return null;
    if (preg_match('/^(\d+):(\d+(?:\.\d+)?)$/', $s, $m)) {
        return round(((int)$m[1]) * 60 + (float)$m[2], 3);
    }
    if (is_numeric($s)) {
        return round((float)$s, 3);
    }
    return null;
}

function parseF1GapString(?string $raw): array
{
    $s = trim((string)$raw);
    if ($s === '' || strtoupper($s) === 'LAP') {
        return ['gap' => null, 'lapsDown' => 0];
    }
    if (preg_match('/^\+?(\d+)\s*L(?:AP)?S?$/i', $s, $m)) {
        return ['gap' => null, 'lapsDown' => (int)$m[1]];
    }
    $clean = ltrim($s, '+');
    if (is_numeric($clean)) {
        return ['gap' => max(0.0, round((float)$clean, 3)), 'lapsDown' => 0];
    }
    return ['gap' => null, 'lapsDown' => 0];
}

/**
 * Lightweight (~450 bytes) real-time check of Formula 1's active session via SessionInfo.json (free, no auth).
 */
function fetchF1LiveSessionInfo(PDO $pdo): ?array
{
    $cacheKey = 'f1_lt_session_info';
    $now = time();
    $stmt = $pdo->prepare('SELECT payload, fetched_at, ttl_seconds FROM api_cache WHERE cache_key = :k');
    $stmt->execute([':k' => $cacheKey]);
    $row = $stmt->fetch();
    if ($row && ($now - (int)$row['fetched_at']) < (int)$row['ttl_seconds']) {
        $dec = json_decode($row['payload'], true);
        if (is_array($dec)) return $dec;
    }

    if (!function_exists('curl_init')) return null;

    $ch = curl_init('https://livetiming.formula1.com/static/SessionInfo.json');
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT => 'BestHTTP',
    ];
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if ($raw === false || $code === 0) {
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    }
    curl_close($ch);

    if ($raw === false || $code < 200 || $code >= 300) {
        return $row ? (json_decode($row['payload'], true) ?: null) : null;
    }

    $decoded = json_decode(stripUtf8Bom((string)$raw), true);
    if (!is_array($decoded)) return null;

    $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
    if ($encoded !== false) {
        $pdo->prepare(
            'INSERT INTO api_cache (cache_key, payload, fetched_at, ttl_seconds)
             VALUES (:k, :p, :f, :t)
             ON CONFLICT(cache_key) DO UPDATE SET payload = excluded.payload, fetched_at = excluded.fetched_at, ttl_seconds = excluded.ttl_seconds'
        )->execute([':k' => $cacheKey, ':p' => $encoded, ':f' => $now, ':t' => 15]);
    }
    return $decoded;
}

/**
 * Reads the live deep-merged SignalR Core snapshot from our persistent local Node.js Live Bridge
 * (127.0.0.1:8001) in ~2ms with ZERO upstream requests to Formula 1 servers.
 */
function fetchSnapshotFromLocalBridge(bool $force = false): ?array
{
    if (!function_exists('curl_init')) return null;
    $base = rtrim(getenv('LIVE_BRIDGE_URL') ?: 'http://127.0.0.1:8001', '/');
    $url = $base . '/snapshot' . ($force ? '?force=1' : '');

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 600,
        CURLOPT_TIMEOUT => $force ? 10 : 2,
    ]);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $code < 200 || $code >= 300) return null;
    $dec = json_decode((string)$raw, true);
    if (is_array($dec) && !empty($dec['available']) && is_array($dec['snapshot'] ?? null)) {
        return $dec['snapshot'];
    }
    return null;
}

/**
 * Fetches a complete live timing snapshot:
 * 1) First reads our persistent local SignalR Core SSE Live Bridge (1 connection per race, <2ms, 0 ban risk).
 * 2) Falls back to a direct one-shot SignalR Core pull only if the local bridge isn't running.
 */
function fetchF1SignalRCoreSnapshot(bool $force = false): ?array
{
    $bridgeSnap = fetchSnapshotFromLocalBridge($force);
    if (is_array($bridgeSnap) && !empty($bridgeSnap['TimingData'])) {
        return $bridgeSnap;
    }

    if (!function_exists('curl_init')) return null;

    $rs = "\x1e";
    $ch = curl_init();
    $baseOpts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_USERAGENT => 'BestHTTP',
        CURLOPT_COOKIEFILE => '', // enables in-memory cookie jar on this handle (AWSALB sticky cookies)
        CURLOPT_ENCODING => '',
    ];
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $baseOpts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }

    $execReq = function (string $method, string $url, ?string $body = null, array $headers = []) use ($ch, $baseOpts): array {
        curl_reset($ch);
        $opts = $baseOpts;
        $opts[CURLOPT_URL] = $url;
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if (count($headers) > 0) {
            $opts[CURLOPT_HTTPHEADER] = $headers;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false || $code === 0) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        return [$code, is_string($raw) ? $raw : ''];
    };

    // 1. Negotiate SignalR Core connection token
    [$code, $negRaw] = $execReq('POST', 'https://livetiming.formula1.com/signalrcore/negotiate?negotiateVersion=1', '');
    if ($code < 200 || $code >= 300) {
        curl_close($ch);
        return null;
    }
    $neg = json_decode($negRaw, true);
    $token = $neg['connectionToken'] ?? '';
    if ($token === '') {
        curl_close($ch);
        return null;
    }

    $pollUrl = 'https://livetiming.formula1.com/signalrcore?id=' . urlencode($token);
    $plainHdr = ['Content-Type: text/plain;charset=UTF-8'];

    // 2. Handshake
    [$hsCode] = $execReq('POST', $pollUrl, json_encode(['protocol' => 'json', 'version' => 1]) . $rs, $plainHdr);
    if ($hsCode < 200 || $hsCode >= 300) {
        curl_close($ch);
        return null;
    }

    // 3. Initial poll (consumes handshake ack)
    $execReq('GET', $pollUrl);

    // 4. Subscribe to all free live timing topics
    $topics = [
        'SessionInfo',
        'DriverList',
        'TimingData',
        'TimingAppData',
        'LapCount',
        'WeatherData',
        'TrackStatus',
        'RaceControlMessages',
        'TeamRadio',
    ];
    $subPayload = json_encode([
        'type' => 1,
        'invocationId' => '1',
        'target' => 'Subscribe',
        'arguments' => [$topics],
    ]) . $rs;
    [$subCode] = $execReq('POST', $pollUrl, $subPayload, $plainHdr);
    if ($subCode < 200 || $subCode >= 300) {
        curl_close($ch);
        return null;
    }

    // 5. Read snapshot response (retry once if first poll only returned handshake {})
    $snapshot = null;
    for ($attempt = 0; $attempt < 2; $attempt++) {
        [$pCode, $pBody] = $execReq('GET', $pollUrl);
        if ($pCode < 200 || $pCode >= 300 || $pBody === '') continue;
        $frames = array_filter(explode($rs, $pBody), fn($x) => trim($x) !== '');
        foreach ($frames as $frame) {
            $msg = json_decode($frame, true);
            if (is_array($msg) && ($msg['type'] ?? 0) === 3 && ($msg['invocationId'] ?? '') === '1' && is_array($msg['result'] ?? null)) {
                $snapshot = $msg['result'];
                break 2;
            }
        }
    }

    // 6. Gracefully close SignalR Core session
    $execReq('DELETE', $pollUrl);
    curl_close($ch);

    return $snapshot;
}

/**
 * Normalizes a live F1 SignalR Core snapshot into the exact unified bundle format used by the frontend.
 */
function buildBundleFromF1SignalRSnapshot(PDO $pdo, array $snap, array $sessions, bool $isLive): array
{
    $si = is_array($snap['SessionInfo'] ?? null) ? $snap['SessionInfo'] : [];
    $meeting = is_array($si['Meeting'] ?? null) ? $si['Meeting'] : [];
    $sessionKey = (int)($si['Key'] ?? 0);
    $sessionPath = trim((string)($si['Path'] ?? ''), '/');
    if ($sessionPath !== '') {
        $sessionPath .= '/';
    }

    $sessionMeta = [
        'session_key' => $sessionKey,
        'session_name' => (string)($si['Name'] ?? $si['Type'] ?? 'Race'),
        'country_name' => (string)($meeting['Country']['Name'] ?? ''),
        'location' => (string)($meeting['Location'] ?? ''),
        'circuit_short_name' => (string)($meeting['Circuit']['ShortName'] ?? $meeting['Location'] ?? ''),
        'date_start' => (string)($si['StartDate'] ?? ''),
        'date_end' => (string)($si['EndDate'] ?? ''),
        'year' => (int)substr((string)($si['StartDate'] ?? gmdate('Y')), 0, 4),
    ];

    $lapCount = is_array($snap['LapCount'] ?? null) ? $snap['LapCount'] : [];
    $currentLap = max(1, (int)($lapCount['CurrentLap'] ?? 1));
    $totalLaps = max($currentLap, (int)($lapCount['TotalLaps'] ?? 58));

    // Drivers from DriverList
    $driversRaw = is_array($snap['DriverList'] ?? null) ? $snap['DriverList'] : [];
    $drivers = [];
    foreach ($driversRaw as $numKey => $d) {
        if (!is_array($d) || $numKey === '_kf') continue;
        $num = (int)($d['RacingNumber'] ?? $numKey);
        if ($num <= 0) continue;
        $hex = !empty($d['TeamColour']) ? ('#' . ltrim((string)$d['TeamColour'], '#')) : '#E10600';
        $drivers[$num] = [
            'driver_number' => $num,
            'name_acronym' => (string)($d['Tla'] ?? $num),
            'full_name' => (string)($d['FullName'] ?? trim(($d['FirstName'] ?? '') . ' ' . ($d['LastName'] ?? ''))),
            'first_name' => (string)($d['FirstName'] ?? ''),
            'last_name' => (string)($d['LastName'] ?? ''),
            'team_name' => (string)($d['TeamName'] ?? ''),
            'team_colour' => $hex,
            'headshot_url' => (string)($d['HeadshotUrl'] ?? ''),
        ];
    }

    // Current tyre compound per driver from TimingAppData
    $appLines = is_array($snap['TimingAppData']['Lines'] ?? null) ? $snap['TimingAppData']['Lines'] : [];
    $compoundByDriver = [];
    foreach ($appLines as $numKey => $line) {
        if (!is_array($line)) continue;
        $num = (int)($line['RacingNumber'] ?? $numKey);
        $stints = $line['Stints'] ?? [];
        if (is_array($stints) && count($stints) > 0) {
            $lastStint = end($stints);
            if (is_array($lastStint) && !empty($lastStint['Compound'])) {
                $compoundByDriver[$num] = strtoupper((string)$lastStint['Compound']);
            }
        }
    }

    // Live TimingData: positions, gaps, intervals, pit stops, last lap time, and mini-sector progress!
    $timingLines = is_array($snap['TimingData']['Lines'] ?? null) ? $snap['TimingData']['Lines'] : [];
    $rows = [];
    $lapDurSum = 0.0;
    $lapDurCount = 0;
    $leaderProgress = 0.0;

    foreach ($timingLines as $numKey => $line) {
        if (!is_array($line) || $numKey === '_kf') continue;
        $num = (int)($line['RacingNumber'] ?? $numKey);
        if ($num <= 0) continue;

        if (!isset($drivers[$num])) {
            $drivers[$num] = [
                'driver_number' => $num,
                'name_acronym' => (string)$num,
                'full_name' => 'Driver #' . $num,
                'first_name' => '',
                'last_name' => '',
                'team_name' => '',
                'team_colour' => '#E10600',
                'headshot_url' => '',
            ];
        }

        $pos = (int)($line['Position'] ?? $line['Line'] ?? 99);
        $retired = !empty($line['Retired']) || !empty($line['Stopped']);
        $pits = (int)($line['NumberOfPitStops'] ?? 0);
        $lastLapSec = parseLapTimeStringToSeconds($line['LastLapTime']['Value'] ?? null);
        if ($lastLapSec !== null && $lastLapSec > 55 && $lastLapSec < 140) {
            $lapDurSum += $lastLapSec;
            $lapDurCount++;
        }

        $gapParsed = parseF1GapString($line['GapToLeader'] ?? null);
        $intParsed = parseF1GapString($line['IntervalToPositionAhead']['Value'] ?? null);

        // Estimate exact sub-lap progress from P1's mini-sectors (Segments)
        if ($pos === 1 && is_array($line['Sectors'] ?? null)) {
            $totalSegs = 0;
            $doneSegs = 0;
            foreach ($line['Sectors'] as $sec) {
                $segs = is_array($sec['Segments'] ?? null) ? $sec['Segments'] : [];
                foreach ($segs as $sg) {
                    $totalSegs++;
                    $stVal = (int)($sg['Status'] ?? 0);
                    if ($stVal > 0) $doneSegs++;
                }
            }
            if ($totalSegs > 0) {
                $leaderProgress = round(max(0.0, min(0.98, $doneSegs / $totalSegs)), 3);
            }
        }

        $rows[] = [
            'driver_number' => $num,
            'position' => $pos,
            'compound' => $compoundByDriver[$num] ?? 'MEDIUM',
            'pits' => $pits,
            'lap_duration' => $lastLapSec,
            'raw_gap' => $gapParsed['gap'],
            'raw_int' => $intParsed['gap'],
            'laps_down' => $gapParsed['lapsDown'],
            'retired' => $retired,
        ];
    }

    $avgLapSeconds = $lapDurCount > 0 ? round($lapDurSum / $lapDurCount, 1) : 90.0;

    usort($rows, function ($a, $b) {
        if ($a['retired'] !== $b['retired']) return $a['retired'] <=> $b['retired'];
        return $a['position'] <=> $b['position'] ?: $a['driver_number'] <=> $b['driver_number'];
    });

    $standingsOut = [];
    $compactCp = [];
    $prevGap = 0.0;
    foreach ($rows as $idx => $r) {
        $rank = $idx + 1;
        $retired = (bool)$r['retired'];
        if ($retired) {
            $gapSec = null;
            $intSec = null;
            $lapsDown = 0;
            $gapRu = 'Сход';
            $gapEn = 'OUT';
        } elseif ($idx === 0) {
            $gapSec = 0.0;
            $intSec = 0.0;
            $lapsDown = 0;
            $gapRu = 'Лидер';
            $gapEn = 'Leader';
            $prevGap = 0.0;
        } else {
            $lapsDown = (int)$r['laps_down'];
            if ($r['raw_gap'] !== null) {
                $gapSec = $r['raw_gap'];
            } elseif ($lapsDown > 0) {
                $gapSec = round($lapsDown * $avgLapSeconds + ($r['raw_int'] ?? 1.0), 3);
            } elseif ($r['raw_int'] !== null) {
                $gapSec = round($prevGap + $r['raw_int'], 3);
            } else {
                $gapSec = round($prevGap + 1.0, 3);
            }
            if ($gapSec < $prevGap + 0.05) {
                $gapSec = round($prevGap + 0.05, 3);
            }
            $intSec = $r['raw_int'] !== null ? $r['raw_int'] : round($gapSec - $prevGap, 3);
            $lapsDown = max($lapsDown, (int)floor($gapSec / max(60.0, $avgLapSeconds)));
            if ($lapsDown >= 1) {
                $gapRu = $lapsDown === 1 ? '+1 круг' : ($lapsDown <= 4 ? "+{$lapsDown} круга" : "+{$lapsDown} кругов");
                $gapEn = $lapsDown === 1 ? '+1 lap' : "+{$lapsDown} laps";
            } else {
                $gapRu = '+' . number_format($gapSec, 3) . ' с';
                $gapEn = '+' . number_format($gapSec, 3) . 's';
            }
            $prevGap = $gapSec;
        }

        $standingsOut[] = [
            'driver_number' => $r['driver_number'],
            'position' => $rank,
            'compound' => $r['compound'],
            'pits' => $r['pits'],
            'lap_duration' => $r['lap_duration'],
            'retired' => $retired,
            'gap_sec' => $gapSec,
            'laps_down' => $lapsDown,
            'gap_ru' => $gapRu,
            'gap_en' => $gapEn,
        ];
        $compactCp[] = [$r['driver_number'], $rank, $gapSec, $intSec, $lapsDown, $retired ? 1 : 0];
    }

    // Weather
    $wRaw = is_array($snap['WeatherData'] ?? null) ? $snap['WeatherData'] : [];
    $weatherSamples = [[
        'date' => gmdate('c'),
        'air_temp' => round((float)($wRaw['AirTemp'] ?? 24.0), 1),
        'track_temp' => round((float)($wRaw['TrackTemp'] ?? 30.0), 1),
        'humidity' => round((float)($wRaw['Humidity'] ?? 55), 0),
        'wind_speed' => round((float)($wRaw['WindSpeed'] ?? 1.5), 1),
        'rainfall' => (int)($wRaw['Rainfall'] ?? 0),
    ]];

    // TrackStatus + RaceControlMessages
    $events = [];
    $rcMsgs = is_array($snap['RaceControlMessages']['Messages'] ?? null) ? $snap['RaceControlMessages']['Messages'] : [];
    foreach ($rcMsgs as $idx => $rc) {
        if (!is_array($rc)) continue;
        $msg = trim((string)($rc['Message'] ?? ''));
        if ($msg === '') continue;
        $cat = (string)($rc['Category'] ?? '');
        $flag = strtoupper((string)($rc['Flag'] ?? ''));
        $lap = max(1, min($totalLaps, (int)($rc['Lap'] ?? $currentLap)));
        $upper = strtoupper($msg);

        $kind = 'flag';
        if ($cat === 'SafetyCar' || str_contains($upper, 'SAFETY CAR')) $kind = 'safety_car';
        elseif (str_contains($upper, 'PENALTY')) $kind = 'penalty';
        elseif (str_contains($upper, 'INVESTIGATION') || str_contains($upper, 'NOTED') || str_contains($upper, 'INCIDENT') || str_contains($upper, 'DELETED')) $kind = 'incident';

        $events[] = [
            'id' => "lt-rc-{$idx}",
            'type' => $kind,
            'flag' => $flag,
            'lap' => $lap,
            'date' => (string)($rc['Utc'] ?? ''),
            'message_ru' => translateRaceControlToRu($msg),
            'message_en' => $msg,
        ];
    }

    // Inject active TrackStatus override if yellow/SC/red is currently active
    $tsStatus = (string)($snap['TrackStatus']['Status'] ?? '1');
    if (in_array($tsStatus, ['2', '4', '5', '6', '7'], true)) {
        $mapStatus = [
            '2' => ['flag', 'YELLOW', 'Жёлтые флаги на трассе', 'Yellow flag'],
            '4' => ['safety_car', 'YELLOW', 'На трассе автомобиль безопасности', 'Safety Car deployed'],
            '5' => ['flag', 'RED', 'Красный флаг — заезд остановлен', 'Red flag'],
            '6' => ['safety_car', 'YELLOW', 'Режим виртуального автомобиля безопасности', 'Virtual Safety Car deployed'],
            '7' => ['safety_car', 'YELLOW', 'Завершение режима виртуального автомобиля безопасности', 'Virtual Safety Car ending'],
        ][$tsStatus];
        $events[] = [
            'id' => 'lt-track-status-now',
            'type' => $mapStatus[0],
            'flag' => $mapStatus[1],
            'lap' => $currentLap,
            'date' => gmdate('c'),
            'message_ru' => $mapStatus[2],
            'message_en' => $mapStatus[3],
        ];
    }

    // Live TeamRadio captures -> direct livetiming.formula1.com/static/{Path}{Capture.Path} MP3 URLs
    $radios = [];
    $captures = is_array($snap['TeamRadio']['Captures'] ?? null) ? $snap['TeamRadio']['Captures'] : [];
    foreach ($captures as $idx => $cap) {
        if (!is_array($cap)) continue;
        $num = (int)($cap['RacingNumber'] ?? 0);
        $relPath = ltrim((string)($cap['Path'] ?? ''), '/');
        if ($num <= 0 || $relPath === '' || $sessionPath === '') continue;
        $drv = $drivers[$num] ?? [
            'name_acronym' => (string)$num,
            'full_name' => 'Driver #' . $num,
            'team_name' => '',
            'team_colour' => '#E10600',
        ];
        $fullUrl = "https://livetiming.formula1.com/static/{$sessionPath}{$relPath}";
        $sector = $leaderProgress < 0.334 ? 1 : ($leaderProgress < 0.667 ? 2 : 3);
        $radios[] = [
            'id' => "lt-radio-{$idx}",
            'lap' => $currentLap,
            'lap_progress' => $leaderProgress,
            'sector' => $sector,
            'race_pos' => round($currentLap + $leaderProgress, 3),
            'phase' => 'race',
            'date' => (string)($cap['Utc'] ?? ''),
            'driver_number' => $num,
            'driver_acronym' => $drv['name_acronym'],
            'driver_name' => $drv['full_name'],
            'team_name' => $drv['team_name'],
            'team_colour' => $drv['team_colour'],
            'recording_url' => $fullUrl,
            'transcript_ru' => buildRadioContext($drv['name_acronym'], $currentLap, $totalLaps, 'ru', 'race'),
            'transcript_en' => buildRadioContext($drv['name_acronym'], $currentLap, $totalLaps, 'en', 'race'),
        ];
    }

    // Real GPS track outline from cached GitHub f1-circuits.geojson
    $trackPoints = buildRealCircuitPoints($pdo, $sessionMeta);
    if (count($trackPoints) < 20) {
        $rawFb = [];
        for ($i = 0; $i < 120; $i++) {
            $a = ($i / 120) * M_PI * 2;
            $rawFb[] = [0.42 * cos($a) + 0.08 * cos(2 * $a), 0.34 * sin($a) + 0.06 * sin(3 * $a)];
        }
        $trackPoints = resampleClosedArcLength($rawFb, 240);
    }

    // Populate current lap slot (and adjacent lap fallback) so frontend telemetry engine works identically
    $lapStandings = [(string)$currentLap => $standingsOut];
    $lapTelemetry = [(string)$currentLap => [$compactCp]];
    $lapDurations = [(string)$currentLap => $avgLapSeconds];

    return [
        'available' => count($standingsOut) > 0,
        'isLive' => $isLive,
        'source' => 'f1_signalrcore',
        'serverTime' => gmdate('c'),
        'liveCurrentLap' => $currentLap,
        'liveCurrentProgress' => $leaderProgress,
        'session' => $sessionMeta,
        'sessions' => $sessions,
        'totalLaps' => $totalLaps,
        'avgLapSeconds' => $avgLapSeconds,
        'checkpointsPerLap' => 1,
        'lapDurations' => $lapDurations,
        'drivers' => array_values($drivers),
        'trackPoints' => $trackPoints,
        'weather' => $weatherSamples,
        'events' => $events,
        'teamRadio' => $radios,
        'lapStandings' => $lapStandings,
        'lapTelemetry' => $lapTelemetry,
    ];
}
