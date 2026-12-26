<?php
/**
 * 极简 SMTP 客户端
 * 不依赖 composer / 额外扩展，只用 stream_socket_client + openssl
 * 支持：SSL 直连(465) / STARTTLS(587) / 明文(25)、AUTH LOGIN
 */

function smtp_config(): array
{
    return [
        'enabled'   => setting('mail_verify_enabled', '1') === '1',
        'host'      => trim(setting('smtp_host', '')),
        'port'      => (int)setting('smtp_port', '465'),
        'secure'    => strtolower(setting('smtp_secure', 'ssl')),  // ssl | tls | none
        'user'      => trim(setting('smtp_user', '')),
        'pass'      => setting('smtp_pass', ''),
        'from'      => trim(setting('smtp_from', '')),
        'from_name' => trim(setting('smtp_from_name', '')),
        'timeout'   => max(3, (int)setting('smtp_timeout', '10')),
    ];
}

/** 发件人地址：没单独配就用登录账号 */
function smtp_from_address(array $cfg): string
{
    if ($cfg['from'] !== '') {
        return $cfg['from'];
    }
    return $cfg['user'];
}

/** 配置是否完整到可以尝试发信 */
function smtp_configured(): bool
{
    $c = smtp_config();
    return $c['host'] !== '' && $c['port'] > 0 && smtp_from_address($c) !== '';
}

function _smtp_log(array &$log, string $dir, string $line): void
{
    $log[] = $dir . ' ' . $line;
}

/** 读一次（可能是多行）响应，返回 [code, text, raw] */
function _smtp_read($fp, int $timeout, array &$log): array
{
    stream_set_timeout($fp, $timeout);
    $raw = '';
    $code = 0;
    while (true) {
        $line = fgets($fp, 1024);
        if ($line === false) {
            $meta = stream_get_meta_data($fp);
            $raw .= $meta['timed_out'] ? '[timeout]' : '[eof]';
            break;
        }
        $raw .= $line;
        if (preg_match('/^(\d{3})([ -])(.*)$/', rtrim($line, "\r\n"), $m)) {
            $code = (int)$m[1];
            if ($m[2] === ' ') {
                break;   // 单行或最后一行
            }
        } else {
            break;
        }
    }
    _smtp_log($log, '<<', rtrim($raw));
    return [$code, trim($raw), $raw];
}

/** 发一条命令并校验期望码 */
function _smtp_cmd($fp, string $cmd, int $timeout, array &$log, array $expect = [250]): array
{
    _smtp_log($log, '>>', $cmd);
    fwrite($fp, $cmd . "\r\n");
    [$code, $text] = _smtp_read($fp, $timeout, $log);
    if (!in_array($code, $expect, true)) {
        return [false, $code, $text];
    }
    return [true, $code, $text];
}

function _smtp_b64_lines(string $s): string
{
    return rtrim(chunk_split(base64_encode($s), 76, "\r\n"));
}

function _smtp_header_encode(string $s, string $charset = 'UTF-8'): string
{
    if (preg_match('/^[\x20-\x7E]*$/', $s)) {
        return $s;
    }
    return '=?' . $charset . '?B?' . base64_encode($s) . '?=';
}

/**
 * 发一封 HTML + 纯文本的替代邮件
 * @return array{ok:bool, error:string, log:array}
 */
function smtp_send(string $to, string $subject, string $html, string $text = ''): array
{
    $cfg = smtp_config();
    $log = [];

    if (!smtp_configured()) {
        return ['ok' => false, 'error' => '邮件服务尚未配置（缺少 SMTP 服务器或发件邮箱）', 'log' => $log];
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'error' => '收件邮箱格式不正确', 'log' => $log];
    }
    if ($text === '') {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $html))));
    }

    $host   = $cfg['host'];
    $port   = $cfg['port'];
    $secure = $cfg['secure'];
    $from   = smtp_from_address($cfg);
    $fromNm = $cfg['from_name'] !== '' ? $cfg['from_name'] : $from;

    $isLocal = in_array(strtolower($host), ['127.0.0.1', 'localhost', '::1'], true);
    $sslOpts = [
        'verify_peer'       => !$isLocal,
        'verify_peer_name'  => !$isLocal,
        'allow_self_signed' => $isLocal,
    ];

    $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
    $ctx = stream_context_create(['ssl' => $sslOpts]);

    $errno = 0;
    $errstr = '';
    $fp = @stream_socket_client($target, $errno, $errstr, $cfg['timeout'], STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) {
        return ['ok' => false, 'error' => "连接 {$host}:{$port} 失败：{$errstr} ({$errno})", 'log' => $log];
    }
    stream_set_timeout($fp, $cfg['timeout']);

    try {
        [$code] = _smtp_read($fp, $cfg['timeout'], $log);
        if ($code !== 220) {
            throw new RuntimeException("服务器未就绪（{$code}）");
        }

        $ehlo = 'EHLO ' . (gethostname() ?: 'localhost');
        [$ok, $code, $resp] = _smtp_cmd($fp, $ehlo, $cfg['timeout'], $log, [250]);
        if (!$ok) {
            // 退回 HELO
            [$ok2, $code2, $resp2] = _smtp_cmd($fp, 'HELO ' . (gethostname() ?: 'localhost'), $cfg['timeout'], $log, [250]);
            if (!$ok2) {
                throw new RuntimeException("EHLO 失败（{$code}）：{$resp}");
            }
            $resp = $resp2;
        }

        // STARTTLS
        if ($secure === 'tls') {
            [$ok, $code, $resp] = _smtp_cmd($fp, 'STARTTLS', $cfg['timeout'], $log, [220]);
            if (!$ok) {
                throw new RuntimeException("STARTTLS 被拒绝（{$code}）：{$resp}");
            }
            $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
            if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
                $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            }
            if (!@stream_socket_enable_crypto($fp, true, $method)) {
                throw new RuntimeException('STARTTLS 握手失败');
            }
            _smtp_log($log, '--', 'TLS established');
            [$ok, $code, $resp] = _smtp_cmd($fp, $ehlo, $cfg['timeout'], $log, [250]);
            if (!$ok) {
                throw new RuntimeException("STARTTLS 后 EHLO 失败（{$code}）");
            }
        }

        // 鉴权（服务器宣告了 AUTH 才做）
        $needAuth = stripos($resp, 'AUTH') !== false;
        if ($needAuth && $cfg['user'] !== '') {
            [$ok, $code, $resp] = _smtp_cmd($fp, 'AUTH LOGIN', $cfg['timeout'], $log, [334]);
            if (!$ok) {
                throw new RuntimeException("AUTH LOGIN 不被接受（{$code}）：{$resp}");
            }
            [$ok, $code, $resp] = _smtp_cmd($fp, base64_encode($cfg['user']), $cfg['timeout'], $log, [334]);
            if (!$ok) {
                throw new RuntimeException("用户名被拒绝（{$code}）：{$resp}");
            }
            [$ok, $code, $resp] = _smtp_cmd($fp, base64_encode($cfg['pass']), $cfg['timeout'], $log, [235]);
            if (!$ok) {
                throw new RuntimeException("登录失败，请检查邮箱授权码（{$code}）：{$resp}");
            }
        }

        [$ok, $code, $resp] = _smtp_cmd($fp, 'MAIL FROM:<' . $from . '>', $cfg['timeout'], $log, [250]);
        if (!$ok) {
            throw new RuntimeException("MAIL FROM 被拒绝（{$code}）：{$resp}");
        }
        [$ok, $code, $resp] = _smtp_cmd($fp, 'RCPT TO:<' . $to . '>', $cfg['timeout'], $log, [250, 251]);
        if (!$ok) {
            throw new RuntimeException("收件人被拒绝（{$code}）：{$resp}");
        }
        [$ok, $code, $resp] = _smtp_cmd($fp, 'DATA', $cfg['timeout'], $log, [354]);
        if (!$ok) {
            throw new RuntimeException("DATA 被拒绝（{$code}）：{$resp}");
        }

        $boundary = 'b' . bin2hex(random_bytes(8));
        $domain = substr(strrchr($from, '@'), 1) ?: 'localhost';
        $headers = [
            'Date: ' . date('r'),
            'From: ' . _smtp_header_encode($fromNm) . ' <' . $from . '>',
            'To: <' . $to . '>',
            'Subject: ' . _smtp_header_encode($subject),
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $domain . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $body  = implode("\r\n", $headers) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= _smtp_b64_lines($text) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
        $body .= _smtp_b64_lines($html) . "\r\n\r\n";
        $body .= '--' . $boundary . "--\r\n";

        // 行首点号转义，再补结束符
        $body = preg_replace('/^\./m', '..', $body);
        _smtp_log($log, '>>', '[DATA ' . strlen($body) . ' bytes]');
        fwrite($fp, $body . "\r\n.\r\n");
        [$code, $resp] = _smtp_read($fp, $cfg['timeout'], $log);
        if ($code !== 250) {
            throw new RuntimeException("邮件未被接受（{$code}）：{$resp}");
        }

        @fwrite($fp, "QUIT\r\n");
        @fclose($fp);
        return ['ok' => true, 'error' => '', 'log' => $log];
    } catch (Throwable $e) {
        @fclose($fp);
        return ['ok' => false, 'error' => $e->getMessage(), 'log' => $log];
    }
}