<?php

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/jwt.php';

function sendJson($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function getJsonBody() {
    $raw = file_get_contents('php://input');
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function requireUser() {
    $token = getBearerToken();
    if (!$token) {
        sendJson(['error' => 'Brak tokena autoryzacji (Bearer JWT).'], 401);
    }
    $payload = verifyJwt($token);
    if (!$payload) {
        sendJson(['error' => 'Token JWT jest nieprawidłowy lub wygasł.'], 401);
    }
    return $payload;
}

$method = $_SERVER['REQUEST_METHOD'];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$path = rtrim($path, '/');

try {
    $pdo = getDbConnection();

    // 1. Sprawdzenie działania API
    if ($method === 'GET' && $path === '/api/health') {
        sendJson([
            'status' => 'ok',
            'app' => 'StudyFlow REST API',
            'php' => PHP_VERSION
        ]);
    }

    // 2. Słowniki (grupy i przedmioty) do formularzy w Angularze
    if ($method === 'GET' && $path === '/api/meta') {
        $groups = $pdo->query('SELECT id, name, group_type FROM study_groups ORDER BY name')->fetchAll();
        $subjects = $pdo->query('SELECT id, name, short_name FROM subjects ORDER BY name')->fetchAll();
        sendJson(['groups' => $groups, 'subjects' => $subjects]);
    }

    // 3. Rejestracja użytkownika
    if ($method === 'POST' && $path === '/api/register') {
        $body = getJsonBody();
        $email = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';
        $firstName = trim($body['first_name'] ?? '');
        $lastName = trim($body['last_name'] ?? '');
        $role = strtoupper($body['role'] ?? 'STUDENT');
        $groupId = isset($body['group_id']) ? (int)$body['group_id'] : 1;

        if (!$email || !$password || !$firstName || !$lastName) {
            sendJson(['error' => 'Wypełnij wszystkie wymagane pola.'], 400);
        }
        if (!in_array($role, ['STUDENT', 'STAROSTA'], true)) {
            $role = 'STUDENT';
        }

        $check = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $check->execute([$email]);
        if ($check->fetch()) {
            sendJson(['error' => 'Użytkownik z tym adresem e-mail już istnieje.'], 409);
        }

        $hash = password_hash($password, PASSWORD_BCRYPT);
        $stmt = $pdo->prepare(
            'INSERT INTO users (email, password_hash, first_name, last_name, role) VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$email, $hash, $firstName, $lastName, $role]);
        $userId = (int)$pdo->lastInsertId();

        if ($groupId > 0) {
            $stmtG = $pdo->prepare('INSERT IGNORE INTO user_groups (user_id, group_id) VALUES (?, ?)');
            $stmtG->execute([$userId, $groupId]);
        }

        $groupsStmt = $pdo->prepare(
            'SELECT sg.id, sg.name, sg.group_type FROM study_groups sg
             JOIN user_groups ug ON sg.id = ug.group_id WHERE ug.user_id = ?'
        );
        $groupsStmt->execute([$userId]);
        $userGroups = $groupsStmt->fetchAll();

        $token = createJwt([
            'user_id' => $userId,
            'email'   => $email,
            'role'    => $role
        ]);

        sendJson([
            'message' => 'Konto zostało utworzone.',
            'token' => $token,
            'user' => [
                'id' => $userId,
                'email' => $email,
                'first_name' => $firstName,
                'last_name' => $lastName,
                'role' => $role,
                'groups' => $userGroups
            ]
        ], 201);
    }

    // 4. Logowanie użytkownika (zwraca JWT)
    if ($method === 'POST' && $path === '/api/login') {
        $body = getJsonBody();
        $email = trim($body['email'] ?? '');
        $password = $body['password'] ?? '';

        if (!$email || !$password) {
            sendJson(['error' => 'Podaj e-mail oraz hasło.'], 400);
        }

        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !password_verify($password, $user['password_hash'])) {
            sendJson(['error' => 'Nieprawidłowy e-mail lub hasło.'], 401);
        }

        $groupsStmt = $pdo->prepare(
            'SELECT sg.id, sg.name, sg.group_type FROM study_groups sg
             JOIN user_groups ug ON sg.id = ug.group_id WHERE ug.user_id = ?'
        );
        $groupsStmt->execute([$user['id']]);
        $userGroups = $groupsStmt->fetchAll();

        $token = createJwt([
            'user_id' => (int)$user['id'],
            'email'   => $user['email'],
            'role'    => $user['role']
        ]);

        sendJson([
            'token' => $token,
            'user' => [
                'id' => (int)$user['id'],
                'email' => $user['email'],
                'first_name' => $user['first_name'],
                'last_name' => $user['last_name'],
                'role' => $user['role'],
                'groups' => $userGroups
            ]
        ]);
    }

    // 5. Pobieranie zadań (hybrydowe filtrowanie: GLOBAL + GROUP + PRIVATE)
    if ($method === 'GET' && $path === '/api/tasks') {
        $auth = requireUser();
        $uid = (int)$auth['user_id'];
        $scopeFilter = isset($_GET['scope']) ? strtoupper($_GET['scope']) : '';

        $sql = "
            SELECT t.id, t.title, t.description, t.deadline, t.location,
                   t.scope, t.status, t.subject_id, t.group_id, t.author_id,
                   s.name AS subject_name, s.short_name AS subject_short,
                   g.name AS group_name,
                   CONCAT(u.first_name, ' ', u.last_name) AS author_name
            FROM tasks t
            LEFT JOIN subjects s ON t.subject_id = s.id
            LEFT JOIN study_groups g ON t.group_id = g.id
            JOIN users u ON t.author_id = u.id
            WHERE (
                t.scope = 'GLOBAL'
                OR (t.scope = 'PRIVATE' AND t.author_id = :uid1)
                OR (t.scope = 'GROUP' AND t.group_id IN (
                    SELECT group_id FROM user_groups WHERE user_id = :uid2
                ))
            )
        ";

        $params = [':uid1' => $uid, ':uid2' => $uid];

        if (in_array($scopeFilter, ['GLOBAL', 'GROUP', 'PRIVATE'], true)) {
            $sql .= " AND t.scope = :scope";
            $params[':scope'] = $scopeFilter;
        }

        $sql .= " ORDER BY t.deadline ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        sendJson($stmt->fetchAll());
    }

    // 6. Dodawanie nowego zadania z weryfikacją uprawnień zasięgu
    if ($method === 'POST' && $path === '/api/tasks') {
        $auth = requireUser();
        $body = getJsonBody();

        $title = trim($body['title'] ?? '');
        $description = trim($body['description'] ?? '');
        $deadline = trim($body['deadline'] ?? '');
        $location = trim($body['location'] ?? '');
        $scope = strtoupper($body['scope'] ?? 'PRIVATE');
        $subjectId = !empty($body['subject_id']) ? (int)$body['subject_id'] : null;
        $groupId = !empty($body['group_id']) ? (int)$body['group_id'] : null;

        if (!$title || !$deadline) {
            sendJson(['error' => 'Tytuł oraz termin (deadline) są wymagane.'], 400);
        }
        if (!in_array($scope, ['GLOBAL', 'GROUP', 'PRIVATE'], true)) {
            sendJson(['error' => 'Nieprawidłowy zasięg zadania.'], 400);
        }
        if ($scope === 'GLOBAL' && $auth['role'] !== 'STAROSTA') {
            sendJson(['error' => 'Tylko starosta (administrator) może dodawać terminy globalne.'], 403);
        }
        if ($scope === 'GROUP' && !$groupId) {
            sendJson(['error' => 'Dla zadania grupowego należy wybrać grupę.'], 400);
        }
        if ($scope !== 'GROUP') {
            $groupId = null;
        }

        // Konwersja formatu z HTML datetime-local (YYYY-MM-DDTHH:MM -> YYYY-MM-DD HH:MM:SS)
        $deadline = str_replace('T', ' ', $deadline);
        if (strlen($deadline) === 16) {
            $deadline .= ':00';
        }

        $stmt = $pdo->prepare(
            'INSERT INTO tasks (title, description, deadline, location, scope, status, subject_id, group_id, author_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $title,
            $description !== '' ? $description : null,
            $deadline,
            $location !== '' ? $location : null,
            $scope,
            'TODO',
            $subjectId,
            $groupId,
            (int)$auth['user_id']
        ]);

        sendJson([
            'message' => 'Zadanie zostało dodane.',
            'id' => (int)$pdo->lastInsertId()
        ], 201);
    }

    // 7. Zmiana statusu zadania (TODO / IN_PROGRESS / DONE)
    if ($method === 'PATCH' && preg_match('#^/api/tasks/(\d+)$#', $path, $matches)) {
        $auth = requireUser();
        $taskId = (int)$matches[1];
        $body = getJsonBody();
        $status = strtoupper($body['status'] ?? '');

        if (!in_array($status, ['TODO', 'IN_PROGRESS', 'DONE'], true)) {
            sendJson(['error' => 'Dozwolone statusy: TODO, IN_PROGRESS, DONE.'], 400);
        }

        $stmt = $pdo->prepare('UPDATE tasks SET status = ? WHERE id = ?');
        $stmt->execute([$status, $taskId]);
        sendJson(['message' => 'Zaktualizowano status zadania.', 'status' => $status]);
    }

    // 8. Usuwanie zadania
    if ($method === 'DELETE' && preg_match('#^/api/tasks/(\d+)$#', $path, $matches)) {
        $auth = requireUser();
        $taskId = (int)$matches[1];

        $stmt = $pdo->prepare('SELECT author_id FROM tasks WHERE id = ?');
        $stmt->execute([$taskId]);
        $task = $stmt->fetch();

        if (!$task) {
            sendJson(['error' => 'Nie znaleziono zadania.'], 404);
        }
        if ((int)$task['author_id'] !== (int)$auth['user_id'] && $auth['role'] !== 'STAROSTA') {
            sendJson(['error' => 'Brak uprawnień do usunięcia tego zadania.'], 403);
        }

        $del = $pdo->prepare('DELETE FROM tasks WHERE id = ?');
        $del->execute([$taskId]);
        sendJson(['message' => 'Zadanie zostało usunięte.']);
    }

    sendJson(['error' => 'Nie znaleziono endpointu: ' . $path], 404);

} catch (Exception $e) {
    sendJson(['error' => 'Błąd serwera: ' . $e->getMessage()], 500);
}
