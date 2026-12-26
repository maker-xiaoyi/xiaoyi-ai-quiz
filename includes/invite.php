<?php
/**
 * 邀请体系
 *
 * 规则：
 *  - 每个用户注册后自动获得一个专属邀请码（users.invite_code），全局唯一；
 *  - 别人注册时填这个码 → 建立邀请关系（invite_records）+ 双方按后台配置发次数；
 *  - 没填邀请码的注册就是没有邀请人：不建关系、不发奖励；
 *  - 邀请码不含易混字符（0/O/1/I/L），6 位，全部大写。
 */

/** 易读字符集：去掉 0 O 1 I L */
function invite_alphabet(): string
{
    return 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
}

/** 邀请码是否已被占用（用户专属码） */
function invite_code_taken(string $code): bool
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return true;
    }
    $st = db()->prepare('SELECT 1 FROM users WHERE invite_code = ? LIMIT 1');
    $st->execute([$code]);
    return (bool)$st->fetchColumn();
}

/** 生成一个没被占用的邀请码 */
function invite_code_generate(int $len = 6): string
{
    $ab = invite_alphabet();
    $max = strlen($ab) - 1;
    for ($try = 0; $try < 50; $try++) {
        $code = '';
        for ($i = 0; $i < $len; $i++) {
            $code .= $ab[random_int(0, $max)];
        }
        if (!invite_code_taken($code)) {
            return $code;
        }
    }
    return invite_code_generate($len + 2);
}

/**
 * 确保用户有专属邀请码，没有就生成并落库。
 * 返回该码；失败返回空串。
 */
function invite_code_ensure(int $uid): string
{
    if ($uid <= 0) {
        return '';
    }
    $pdo = db();
    $st = $pdo->prepare('SELECT invite_code FROM users WHERE id = ? LIMIT 1');
    $st->execute([$uid]);
    $cur = $st->fetchColumn();
    if (is_string($cur) && $cur !== '') {
        return $cur;
    }
    for ($try = 0; $try < 5; $try++) {
        $code = invite_code_generate();
        try {
            $pdo->prepare("UPDATE users SET invite_code = ? WHERE id = ? AND (invite_code IS NULL OR invite_code = '')")
                ->execute([$code, $uid]);
            $st->execute([$uid]);
            $now = $st->fetchColumn();
            if (is_string($now) && $now !== '') {
                return $now;
            }
        } catch (Throwable $e) {
            continue; // 撞唯一索引就换一个
        }
    }
    return '';
}

/** 邀请功能是否开启 */
function invite_enabled(): bool
{
    return setting_int('invite_enabled', 1) === 1;
}

/** 注册是否必须填邀请码（开启后没码注册不了，也就不存在默认归超管） */
function invite_required(): bool
{
    return setting_int('invite_required', 0) === 1;
}

/** 奖励配置：邀请人得多少、被邀请人额外得多少 */
function invite_reward_config(): array
{
    return [
        'inviter' => max(0, setting_int('invite_reward_inviter', 20)),
        'invitee' => max(0, setting_int('invite_reward_invitee', 10)),
    ];
}

/**
 * 按邀请码找邀请人，只认用户专属码。
 * 返回 ['id' => int, 'nickname' => string] 或 null。
 */
function invite_find_user(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') {
        return null;
    }
    $st = db()->prepare('SELECT id, nickname FROM users WHERE invite_code = ? AND status = 1 LIMIT 1');
    $st->execute([$code]);
    $row = $st->fetch();
    return $row ?: null;
}

/**
 * 记录一笔邀请关系。调用前请确保邀请人存在。
 * 同一被邀请人只能绑一次（invitee_id 唯一索引兜底）。
 */
function invite_record(int $inviterId, int $inviteeId, string $code, int $rewardInviter, int $rewardInvitee): int
{
    if ($inviterId <= 0 || $inviteeId <= 0 || $inviterId === $inviteeId) {
        throw new RuntimeException('邀请关系不合法');
    }
    $pdo = db();
    $pdo->prepare('INSERT INTO invite_records (inviter_id, invitee_id, code, reward_inviter, reward_invitee, created_at)
                   VALUES (?, ?, ?, ?, ?, NOW())')
        ->execute([$inviterId, $inviteeId, strtoupper($code), $rewardInviter, $rewardInvitee]);
    $pdo->prepare('UPDATE users SET invited_by = ? WHERE id = ? AND invited_by = 0')
        ->execute([$inviterId, $inviteeId]);
    return (int)$pdo->lastInsertId();
}

/** 用户的邀请战绩 */
function invite_stats(int $uid): array
{
    $st = db()->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(reward_inviter), 0) AS reward FROM invite_records WHERE inviter_id = ?');
    $st->execute([$uid]);
    $row = $st->fetch() ?: ['n' => 0, 'reward' => 0];
    return ['count' => (int)$row['n'], 'reward' => (int)$row['reward']];
}

/** 某人邀请来的用户列表 */
function invite_list(int $uid, int $limit = 50): array
{
    $limit = max(1, min(200, (int)$limit));
    $st = db()->prepare("SELECT r.id, r.code, r.reward_inviter, r.created_at, u.nickname, u.username
                           FROM invite_records r
                           LEFT JOIN users u ON u.id = r.invitee_id
                          WHERE r.inviter_id = ?
                       ORDER BY r.id DESC
                          LIMIT {$limit}");
    $st->execute([$uid]);
    return $st->fetchAll();
}

/** 邀请链接：优先站点域名设置，没有就用当前请求 */
function invite_link(string $code): string
{
    $base = trim((string)setting('site_url', ''));
    if ($base === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $base = ($https ? 'https://' : 'http://') . $host;
    }
    return rtrim($base, '/') . '/register.php?invite=' . rawurlencode($code);
}