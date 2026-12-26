<?php
/**
 * 图片搜题支持
 * OCS 端截图通过 images 字段传上来（base64 data URL / 纯 base64 / http 图片地址均可），
 * 这里统一成 data URL，再交给多模态 AI 识别成题干 + 选项，之后走正常搜题流程。
 */

/** 允许的最大单图字节数（base64 文本长度），超过就丢，防止把接口撑爆 */
const IMG_MAX_B64_LEN = 6 * 1024 * 1024;   // ~4.5MB 原始图

/**
 * 把客户端传来的 images 归一化成 data URL 数组。
 * 兼容：
 *   "data:image/png;base64,xxx" / "xxxx"（纯 base64） / "http://..." /
 *   ["...", "..."] / [{"url":"..."}] / [{"base64":"..."}]
 */
function img_normalize_list($raw): array
{
    $out = [];
    $push = static function ($item) use (&$out) {
        if (is_array($item)) {
            $item = $item['base64'] ?? $item['url'] ?? $item['data'] ?? $item['src'] ?? $item['image'] ?? '';
        }
        if (!is_string($item)) {
            return;
        }
        $item = trim($item);
        if ($item === '' || strlen($item) > IMG_MAX_B64_LEN) {
            return;
        }
        if (stripos($item, 'data:image/') === 0) {
            $out[] = $item;
            return;
        }
        if (preg_match('#^https?://#i', $item)) {
            $out[] = $item;
            return;
        }
        // 纯 base64：去掉换行后判断字符集
        $bare = preg_replace('/\s+/', '', $item);
        if (strlen($bare) > 100 && preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $bare)) {
            $out[] = 'data:image/png;base64,' . $bare;
        }
    };

    if (is_array($raw)) {
        foreach ($raw as $it) {
            $push($it);
        }
    } else {
        $push($raw);
    }

    return array_slice($out, 0, 3);   // 最多 3 张，够用又不给刷
}

/**
 * 调多模态 AI 把图片读成题干文字。
 * 返回 ['title'=>'', 'options'=>'', 'type'=>'', 'tokens'=>0]；失败返回 null。
 */
function ai_vision_extract(array $images, array $prov): ?array
{
    $base  = rtrim(trim((string)($prov['base_url'] ?? '')), '/');
    $key   = trim((string)($prov['api_key'] ?? ''));
    $model = trim((string)($prov['model'] ?? ''));
    if ($base === '' || $model === '' || !$images) {
        return null;
    }

    $url = $base;
    if (substr($url, -13) !== '/chat/completions') {
        $url .= '/chat/completions';
    }

    $prompt = "你是 OCR 助手。识别图片中的题目，只输出一个 JSON 对象，不要解释、不要代码块标记：\n"
        . '{"title":"题干文字","options":["A. 选项一","B. 选项二"],"type":"single"}'
        . "\n规则：\n"
        . "1. title 只放题干本身，不要带选项\n"
        . "2. options 是选项数组，图片里没有选项就给 []\n"
        . "3. type 只能是 single（单选）/ multiple（多选）/ judge（判断）/ fill（填空）\n"
        . "4. 图片里没有题目文字时，title 给空字符串";

    $content = [['type' => 'text', 'text' => $prompt]];
    foreach ($images as $img) {
        $content[] = ['type' => 'image_url', 'image_url' => ['url' => $img]];
    }

    $payload = [
        'model'       => $model,
        'messages'    => [['role' => 'user', 'content' => $content]],
        'temperature' => 0,
        'max_tokens'  => 2048,
    ];

    $timeout = max(20, min(120, (int)($prov['timeout'] ?? 30)));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $key],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp === false || $http >= 400) {
        return null;
    }

    $data = json_decode((string)$resp, true);
    $txt  = (string)($data['choices'][0]['message']['content'] ?? '');
    if (trim($txt) === '') {
        return null;
    }

    // 兼容模型包 ```json ... ``` 或夹带解释文字的情况
    $clean = preg_replace('/```(?:json)?/i', '', $txt);
    $j = json_decode(trim($clean), true);
    if (!is_array($j) && preg_match('/\{.*\}/s', $clean, $m)) {
        $j = json_decode($m[0], true);
    }
    if (!is_array($j)) {
        return null;
    }

    $opts = $j['options'] ?? [];
    if (is_array($opts)) {
        $lines = [];
        foreach ($opts as $o) {
            $s = trim((string)$o);
            if ($s !== '') {
                $lines[] = $s;
            }
        }
        $optsStr = implode("\n", $lines);
    } else {
        $optsStr = trim((string)$opts);
    }

    return [
        'title'   => trim((string)($j['title'] ?? '')),
        'options' => $optsStr,
        'type'    => trim((string)($j['type'] ?? '')),
        'tokens'  => (int)($data['usage']['total_tokens'] ?? 0),
    ];
}