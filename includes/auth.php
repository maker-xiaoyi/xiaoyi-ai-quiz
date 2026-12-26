<?php
/**
 * 登录态：session + 当前用户 + 自动登录（selector/validator 双段令牌）
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    if (PHP_VERSION_ID >= 70300) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => $https,
        ]);
    } else {
        session_set_cookie_params(0, '/; samesite=Lax', '', $https, true);
    }
    session_name('XYTIKU_SID');
    session_start();
}

const REMEMBER_COOKIE = 'xy_remember';
const REMEMBER_DAYS   = 30;

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
}

/* ---------- 当前用户 ---------- */
function current_user(): ?array
{
    static $resolved = false;
    static $user = null;
    if ($resolved) {
        return $user;
    }
    $resolved = true;

    if (!empty($_SESSION['uid'])) {
        $st = db()->prepare('SELECT * FROM users WHERE id = ? AND status = 1 LIMIT 1');
        $st->execute([(int)$_SESSION['uid']]);
        $row = $st->fetch();
        if ($row) {
            $user = $row;
            return $user;
        }
        unset($_SESSION['uid']);
    }

    if (!empty($_COOKIE[REMEMBER_COOKIE])) {
        $row = remember_try((string)$_COOKIE[REMEMBER_COOKIE]);
        if ($row) {
            $_SESSION['uid'] = (int)$row['id'];
            $user = $row;
        }
    }
    return $user;
}

function is_admin(): bool
{
    $u = current_user();
    return $u && (int)$u['role'] === 1;
}

function require_login(): array
{
    $u = current_user();
    if (!$u) {
        flash_set('请先登录', 'warn');
        redirect('/login.php');
    }
    return $u;
}

function require_admin(): array
{
    $u = require_login();
    if ((int)$u['role'] !== 1) {
        http_response_code(403);
        exit('无权访问');
    }
    return $u;
}

/* ---------- 登录 / 退出 ---------- */
function do_login(int $userId, bool $remember): void
{
    session_regenerate_id(true);
    $_SESSION['uid'] = $userId;
    db()->prepare('UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?')
        ->execute([substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45), $userId]);
    if ($remember) {
        remember_issue($userId);
    } else {
        remember_clear_current();
    }
}

function do_logout(): void
{
    remember_clear_current();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', (bool)($p['secure'] ?? false), (bool)($p['httponly'] ?? true));
    }
    session_destroy();
}

/* ---------- 自动登录令牌 ---------- */
function remember_issue(int $userId): void
{
    $selector  = bin2hex(random_bytes(9));   // 18 字符
    $validator = bin2hex(random_bytes(32));  // 64 字符，只在 cookie 里
    $expires   = date('Y-m-d H:i:s', time() + REMEMBER_DAYS * 86400);

    db()->prepare('INSERT INTO auth_tokens (user_id, selector, validator_hash, expires_at, user_agent, created_at) VALUES (?, ?, ?, ?, ?, NOW())')
        ->execute([$userId, $selector, hash('sha256', $validator), $expires, substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255)]);

    // 顺手清掉该用户的过期令牌，避免堆积
    db()->prepare('DELETE FROM auth_tokens WHERE expires_at < NOW()')->execute();

    setcookie(REMEMBER_COOKIE, $selector . '.' . $validator, [
        'expires'  => time() + REMEMBER_DAYS * 86400,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);
}

function remember_try(string $raw): ?array
{
    $parts = explode('.', $raw, 2);
    if (count($parts) !== 2 || strlen($parts[0]) < 10 || strlen($parts[1]) < 20) {
        return null;
    }
    list($selector, $validator) = $parts;

    $st = db()->prepare('SELECT t.*, u.status AS u_status FROM auth_tokens t JOIN users u ON u.id = t.user_id WHERE t.selector = ? LIMIT 1');
    $st->execute([$selector]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    if (strtotime((string)$row['expires_at']) < time() || (int)$row['u_status'] !== 1) {
        db()->prepare('DELETE FROM auth_tokens WHERE id = ?')->execute([$row['id']]);
        return null;
    }
    if (!hash_equals((string)$row['validator_hash'], hash('sha256', $validator))) {
        // 令牌被篡改或重放：整条销毁
        db()->prepare('DELETE FROM auth_tokens WHERE id = ?')->execute([$row['id']]);
        return null;
    }

    // 轮换 validator + 滑动续期
    $newValidator = bin2hex(random_bytes(32));
    $newExpires   = date('Y-m-d H:i:s', time() + REMEMBER_DAYS * 86400);
    db()->prepare('UPDATE auth_tokens SET validator_hash = ?, expires_at = ?, last_used_at = NOW() WHERE id = ?')
        ->execute([hash('sha256', $newValidator), $newExpires, $row['id']]);
    setcookie(REMEMBER_COOKIE, $selector . '.' . $newValidator, [
        'expires'  => time() + REMEMBER_DAYS * 86400,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => is_https(),
    ]);

    $st = db()->prepare('SELECT * FROM users WHERE id = ? AND status = 1 LIMIT 1');
    $st->execute([$row['user_id']]);
    $user = $st->fetch();
    return $user ?: null;
}

function remember_clear_current(): void
{
    if (!empty($_COOKIE[REMEMBER_COOKIE])) {
        $parts = explode('.', (string)$_COOKIE[REMEMBER_COOKIE], 2);
        if ($parts[0] !== '') {
            db()->prepare('DELETE FROM auth_tokens WHERE selector = ?')->execute([$parts[0]]);
        }
        setcookie(REMEMBER_COOKIE, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => is_https(),
        ]);
    }
}

function remember_revoke_all(int $userId): void
{
    db()->prepare('DELETE FROM auth_tokens WHERE user_id = ?')->execute([$userId]);
}