<?php
// login stuff: sessions, role checking, CSRF protection, lock pag sobrang daming mali sa password, at audit log

const MIN_PASSWORD = 8;
const MAX_LOGIN_FAILS = 5;
const LOCK_SECONDS = 60;

function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (isset($_SESSION['uid'])) {
            $u = row('SELECT * FROM users WHERE id = ? AND active = 1', [$_SESSION['uid']]);
            // pag na-deactivate yung account or napalitan yung password, logout agad
            if ($u && hash_equals($_SESSION['pw'] ?? '', substr($u['password_hash'], -12))) {
                $user = $u;
            } else {
                $_SESSION = [];
            }
        }
    }
    return $user;
}

function login_user(array $u): void
{
    session_regenerate_id(true);
    $_SESSION = [
        'uid' => $u['id'],
        'pw' => substr($u['password_hash'], -12),
        'csrf' => bin2hex(random_bytes(32)),
    ];
}

function is_api(): bool
{
    return strpos($_SERVER['SCRIPT_NAME'], '/api/') !== false;
}

/** hinihinto yung page pag hindi tama yung role mo (pag walang role na binigay, kahit ano okay) */
function require_login(string ...$roles): array
{
    $u = current_user();
    if (!$u) {
        if (is_api()) json_out(['error' => 'Login required'], 401);
        redirect('login.php?next=' . urlencode($_SERVER['REQUEST_URI']));
    }
    if ($u['must_change'] && basename($_SERVER['SCRIPT_NAME']) !== 'password.php') {
        if (is_api()) json_out(['error' => 'Password change required'], 403);
        redirect('password.php');
    }
    if ($roles && !in_array($u['role'], $roles, true)) {
        if (is_api()) json_out(['error' => 'Not allowed'], 403);
        http_response_code(403);
        $code = 403;
        $message = 'You do not have permission to view this page.';
        require __DIR__ . '/error_page.php';
        exit;
    }
    return $u;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf'] ?? '');
    if (!$sent || !hash_equals($_SESSION['csrf'] ?? '', $sent)) {
        if (is_api()) json_out(['error' => 'Invalid or missing form token; reload the page.'], 400);
        http_response_code(400);
        $code = 400;
        $message = 'Invalid form token. Reload the page and try again.';
        require __DIR__ . '/error_page.php';
        exit;
    }
}

function password_problem(string $pw): ?string
{
    return strlen($pw) < MIN_PASSWORD ? 'Password must be at least ' . MIN_PASSWORD . ' characters.' : null;
}

function audit(string $action, string $detail = '', ?array $user = null): void
{
    $user = $user ?? current_user();
    q('INSERT INTO audit_log (time, user_id, who, action, detail, ip) VALUES (?, ?, ?, ?, ?, ?)',
      [now_dt(), $user['id'] ?? null, $user['username'] ?? null, $action, mb_substr($detail, 0, 1000), client_ip()]);
}

function login_blocked(string $key): bool
{
    $until = val('SELECT locked_until FROM login_failures WHERE `key` = ?', [$key]);
    return $until && strtotime($until) > time();
}

function record_login_failure(string $key): void
{
    q('INSERT INTO login_failures (`key`, count) VALUES (?, 1) ON DUPLICATE KEY UPDATE count = count + 1', [$key]);
    if ((int)val('SELECT count FROM login_failures WHERE `key` = ?', [$key]) >= MAX_LOGIN_FAILS) {
        q('UPDATE login_failures SET locked_until = ?, count = 0 WHERE `key` = ?', [now_dt(LOCK_SECONDS), $key]);
    }
}

function clear_login_failures(string $key): void
{
    q('DELETE FROM login_failures WHERE `key` = ?', [$key]);
}
