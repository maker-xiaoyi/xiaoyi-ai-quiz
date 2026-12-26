<?php
/**
 * 题干归一化：用于精确匹配与相似检索
 */

/** 归一化题干：全角转半角、小写、去空白与标点 */
function q_normalize(string $title): string
{
    $s = trim($title);
    if ($s === '') {
        return '';
    }
    // 全角字符转半角
    $s = function_exists('mb_convert_kana')
        ? mb_convert_kana($s, 'as', 'UTF-8')
        : $s;
    // 去掉 html 标签与实体
    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = mb_strtolower($s, 'UTF-8');
    // 去掉所有空白（含全角空格）
    $s = preg_replace('/[\s\x{3000}\x{00A0}]+/u', '', $s);
    // 去掉标点与符号
    $s = preg_replace('/[\x{2000}-\x{206F}\x{3000}-\x{303F}\x{FF00}-\x{FF0F}\x{FF1A}-\x{FF20}\x{FF3B}-\x{FF40}\x{FF5B}-\x{FF65}]/u', '', $s);
    $s = preg_replace('/[!-\/:-@\[-`{-~]/', '', $s);
    return (string)$s;
}

/** 归一化题干的指纹 */
function q_hash(string $normalized): string
{
    return md5($normalized);
}

/** 逐条写入题库（调用方负责事务与用户归属） */
function question_save(PDO $pdo, int $userId, string $title, string $answer, string $options = '', string $qtype = 'single', string $source = 'manual', int $shared = 1, string $course = ''): ?int
{
    $norm = q_normalize($title);
    if ($norm === '') {
        return null;
    }
    $hash = q_hash($norm);

    $st = $pdo->prepare('SELECT id FROM questions WHERE user_id = ? AND q_hash = ? LIMIT 1');
    $st->execute([$userId, $hash]);
    $existId = $st->fetchColumn();
    if ($existId) {
        // 同账号重复题：更新答案，不重复入库。
        // shared 只升不降：原先私人的题，这次要求公共就顺手公开（已公开的不会被降级）
        $pdo->prepare('UPDATE questions SET answer = ?, options = ?, qtype = ?, status = 1, shared = GREATEST(shared, ?) WHERE id = ?')
            ->execute([$answer, $options, $qtype, $shared, $existId]);
        return (int)$existId;
    }

    $pdo->prepare('INSERT INTO questions (user_id, title, q_norm, q_hash, qtype, options, answer, source, verified, shared, hit_count, status, course, created_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, 0, 1, ?, NOW())')
        ->execute([$userId, $title, $norm, $hash, $qtype, $options, $answer, $source, $shared, $course]);
    return (int)$pdo->lastInsertId();
}