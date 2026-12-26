<?php
/**
 * 数据库连接：凭据从站点根的「配置.md」读取（该文件已被 nginx 拦截，公网 404）
 */
require_once __DIR__ . '/config.php';

function db_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = ['name' => '', 'user' => '', 'pass' => ''];
    $file = APP_ROOT . '/配置.md';
    if (!is_file($file) || !is_readable($file)) {
        return $cfg;
    }
    $lines = explode("\n", str_replace("\r", '', (string)file_get_contents($file)));
    $map = ['数据库名' => 'name', '用户' => 'user', '密码' => 'pass'];
    foreach ($lines as $i => $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        foreach ($map as $label => $key) {
            if (strpos($line, $label) !== 0) {
                continue;
            }
            $rest = trim(str_replace(['：', ':', ' '], '', substr($line, strlen($label))));
            if ($rest !== '') {
                $cfg[$key] = $rest;
            } elseif (isset($lines[$i + 1]) && trim($lines[$i + 1]) !== '') {
                $cfg[$key] = trim($lines[$i + 1]);
            }
        }
    }
    return $cfg;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $c = db_config();
    if ($c['name'] === '') {
        http_response_code(500);
        exit('数据库配置缺失');
    }
    $pdo = new PDO(
        "mysql:host=127.0.0.1;dbname={$c['name']};charset=utf8mb4",
        $c['user'],
        $c['pass'],
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    return $pdo;
}