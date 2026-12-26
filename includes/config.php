<?php
/**
 * 小易AI智能题库 · 全局配置
 */
define('APP_NAME', '小易AI智能题库');
define('APP_VERSION', '1.0');
define('APP_ROOT', dirname(__DIR__));

date_default_timezone_set('Asia/Shanghai');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

// 站点密钥：邮箱验证码等敏感值用它做 HMAC，即使数据库泄露也无法反推
// ⚠️ 部署时必须修改：改成你自己随机生成的 64 位十六进制字符串（可用 bin2hex(random_bytes(32)) 生成），切勿使用示例值！
define('APP_SECRET', 'CHANGE_ME_TO_YOUR_OWN_RANDOM_SECRET');

// 开发调试时打开；生产保持 false，避免把路径/栈信息吐给访客
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);