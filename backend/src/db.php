<?php
declare(strict_types=1);

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dbDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db';
    if (!is_dir($dbDir)) {
        mkdir($dbDir, 0777, true);
    }

    $dbPath = $dbDir . DIRECTORY_SEPARATOR . 'app.sqlite';
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // Migrate cleanly from legacy v1 single-user schema while preserving api_cache
    $hasUsers = (bool)$pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn();
    if (!$hasUsers) {
        $pdo->exec('PRAGMA foreign_keys = OFF;');
        foreach (['profile', 'transactions', 'quiz_attempts', 'quiz_sessions', 'predictions', 'race_state', 'dotd_votes', 'auth_tokens'] as $tbl) {
            $pdo->exec("DROP TABLE IF EXISTS {$tbl};");
        }
        $pdo->exec('PRAGMA foreign_keys = ON;');
    }

    $initSqlPath = $dbDir . DIRECTORY_SEPARATOR . 'init.sql';
    if (file_exists($initSqlPath)) {
        $sql = file_get_contents($initSqlPath);
        if ($sql !== false && trim($sql) !== '') {
            $pdo->exec($sql);
        }
    }

    ensureTransactionGrouping($pdo);
    seedQuizBank($pdo);
    return $pdo;
}

function ensureTransactionGrouping(PDO $pdo): void
{
    $cols = $pdo->query("PRAGMA table_info(transactions)")->fetchAll(PDO::FETCH_COLUMN, 1);
    if (!in_array('group_key', $cols, true)) {
        $pdo->exec('ALTER TABLE transactions ADD COLUMN group_key TEXT DEFAULT NULL;');
    }

    // Compact any legacy per-question quiz rows into one daily summary row per user
    $legacy = $pdo->query(
        "SELECT user_id, substr(created_at, 1, 10) AS d, SUM(amount) AS total, MAX(created_at) AS latest
         FROM transactions
         WHERE kind = 'quiz_win' AND group_key IS NULL
         GROUP BY user_id, d"
    )->fetchAll();

    foreach ($legacy as $row) {
        $uid = (int)$row['user_id'];
        $d = (string)$row['d'];
        $total = (int)$row['total'];
        $latest = (string)$row['latest'];
        $gk = "quiz:{$d}";
        $pdo->prepare("DELETE FROM transactions WHERE user_id = :uid AND kind = 'quiz_win' AND group_key IS NULL AND substr(created_at, 1, 10) = :d")
            ->execute([':uid' => $uid, ':d' => $d]);
        $pdo->prepare(
            'INSERT INTO transactions (user_id, group_key, amount, reason_ru, reason_en, kind, created_at)
             VALUES (:uid, :gk, :amt, :ru, :en, "quiz_win", :now)'
        )->execute([
            ':uid' => $uid,
            ':gk' => $gk,
            ':amt' => $total,
            ':ru' => 'Викторина дня',
            ':en' => 'Daily quiz',
            ':now' => $latest,
        ]);
    }
}

function seedQuizBank(PDO $pdo): void
{
    $quizCount = (int)$pdo->query('SELECT COUNT(*) FROM quiz_questions')->fetchColumn();
    if ($quizCount >= 27) {
        return;
    }

    $pdo->exec('DELETE FROM quiz_questions');
    $questions = getHistoricalQuizSeed();
    $stmt = $pdo->prepare(
        'INSERT INTO quiz_questions
         (question_ru, question_en, options_ru, options_en, correct_index, explanation_ru, explanation_en, year, difficulty)
         VALUES (:q_ru, :q_en, :o_ru, :o_en, :idx, :exp_ru, :exp_en, :yr, :diff)'
    );
    foreach ($questions as $q) {
        $stmt->execute([
            ':q_ru' => $q['q_ru'],
            ':q_en' => $q['q_en'],
            ':o_ru' => json_encode($q['o_ru'], JSON_UNESCAPED_UNICODE),
            ':o_en' => json_encode($q['o_en'], JSON_UNESCAPED_UNICODE),
            ':idx' => $q['idx'],
            ':exp_ru' => $q['exp_ru'],
            ':exp_en' => $q['exp_en'],
            ':yr' => $q['year'],
            ':diff' => $q['diff'],
        ]);
    }
}

function createAuthToken(PDO $pdo, int $userId): string
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('INSERT INTO auth_tokens (token, user_id, created_at) VALUES (:t, :uid, :now)')
        ->execute([':t' => $token, ':uid' => $userId, ':now' => gmdate('c')]);
    return $token;
}

function getBearerToken(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        $header = $headers['Authorization'] ?? $headers['authorization'] ?? '';
    }
    if (preg_match('/Bearer\s+([a-fA-F0-9]{32,128})/', (string)$header, $m)) {
        return $m[1];
    }
    return null;
}

function getUserByToken(PDO $pdo, ?string $token): ?array
{
    if (!$token) {
        return null;
    }
    $stmt = $pdo->prepare(
        'SELECT u.* FROM auth_tokens t
         JOIN users u ON u.id = t.user_id
         WHERE t.token = :t LIMIT 1'
    );
    $stmt->execute([':t' => $token]);
    $user = $stmt->fetch();
    return $user ?: null;
}

function sanitizeUserForClient(array $u): array
{
    unset($u['password_hash']);
    $u['id'] = (int)$u['id'];
    $u['balance'] = (int)$u['balance'];
    $u['sound_enabled'] = (int)$u['sound_enabled'];
    return $u;
}

function recordUserTransaction(
    PDO $pdo,
    int $userId,
    int $amount,
    string $reasonRu,
    string $reasonEn,
    string $kind = 'info',
    ?string $groupKey = null
): int {
    $now = gmdate('c');
    $pdo->prepare('UPDATE users SET balance = MAX(0, balance + :delta), updated_at = :now WHERE id = :uid')
        ->execute([':delta' => $amount, ':now' => $now, ':uid' => $userId]);

    if ($groupKey !== null) {
        $find = $pdo->prepare('SELECT id, amount FROM transactions WHERE user_id = :uid AND group_key = :gk LIMIT 1');
        $find->execute([':uid' => $userId, ':gk' => $groupKey]);
        $existing = $find->fetch();
        if ($existing) {
            $pdo->prepare(
                'UPDATE transactions
                 SET amount = amount + :delta, reason_ru = :ru, reason_en = :en, created_at = :now
                 WHERE id = :id'
            )->execute([
                ':delta' => $amount,
                ':ru' => $reasonRu,
                ':en' => $reasonEn,
                ':now' => $now,
                ':id' => (int)$existing['id'],
            ]);
            $stmt = $pdo->prepare('SELECT balance FROM users WHERE id = :uid');
            $stmt->execute([':uid' => $userId]);
            return (int)$stmt->fetchColumn();
        }
    }

    $pdo->prepare(
        'INSERT INTO transactions (user_id, group_key, amount, reason_ru, reason_en, kind, created_at)
         VALUES (:uid, :gk, :amount, :ru, :en, :kind, :now)'
    )->execute([
        ':uid' => $userId,
        ':gk' => $groupKey,
        ':amount' => $amount,
        ':ru' => $reasonRu,
        ':en' => $reasonEn,
        ':kind' => $kind,
        ':now' => $now,
    ]);

    $stmt = $pdo->prepare('SELECT balance FROM users WHERE id = :uid');
    $stmt->execute([':uid' => $userId]);
    return (int)$stmt->fetchColumn();
}

function getUserTransactions(PDO $pdo, int $userId, int $limit = 20): array
{
    $stmt = $pdo->prepare(
        'SELECT id, amount, reason_ru, reason_en, kind, created_at
         FROM transactions WHERE user_id = :uid ORDER BY created_at DESC, id DESC LIMIT :lim'
    );
    $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
    $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function getQuizStepReward(int $stepIndex): int
{
    // 9 questions: 1-3 -> 20 CR, 4-6 -> 35 CR, 7-9 -> 60 CR
    if ($stepIndex < 3) return 20;
    if ($stepIndex < 6) return 35;
    return 60;
}

function getHistoricalQuizSeed(): array
{
    return [
        // 9 Easy
        [
            'year' => 1950, 'diff' => 'easy',
            'q_ru' => 'Кто выиграл самую первую гонку чемпионата мира Формулы-1 в Сильверстоуне в 1950 году?',
            'q_en' => 'Who won the very first Formula 1 World Championship race at Silverstone in 1950?',
            'o_ru' => ['Джузеппе Фарина', 'Хуан Мануэль Фанхио', 'Альберто Аскари', 'Стирлинг Мосс'],
            'o_en' => ['Giuseppe Farina', 'Juan Manuel Fangio', 'Alberto Ascari', 'Stirling Moss'],
            'idx' => 0,
            'exp_ru' => 'Джузеппе Фарина за рулём Alfa Romeo 158 выиграл Гран-при Великобритании 13 мая 1950 года и стал первым чемпионом мира.',
            'exp_en' => 'Giuseppe Farina won the 1950 British GP in an Alfa Romeo 158 and became the inaugural World Champion.',
        ],
        [
            'year' => 1976, 'diff' => 'easy',
            'q_ru' => 'На каком автодроме Ники Лауда пережил аварию в 1976 году и вернулся на старт спустя шесть недель?',
            'q_en' => 'At which circuit did Niki Lauda suffer his 1976 crash before returning six weeks later?',
            'o_ru' => ['Монца', 'Нюрбургринг Нордшляйфе', 'Спа-Франкоршам', 'Остеррайхринг'],
            'o_en' => ['Monza', 'Nürburgring Nordschleife', 'Spa-Francorchamps', 'Österreichring'],
            'idx' => 1,
            'exp_ru' => 'Авария произошла 1 августа 1976 года на 22-километровой трассе Нюрбургринг Нордшляйфе.',
            'exp_en' => 'The crash took place on August 1, 1976 at the 22 km Nürburgring Nordschleife.',
        ],
        [
            'year' => 1988, 'diff' => 'easy',
            'q_ru' => 'Сколько гонок из 16 в сезоне 1988 года выиграл легендарный McLaren MP4/4?',
            'q_en' => 'How many races out of 16 did the dominant McLaren MP4/4 win in 1988?',
            'o_ru' => ['12', '14', '15', '16'],
            'o_en' => ['12', '14', '15', '16'],
            'idx' => 2,
            'exp_ru' => 'Айртон Сенна и Ален Прост выиграли 15 из 16 этапов; единственную победу у соперников взяла Ferrari в Монце.',
            'exp_en' => 'Ayrton Senna and Alain Prost won 15 of 16 races, losing only at Monza to Ferrari.',
        ],
        [
            'year' => 2007, 'diff' => 'easy',
            'q_ru' => 'Кто стал последним чемпионом мира Формулы-1 в составе Scuderia Ferrari?',
            'q_en' => 'Who was the most recent driver to win the Drivers World Championship with Scuderia Ferrari?',
            'o_ru' => ['Фелипе Масса', 'Кими Райкконен', 'Фернандо Алонсо', 'Себастьян Феттель'],
            'o_en' => ['Felipe Massa', 'Kimi Räikkönen', 'Fernando Alonso', 'Sebastian Vettel'],
            'idx' => 1,
            'exp_ru' => 'Кими Райкконен взял титул 2007 года с перевесом в одно очко над Хэмилтоном и Алонсо.',
            'exp_en' => 'Kimi Räikkönen clinched the 2007 title by one point over Hamilton and Alonso.',
        ],
        [
            'year' => 2008, 'diff' => 'easy',
            'q_ru' => 'В каком городе в 2008 году прошла первая в истории ночная гонка Формулы-1?',
            'q_en' => 'Which city hosted the first-ever Formula 1 night race in 2008?',
            'o_ru' => ['Бахрейн', 'Сингапур', 'Абу-Даби', 'Лас-Вегас'],
            'o_en' => ['Bahrain', 'Singapore', 'Abu Dhabi', 'Las Vegas'],
            'idx' => 1,
            'exp_ru' => 'Гран-при Сингапура 2008 на трассе Марина-Бэй открыл эру ночных гонок под прожекторами.',
            'exp_en' => 'The 2008 Singapore GP at Marina Bay became Formula 1’s first race under floodlights.',
        ],
        [
            'year' => 2014, 'diff' => 'easy',
            'q_ru' => 'Какая силовая установка пришла в Формулу-1 с началом гибридной эры в 2014 году?',
            'q_en' => 'Which power unit configuration debuted at the start of F1’s hybrid era in 2014?',
            'o_ru' => ['2.4L V8 атмосферный', '1.6L V6 турбо-гибрид', '2.0L R4 гибрид', '3.0L V10'],
            'o_en' => ['2.4L V8', '1.6L V6 turbo-hybrid', '2.0L inline-4 hybrid', '3.0L V10'],
            'idx' => 1,
            'exp_ru' => 'В 2014 году введены 1,6-литровые турбогибриды V6 с системами MGU-K и MGU-H.',
            'exp_en' => 'F1 transitioned to 1.6-litre turbocharged V6 hybrids with MGU-K and MGU-H in 2014.',
        ],
        [
            'year' => 2016, 'diff' => 'easy',
            'q_ru' => 'Кто объявил о завершении карьеры спустя 5 дней после завоевания титула 2016 года?',
            'q_en' => 'Who retired from F1 just five days after winning the 2016 World Championship?',
            'o_ru' => ['Себастьян Феттель', 'Нико Росберг', 'Дженсон Баттон', 'Фернандо Алонсо'],
            'o_en' => ['Sebastian Vettel', 'Nico Rosberg', 'Jenson Button', 'Fernando Alonso'],
            'idx' => 1,
            'exp_ru' => 'Нико Росберг обыграл Льюиса Хэмилтона в составе Mercedes и завершил выступления в Формуле-1.',
            'exp_en' => 'Nico Rosberg beat teammate Lewis Hamilton for the title and stepped away immediately.',
        ],
        [
            'year' => 2021, 'diff' => 'easy',
            'q_ru' => 'Кто прервал серию титулов Mercedes в личном зачёте на последнем круге Гран-при Абу-Даби 2021?',
            'q_en' => 'Who ended Mercedes’ streak of Drivers titles on the final lap in Abu Dhabi 2021?',
            'o_ru' => ['Шарль Леклер', 'Макс Ферстаппен', 'Серхио Перес', 'Ландо Норрис'],
            'o_en' => ['Charles Leclerc', 'Max Verstappen', 'Sergio Pérez', 'Lando Norris'],
            'idx' => 1,
            'exp_ru' => 'Макс Ферстаппен обогнал Льюиса Хэмилтона на последнем круге и завоевал свой первый титул.',
            'exp_en' => 'Max Verstappen passed Lewis Hamilton on the final lap to secure his maiden title.',
        ],
        [
            'year' => 2025, 'diff' => 'easy',
            'q_ru' => 'В какую команду перешёл семикратный чемпион Льюис Хэмилтон перед сезоном 2025 года?',
            'q_en' => 'Which team did seven-time World Champion Lewis Hamilton join for the 2025 season?',
            'o_ru' => ['Red Bull Racing', 'Aston Martin', 'Scuderia Ferrari', 'Williams'],
            'o_en' => ['Red Bull Racing', 'Aston Martin', 'Scuderia Ferrari', 'Williams'],
            'idx' => 2,
            'exp_ru' => 'После 12 сезонов в Mercedes Льюис Хэмилтон присоединился к Scuderia Ferrari.',
            'exp_en' => 'After 12 seasons with Mercedes, Lewis Hamilton moved to Scuderia Ferrari.',
        ],

        // 9 Medium
        [
            'year' => 1958, 'diff' => 'medium',
            'q_ru' => 'Какая команда стала первым обладателем Кубка конструкторов Формулы-1 в 1958 году?',
            'q_en' => 'Which team won the inaugural F1 Constructors Championship in 1958?',
            'o_ru' => ['Ferrari', 'Vanwall', 'Cooper', 'Maserati'],
            'o_en' => ['Ferrari', 'Vanwall', 'Cooper', 'Maserati'],
            'idx' => 1,
            'exp_ru' => 'Британская Vanwall со Стирлингом Моссом и Тони Бруксом выиграла первый в истории Кубок конструкторов.',
            'exp_en' => 'British constructor Vanwall took the inaugural Constructors crown with Moss and Brooks.',
        ],
        [
            'year' => 1968, 'diff' => 'medium',
            'q_ru' => 'Какая команда первой в Ф1 вывела болид в полной коммерческой спонсорской ливрее Gold Leaf в 1968 году?',
            'q_en' => 'Which team first ran a full commercial sponsor livery with Gold Leaf in 1968?',
            'o_ru' => ['McLaren', 'Brabham', 'Lotus', 'BRM'],
            'o_en' => ['McLaren', 'Brabham', 'Lotus', 'BRM'],
            'idx' => 2,
            'exp_ru' => 'Team Lotus Колина Чепмена заменила зелёный окрас на красно-бело-золотую ливрею Gold Leaf.',
            'exp_en' => 'Colin Chapman’s Team Lotus switched from British Racing Green to the Gold Leaf colours.',
        ],
        [
            'year' => 1984, 'diff' => 'medium',
            'q_ru' => 'С каким минимальным отрывом Ники Лауда опередил Алена Проста в борьбе за титул 1984 года?',
            'q_en' => 'By what margin did Niki Lauda beat Alain Prost to the 1984 Drivers Championship?',
            'o_ru' => ['0,5 очка', '1 очко', '2 очка', 'Равенство очков'],
            'o_en' => ['0.5 points', '1 point', '2 points', 'Tied on points'],
            'idx' => 0,
            'exp_ru' => 'Половина очка стала решающей из-за сокращённого дождевого Гран-при Монако 1984.',
            'exp_en' => 'Half a point decided the championship after the rain-halted 1984 Monaco GP.',
        ],
        [
            'year' => 1991, 'diff' => 'medium',
            'q_ru' => 'В составе какой команды Михаэль Шумахер дебютировал в Формуле-1 в Спа 1991?',
            'q_en' => 'For which team did Michael Schumacher make his F1 debut at Spa in 1991?',
            'o_ru' => ['Benetton', 'Jordan', 'Sauber', 'Tyrrell'],
            'o_en' => ['Benetton', 'Jordan', 'Sauber', 'Tyrrell'],
            'idx' => 1,
            'exp_ru' => 'Шумахер дебютировал за Jordan 191, квалифицировался 7-м и сразу перешёл в Benetton.',
            'exp_en' => 'Schumacher debuted in the Jordan 191, qualifying 7th before signing with Benetton.',
        ],
        [
            'year' => 1993, 'diff' => 'medium',
            'q_ru' => 'Кто проехал знаменитый «круг богов» в Донингтоне 1993, поднявшись с 5-го на 1-е место на первом круге?',
            'q_en' => 'Who drove the "Lap of the Gods" at Donington 1993, climbing from 5th to 1st on lap 1?',
            'o_ru' => ['Деймон Хилл', 'Ален Прост', 'Айртон Сенна', 'Мика Хаккинен'],
            'o_en' => ['Damon Hill', 'Alain Prost', 'Ayrton Senna', 'Mika Häkkinen'],
            'idx' => 2,
            'exp_ru' => 'Айртон Сенна обогнал четырёх соперников под дождём на первом же круге Гран-при Европы.',
            'exp_en' => 'Ayrton Senna passed four rivals in wet conditions on the opening lap of the European GP.',
        ],
        [
            'year' => 2009, 'diff' => 'medium',
            'q_ru' => 'Какая команда-дебютант выиграла оба титула в своём единственном сезоне 2009 года?',
            'q_en' => 'Which debut team won both World Championships in its single 2009 season?',
            'o_ru' => ['Toyota', 'BMW Sauber', 'Brawn GP', 'Force India'],
            'o_en' => ['Toyota', 'BMW Sauber', 'Brawn GP', 'Force India'],
            'idx' => 2,
            'exp_ru' => 'Brawn GP с двойным диффузором и Дженсоном Баттоном выиграла оба зачёта с первой попытки.',
            'exp_en' => 'Brawn GP swept both titles with its double diffuser and Jenson Button.',
        ],
        [
            'year' => 2011, 'diff' => 'medium',
            'q_ru' => 'В какой гонке 2011 года Дженсон Баттон победил, совершив 6 пит-стопов?',
            'q_en' => 'In which 2011 race did Jenson Button claim victory despite six pit stops?',
            'o_ru' => ['Гран-при Японии', 'Гран-при Канады', 'Гран-при Бразилии', 'Гран-при Малайзии'],
            'o_en' => ['Japanese GP', 'Canadian GP', 'Brazilian GP', 'Malaysian GP'],
            'idx' => 1,
            'exp_ru' => 'Дождевой Гран-при Канады 2011 длился более 4 часов и завершился обгоном Феттеля на последнем круге.',
            'exp_en' => 'The rain-interrupted 2011 Canadian GP ended with Button passing Vettel on the last lap.',
        ],
        [
            'year' => 2023, 'diff' => 'medium',
            'q_ru' => 'Кто стал единственным победителем не из Red Bull Racing за весь сезон 2023 года?',
            'q_en' => 'Who was the sole non-Red Bull Grand Prix winner in the 2023 F1 season?',
            'o_ru' => ['Льюис Хэмилтон', 'Шарль Леклер', 'Карлос Сайнс', 'Ландо Норрис'],
            'o_en' => ['Lewis Hamilton', 'Charles Leclerc', 'Carlos Sainz', 'Lando Norris'],
            'idx' => 2,
            'exp_ru' => 'Карлос Сайнс выиграл Гран-при Сингапура 2023 за Ferrari, тактически помогая Норрису с DRS.',
            'exp_en' => 'Carlos Sainz won the 2023 Singapore GP for Ferrari using tactical DRS management.',
        ],
        [
            'year' => 2024, 'diff' => 'medium',
            'q_ru' => 'Какая команда выиграла Кубок конструкторов 2024 года, прервав 26-летнее ожидание?',
            'q_en' => 'Which constructor won the 2024 Constructors title, ending a 26-year wait?',
            'o_ru' => ['Ferrari', 'McLaren', 'Mercedes', 'Aston Martin'],
            'o_en' => ['Ferrari', 'McLaren', 'Mercedes', 'Aston Martin'],
            'idx' => 1,
            'exp_ru' => 'McLaren с Ландо Норрисом и Оскаром Пиастри завоевала первый Кубок конструкторов с 1998 года.',
            'exp_en' => 'McLaren clinched its first Constructors Championship since 1998 with Norris and Piastri.',
        ],

        // 9 Hard
        [
            'year' => 1953, 'diff' => 'hard',
            'q_ru' => 'Какой пилот Ferrari дважды подряд стал чемпионом мира в 1952 и 1953 годах?',
            'q_en' => 'Which Ferrari driver won back-to-back World Championships in 1952 and 1953?',
            'o_ru' => ['Луиджи Фаджиоли', 'Альберто Аскари', 'Майк Хоторн', 'Питер Коллинз'],
            'o_en' => ['Luigi Fagioli', 'Alberto Ascari', 'Mike Hawthorn', 'Peter Collins'],
            'idx' => 1,
            'exp_ru' => 'Альберто Аскари на Ferrari 500 остаётся последним итальянским чемпионом Формулы-1.',
            'exp_en' => 'Alberto Ascari dominated in the Ferrari 500 and remains Italy’s most recent champion.',
        ],
        [
            'year' => 1979, 'diff' => 'hard',
            'q_ru' => 'Какой производитель одержал первую победу в Ф1 с турбомотором на Гран-при Франции 1979?',
            'q_en' => 'Which manufacturer claimed F1’s first turbocharged victory at the 1979 French GP?',
            'o_ru' => ['Renault', 'BMW', 'Porsche', 'Ferrari'],
            'o_en' => ['Renault', 'BMW', 'Porsche', 'Ferrari'],
            'idx' => 0,
            'exp_ru' => 'Жан-Пьер Жабуй принёс Renault первую победу турбомотора V6 на трассе Дижон-Пренуа.',
            'exp_en' => 'Jean-Pierre Jabouille secured Renault’s landmark turbo V6 victory at Dijon-Prenois.',
        ],
        [
            'year' => 1996, 'diff' => 'hard',
            'q_ru' => 'Сколько машин пересекло финишную черту в дождевом Гран-при Монако 1996 года?',
            'q_en' => 'How many cars crossed the finish line in the chaotic 1996 Monaco GP?',
            'o_ru' => ['3', '5', '7', '9'],
            'o_en' => ['3', '5', '7', '9'],
            'idx' => 0,
            'exp_ru' => 'До финиша добрались только Оливье Панис, Дэвид Култхард и Джонни Херберт.',
            'exp_en' => 'Only Olivier Panis, David Coulthard, and Johnny Herbert took the checkered flag.',
        ],
        [
            'year' => 1997, 'diff' => 'hard',
            'q_ru' => 'Какое уникальное событие случилось в квалификации Гран-при Европы 1997 года в Хересе?',
            'q_en' => 'What unique feat occurred during qualifying for the 1997 European GP at Jerez?',
            'o_ru' => ['Все болиды проехали по 1 кругу', 'Три пилота показали одинаковое время поула', 'Квалификацию провели на мокрой трассе за 10 минут', 'Стартовую решётку определила жеребьёвка'],
            'o_en' => ['Every car ran one lap', 'Three drivers set the exact same pole time', 'A 10-minute wet session', 'Grid drawn by lottery'],
            'idx' => 1,
            'exp_ru' => 'Вильнёв, Шумахер и Френтцен показали одинаковое время 1:21.072 с точностью до 0,001 секунды.',
            'exp_en' => 'Villeneuve, Schumacher, and Frentzen all recorded 1:21.072 to the thousandth.',
        ],
        [
            'year' => 2004, 'diff' => 'hard',
            'q_ru' => 'Сколько гонок выиграл Михаэль Шумахер в сезоне 2004 года за рулём Ferrari F2004?',
            'q_en' => 'How many races did Michael Schumacher win during the 2004 season in the Ferrari F2004?',
            'o_ru' => ['11', '13', '14', '15'],
            'o_en' => ['11', '13', '14', '15'],
            'idx' => 1,
            'exp_ru' => 'Шумахер выиграл 13 из 18 этапов 2004 года, оформив седьмой чемпионский титул.',
            'exp_en' => 'Schumacher won 13 of 18 Grands Prix in 2004 on his way to title number seven.',
        ],
        [
            'year' => 2020, 'diff' => 'hard',
            'q_ru' => 'На какой трассе Пьер Гасли завоевал свою первую победу в Формуле-1 в 2020 году?',
            'q_en' => 'At which circuit did Pierre Gasly claim his maiden Formula 1 victory in 2020?',
            'o_ru' => ['Монца', 'Имола', 'Стамбул-Парк', 'Сахир'],
            'o_en' => ['Monza', 'Imola', 'Istanbul Park', 'Sakhir'],
            'idx' => 0,
            'exp_ru' => 'В Монце Гасли удержал лидерство после красных флагов, опередив Карлоса Сайнса на 0,415 секунды.',
            'exp_en' => 'Gasly held off Carlos Sainz by 0.415s after a red-flag restart at Monza.',
        ],
        [
            'year' => 1970, 'diff' => 'hard',
            'q_ru' => 'Кто стал единственным в истории посмертным чемпионом мира Формулы-1 в 1970 году?',
            'q_en' => 'Who became Formula 1’s only posthumous World Champion in 1970?',
            'o_ru' => ['Йохен Риндт', 'Джим Кларк', 'Грэм Хилл', 'Франсуа Север'],
            'o_en' => ['Jochen Rindt', 'Jim Clark', 'Graham Hill', 'François Cevert'],
            'idx' => 0,
            'exp_ru' => 'Австриец Йохен Риндт на Lotus 72 создал достаточный запас очков до гибели в Монце, и никто не смог его догнать.',
            'exp_en' => 'Austrian driver Jochen Rindt had built an unassailable points lead in his Lotus 72.',
        ],
        [
            'year' => 1982, 'diff' => 'hard',
            'q_ru' => 'Сколько разных победителей гонок было в хаотичном сезоне 1982 года, когда титул взял Кеке Росберг?',
            'q_en' => 'How many different race winners were there in the unpredictable 1982 season won by Keke Rosberg?',
            'o_ru' => ['7', '9', '11', '13'],
            'o_en' => ['7', '9', '11', '13'],
            'idx' => 2,
            'exp_ru' => 'В 16 гонках 1982 года победили 11 разных пилотов, а Росберг стал чемпионом с одной победой.',
            'exp_en' => 'Eleven different drivers won across 16 races, and Rosberg won the title with just one victory.',
        ],
        [
            'year' => 2005, 'diff' => 'hard',
            'q_ru' => 'Сколько машин вышло на старт скандального Гран-при США 2005 года в Индианаполисе?',
            'q_en' => 'How many cars actually took the start in the controversial 2005 United States GP at Indianapolis?',
            'o_ru' => ['6', '8', '10', '12'],
            'o_en' => ['6', '8', '10', '12'],
            'idx' => 0,
            'exp_ru' => 'Из-за проблем с шинами Michelin все команды на этих покрышках свернули в боксы; стартовали лишь 6 машин на Bridgestone.',
            'exp_en' => 'All Michelin-shod teams withdrew after the formation lap, leaving only six Bridgestone runners.',
        ],
    ];
}
