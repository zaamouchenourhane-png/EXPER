<?php
/* =========================================
   Experlunte - translation helpers
   Used by publish_api.php to translate every new post
   into English, French and Arabic when it is published.
   ========================================= */

const EXP_LANGS = ['en', 'fr', 'ar'];


function exp_http_get($url)
{
    if (!function_exists('curl_init')) {
        $ctx  = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: Mozilla/5.0\r\n"]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            throw new Exception('Request failed (enable php_curl or allow_url_fopen in php.ini).');
        }
        return $body;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        // Local XAMPP often has no CA bundle; fine for local development only
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ]);

    $body = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new Exception($err ?: 'Request failed.');
    }

    return $body;
}


/* Split a long text into pieces of at most $max characters (sentence by sentence) */
function exp_split_chunks($text, $max = 450)
{
    preg_match_all('/[^.!?؟\n]+[.!?؟\n]*/u', $text, $m);

    $parts   = !empty($m[0]) ? $m[0] : [$text];
    $chunks  = [];
    $current = '';

    foreach ($parts as $part) {

        if ($current !== '' && mb_strlen($current . $part) > $max) {
            $chunks[] = $current;
            $current  = '';
        }

        while (mb_strlen($part) > $max) {
            $chunks[] = mb_substr($part, 0, $max);
            $part     = mb_substr($part, $max);
        }

        $current .= $part;
    }

    if ($current !== '') {
        $chunks[] = $current;
    }

    return $chunks;
}


/* Translate ONE short piece. Returns ['text' => ..., 'src' => ...] or null */
function exp_translate_chunk($text, $target, $source = 'auto')
{
    if (isset($GLOBALS['exp_deadline']) && microtime(true) > $GLOBALS['exp_deadline']) {
        return null;
    }

    // 1) Google (free endpoint, no key)
    try {
        $url = 'https://translate.googleapis.com/translate_a/single?client=gtx&dt=t&sl='
            . $source . '&tl=' . $target . '&q=' . rawurlencode($text);

        $data = json_decode(exp_http_get($url), true);

        if (is_array($data) && isset($data[0]) && is_array($data[0])) {

            $out = '';

            foreach ($data[0] as $part) {
                $out .= $part[0] ?? '';
            }

            if (trim($out) !== '') {
                $detected = is_string($data[2] ?? null) ? strtolower(substr($data[2], 0, 2)) : $source;

                return ['text' => $out, 'src' => $detected];
            }
        }
    } catch (Throwable $e) {
        error_log('Experlunte translate (google): ' . $e->getMessage());
    }

    // 2) MyMemory (backup)
    try {
        $src = $source !== 'auto'
            ? $source
            : (preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'en');

        if ($src !== $target) {

            $url = 'https://api.mymemory.translated.net/get?q=' . rawurlencode($text)
                . '&langpair=' . $src . '|' . $target;

            $data = json_decode(exp_http_get($url), true);
            $tr   = $data['responseData']['translatedText'] ?? '';

            if (($data['responseStatus'] ?? 0) == 200 && $tr !== '' && stripos($tr, 'MYMEMORY WARNING') === false) {
                return ['text' => $tr, 'src' => $src];
            }
        }
    } catch (Throwable $e) {
        error_log('Experlunte translate (mymemory): ' . $e->getMessage());
    }

    return null;
}


/* Translate a whole text (any length). Returns ['text' => ..., 'src' => ...] or null */
function exp_translate_text($text, $target, $source = 'auto')
{
    $text = trim($text);

    if ($text === '') {
        return ['text' => '', 'src' => $source];
    }

    $output = '';
    $src    = $source;

    foreach (exp_split_chunks($text) as $chunk) {

        preg_match('/\s*$/u', $chunk, $space);

        $result = exp_translate_chunk(trim($chunk), $target, $source);

        if ($result === null) {
            return null;
        }

        if ($src === 'auto') {
            $src = $result['src'];
        }

        $output .= $result['text'] . ($space[0] ?? '');
    }

    return ['text' => trim($output), 'src' => $src];
}


/*
 * Translate title / field / description into en + fr + ar.
 * Returns: ['en' => ['title' => ..., 'field' => ..., 'description' => ...], 'fr' => [...], 'ar' => [...]]
 * A language that could not be translated is simply left out (the website then
 * falls back to live translation for that post).
 */
function exp_build_translations(array $fields)
{
    $GLOBALS['exp_deadline'] = microtime(true) + 45;

    // 1) Detect the language the author wrote in
    $probe = $fields['description'] !== '' ? $fields['description'] : $fields['title'];
    $src   = null;

    if (preg_match('/\p{Arabic}/u', $probe)) {

        $src = 'ar';

    } else {

        $detected = exp_translate_text(mb_substr($probe, 0, 450), 'ar');

        if ($detected !== null) {
            $src = $detected['src'];
        }
    }

    // 2) Build every language
    $result = [];

    foreach (EXP_LANGS as $lang) {

        $entry = [];

        foreach ($fields as $key => $value) {

            if ($value === '') {
                continue;
            }

            // Already written in this language: keep the original text
            if ($lang === $src) {
                $entry[$key] = $value;
                continue;
            }

            $translated = exp_translate_text($value, $lang, $src ?: 'auto');

            if ($translated !== null && $translated['text'] !== '') {
                $entry[$key] = $translated['text'];
            }
        }

        if (!empty($entry)) {
            $result[$lang] = $entry;
        }
    }

    return $result;
}


/* Makes sure the table has a "translations" column (created automatically the first time) */
function exp_ensure_translations_column(PDO $pdo, $table)
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `$table` LIKE 'translations'");

        if ($stmt && $stmt->fetch()) {
            return true;
        }

        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `translations` LONGTEXT NULL");

        return true;

    } catch (Throwable $e) {
        error_log('Experlunte translations column error: ' . $e->getMessage());
        return false;
    }
}