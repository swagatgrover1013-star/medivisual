<?php
// ── CORS & Headers ─────────────────────────────────────────────────────────────
header('Content-Type: application/json');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit; }

// ── Database ───────────────────────────────────────────────────────────────────
$dbFile = __DIR__ . '/medivisual.db';
try {
    $pdo = new PDO('sqlite:' . $dbFile);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Database connection failed: ' . $e->getMessage()]);
    exit;
}

// ── Create Tables ──────────────────────────────────────────────────────────────
$pdo->exec("
    CREATE TABLE IF NOT EXISTS tasks (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        client    TEXT    NOT NULL,
        project   TEXT    DEFAULT '',
        dept      TEXT    NOT NULL,
        employee  TEXT    NOT NULL,
        task      TEXT    NOT NULL,
        estHours  REAL    DEFAULT 2,
        priority  TEXT    DEFAULT 'Medium',
        status    TEXT    DEFAULT 'Pending',
        dueDate   TEXT    DEFAULT '',
        brief     TEXT    DEFAULT '',
        createdAt TEXT    DEFAULT (date('now'))
    );
    CREATE TABLE IF NOT EXISTS timelogs (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        date      TEXT    NOT NULL,
        employee  TEXT    NOT NULL,
        dept      TEXT    NOT NULL,
        client    TEXT    NOT NULL,
        task      TEXT    NOT NULL,
        start     TEXT    DEFAULT '',
        end       TEXT    DEFAULT '',
        hours     REAL    NOT NULL,
        estHours  REAL    DEFAULT 2,
        notes     TEXT    DEFAULT ''
    );
");

// ── Routing ────────────────────────────────────────────────────────────────────
$action = isset($_GET['action']) ? trim($_GET['action']) : '';
$method = $_SERVER['REQUEST_METHOD'];
$body   = json_decode(file_get_contents('php://input'), true) ?? [];

// Parse: "tasks/123" → resource="tasks", id=123
$parts    = explode('/', $action, 2);
$resource = $parts[0] ?? '';
$id       = isset($parts[1]) ? (int)$parts[1] : null;

function respond($data, $code = 200) {
    http_response_code($code);
    echo json_encode($data);
    exit;
}

function fail($msg, $code = 400) {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

// ── Tasks ──────────────────────────────────────────────────────────────────────
if ($resource === 'tasks') {

    if ($method === 'GET' && $id === null) {
        // List all tasks
        $rows = $pdo->query("SELECT * FROM tasks ORDER BY id DESC")->fetchAll();
        respond($rows);
    }

    if ($method === 'POST' && $id === null) {
        // Create task
        $required = ['client', 'dept', 'employee', 'task'];
        foreach ($required as $f) {
            if (empty($body[$f])) fail("Missing required field: $f");
        }
        $stmt = $pdo->prepare("
            INSERT INTO tasks (client, project, dept, employee, task, estHours, priority, status, dueDate, brief, createdAt)
            VALUES (:client, :project, :dept, :employee, :task, :estHours, :priority, :status, :dueDate, :brief, :createdAt)
        ");
        $stmt->execute([
            ':client'    => $body['client'],
            ':project'   => $body['project']  ?? '',
            ':dept'      => $body['dept'],
            ':employee'  => $body['employee'],
            ':task'      => $body['task'],
            ':estHours'  => $body['estHours'] ?? 2,
            ':priority'  => $body['priority'] ?? 'Medium',
            ':status'    => $body['status']   ?? 'Pending',
            ':dueDate'   => $body['dueDate']  ?? '',
            ':brief'     => $body['brief']    ?? '',
            ':createdAt' => date('Y-m-d'),
        ]);
        $new = $pdo->query("SELECT * FROM tasks WHERE id = " . $pdo->lastInsertId())->fetch();
        respond($new, 201);
    }

    if ($method === 'PUT' && $id !== null) {
        // Update task
        $row = $pdo->query("SELECT * FROM tasks WHERE id = $id")->fetch();
        if (!$row) fail("Task not found", 404);

        $merged = array_merge($row, array_filter($body, fn($v) => $v !== null && $v !== ''));
        // Allow empty string for dueDate/brief/project
        foreach (['dueDate', 'brief', 'project'] as $k) {
            if (array_key_exists($k, $body)) $merged[$k] = $body[$k];
        }

        $stmt = $pdo->prepare("
            UPDATE tasks SET
                client   = :client,
                project  = :project,
                dept     = :dept,
                employee = :employee,
                task     = :task,
                estHours = :estHours,
                priority = :priority,
                status   = :status,
                dueDate  = :dueDate,
                brief    = :brief
            WHERE id = :id
        ");
        $stmt->execute([
            ':client'   => $merged['client'],
            ':project'  => $merged['project']  ?? '',
            ':dept'     => $merged['dept'],
            ':employee' => $merged['employee'],
            ':task'     => $merged['task'],
            ':estHours' => $merged['estHours'] ?? 2,
            ':priority' => $merged['priority'] ?? 'Medium',
            ':status'   => $merged['status']   ?? 'Pending',
            ':dueDate'  => $merged['dueDate']  ?? '',
            ':brief'    => $merged['brief']    ?? '',
            ':id'       => $id,
        ]);
        $updated = $pdo->query("SELECT * FROM tasks WHERE id = $id")->fetch();
        respond($updated);
    }

    if ($method === 'DELETE' && $id !== null) {
        $row = $pdo->query("SELECT id FROM tasks WHERE id = $id")->fetch();
        if (!$row) fail("Task not found", 404);
        $pdo->exec("DELETE FROM tasks WHERE id = $id");
        respond(['success' => true]);
    }

    fail("Unknown tasks action", 400);
}

// ── Time Logs ──────────────────────────────────────────────────────────────────
if ($resource === 'timelogs') {

    if ($method === 'GET' && $id === null) {
        $rows = $pdo->query("SELECT * FROM timelogs ORDER BY date DESC, id DESC")->fetchAll();
        respond($rows);
    }

    if ($method === 'POST' && $id === null) {
        $required = ['date', 'employee', 'dept', 'client', 'task', 'hours'];
        foreach ($required as $f) {
            if (!isset($body[$f]) || $body[$f] === '') fail("Missing required field: $f");
        }
        $stmt = $pdo->prepare("
            INSERT INTO timelogs (date, employee, dept, client, task, start, end, hours, estHours, notes)
            VALUES (:date, :employee, :dept, :client, :task, :start, :end, :hours, :estHours, :notes)
        ");
        $stmt->execute([
            ':date'     => $body['date'],
            ':employee' => $body['employee'],
            ':dept'     => $body['dept'],
            ':client'   => $body['client'],
            ':task'     => $body['task'],
            ':start'    => $body['start']    ?? '',
            ':end'      => $body['end']      ?? '',
            ':hours'    => (float)$body['hours'],
            ':estHours' => (float)($body['estHours'] ?? 2),
            ':notes'    => $body['notes']    ?? '',
        ]);
        $new = $pdo->query("SELECT * FROM timelogs WHERE id = " . $pdo->lastInsertId())->fetch();
        respond($new, 201);
    }

    if ($method === 'DELETE' && $id !== null) {
        $row = $pdo->query("SELECT id FROM timelogs WHERE id = $id")->fetch();
        if (!$row) fail("Log not found", 404);
        $pdo->exec("DELETE FROM timelogs WHERE id = $id");
        respond(['success' => true]);
    }

    fail("Unknown timelogs action", 400);
}

fail("Unknown action: $action", 404);
