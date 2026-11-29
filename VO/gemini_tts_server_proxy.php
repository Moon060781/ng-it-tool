<?php
/**
 * Voice NG Gemini server proxy.
 *
 * Secrets are loaded from /home/noorgeec/cred/it-VO.env when deployed at
 * /home/noorgeec/it.noorgee.com/VO/. Client-supplied API keys are accepted
 * only as an optional fallback for the existing UI.
 */
declare(strict_types=1);

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/corrections_db.php';
voRequireAuth();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function respond(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function failRequest(int $status, string $message, array $extra = []): never
{
    respond($status, array_merge(['error' => $message], $extra));
}

function loadEnv(array $paths): array
{
    foreach ($paths as $path) {
        if (!is_readable($path)) {
            continue;
        }

        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $line, 2);
            $values[trim($name)] = trim(trim($value), "\"'");
        }
        return $values;
    }
    return [];
}

function resolveGeminiApiKey(string $endpoint, string $clientKey, array $env): string
{
    $specificKeyName = $endpoint === 'diacritize' ? 'GEMINI_API_KEY_DIACRITIC'
        : ($endpoint === 'ipa' ? 'GEMINI_API_KEY_IPA' : '');
    if ($specificKeyName !== '') {
        $specificKey = trim((string) ($env[$specificKeyName] ?? ''));
        if ($specificKey !== '') {
            return $specificKey;
        }
    }
    if ($clientKey !== '') {
        return $clientKey;
    }
    return trim((string) ($env['GEMINI_API_KEY'] ?? ''));
}

function requestJson(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        failRequest(400, 'Invalid JSON request.');
    }
    return $data;
}

function sameOrigin(): bool
{
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_replace('/:\d+$/', '', $host);
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
    $referer = (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $source = $origin !== '' ? $origin : $referer;

    // Permit command-line health checks without browser headers, but reject
    // a supplied cross-site Origin or Referer.
    if ($source === '') {
        return true;
    }
    return $host !== '' && strtolower((string) parse_url($source, PHP_URL_HOST)) === $host;
}

function curlJson(string $url, string $method, string $apiKey, ?array $payload = null): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        failRequest(502, 'Could not initialize upstream request.');
    }

    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'x-goog-api-key: ' . $apiKey,
    ];
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_2TLS,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'Voice-NG-Gemini-Proxy/1.0',
        CURLOPT_HTTPHEADER => $headers,
    ];
    if ($payload !== null) {
        $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $options);

    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $errorCode = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        // Return instead of exiting, so diacritize/ipa can fall back to Groq.
        return [502, ['error' => [
            'message' => 'Google Gemini connection failed.',
            'detail' => $curlError !== '' ? $curlError : 'Unknown cURL transport error.',
            'curlCode' => $errorCode,
        ]]];
    }

    $decoded = json_decode($body, true);
    if (!is_array($decoded)) {
        $decoded = ['raw' => $body];
    }
    return [$status, $decoded];
}

function geminiGenerateContentUrl(string $model): string
{
    return 'https://generativelanguage.googleapis.com/v1beta/models/'
        . rawurlencode($model) . ':generateContent';
}

function geminiTextPayload(string $prompt): array
{
    return [
        'contents' => [[
            'role' => 'user',
            'parts' => [['text' => $prompt]],
        ]],
        'generationConfig' => [
            'temperature' => 0.1,
            'responseMimeType' => 'application/json',
        ],
    ];
}

function withGeminiOverloadRetries(callable $request, ?callable $sleepFor = null, ?array $delays = null): array
{
    $delays ??= [250000, 750000];
    $sleepFor ??= static function (int $microseconds): void {
        usleep($microseconds);
    };

    for ($attempt = 0; ; $attempt++) {
        $response = $request();
        $status = (int) ($response[0] ?? 0);
        if (!in_array($status, [429, 503], true) || $attempt >= count($delays)) {
            return $response;
        }

        if ($status === 429) {
            $error = $response[1]['error'] ?? [];
            $errorText = is_string($error)
                ? $error
                : json_encode($error, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($errorText) || !preg_match('/high demand|overload|temporarily|try again later/i', $errorText)) {
                return $response;
            }
        }

        $sleepFor($delays[$attempt]);
    }
}

function groqChatJson(string $prompt, string $apiKey, string $model): array
{
    $ch = curl_init('https://api.groq.com/openai/v1/chat/completions');
    if ($ch === false) {
        return [502, ['error' => ['message' => 'Could not initialize Groq request.']]];
    }
    $payload = [
        'model' => $model,
        'messages' => [['role' => 'user', 'content' => $prompt]],
        'temperature' => 0.1,
        // No response_format: openai/gpt-oss-20b fails strict JSON mode ("Failed to validate JSON").
        // The prompt already asks for JSON only; groqJsonText parses it from the reply.
    ];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_ENCODING => '',
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'Voice-NG-Groq-Fallback/1.0',
        CURLOPT_HTTPHEADER => [
            'Accept: application/json',
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $errorCode = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        return [502, ['error' => [
            'message' => 'Groq connection failed.',
            'detail' => $curlError !== '' ? $curlError : 'Unknown cURL transport error.',
            'curlCode' => $errorCode,
        ]]];
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded)) {
        return [502, ['error' => ['message' => 'Groq returned an unreadable response.']]];
    }
    return [$status, $decoded];
}

function groqJsonText(string $prompt, array $env, string $modelEnvKey, string $resultKey): array
{
    $apiKey = trim((string) ($env['GROQ_API_KEY'] ?? ''));
    if ($apiKey === '') {
        return [0, null, 'No Groq API key is configured (GROQ_API_KEY).'];
    }
    $model = trim((string) ($env[$modelEnvKey] ?? 'openai/gpt-oss-20b'));
    if (!preg_match('/^[a-zA-Z0-9._\/-]+$/', $model)) {
        return [0, null, 'Invalid Groq model.'];
    }
    [$status, $result] = groqChatJson($prompt, $apiKey, $model);
    if ($status !== 200) {
        $error = $result['error'] ?? [];
        $message = is_array($error) ? (string) ($error['message'] ?? '') : (string) $error;
        $failed = is_array($error) ? (string) ($error['failed_generation'] ?? '') : '';
        if ($failed !== '') {
            voDebugLog('groq failed_generation: ' . mb_substr($failed, 0, 300));
        }
        return [0, null, $message !== '' ? ('Groq request failed: ' . $message) : 'Groq request failed.'];
    }
    $content = (string) ($result['choices'][0]['message']['content'] ?? '');
    $clean = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim($content));
    $decoded = json_decode((string) $clean, true);
    if (!is_array($decoded) && preg_match('/\{[^{}]*\}/s', (string) $clean, $m)) {
        // gpt-oss often wraps the JSON in prose; take the first {...} block.
        $decoded = json_decode($m[0], true);
    }
    $value = is_array($decoded) ? trim((string) ($decoded[$resultKey] ?? '')) : '';
    if ($value === '') {
        voDebugLog('groq no usable text, raw reply: ' . mb_substr((string) $clean, 0, 300));
        return [0, null, 'Groq returned no usable text.'];
    }
    return [200, $value, ''];
}

function normalizeInteractionPayload(array $payload): array
{
    // The previous frontend sends generateContent-shaped data. Convert it to
    // the current Interactions API shape at the server boundary.
    $contents = $payload['contents'] ?? [];
    $items = [];
    foreach ($contents as $content) {
        foreach (($content['parts'] ?? []) as $part) {
            $text = isset($part['text']) ? (string) $part['text'] : '';
            if ($text === '') {
                continue;
            }
            $annotation = [];
            if (isset($part['speech_metadata']) && is_array($part['speech_metadata'])) {
                $annotation = $part['speech_metadata'];
            }
            $textItem = [
                'type' => 'text',
                'text' => $text,
            ];
            if ($annotation !== []) {
                $textItem['annotations'] = [['type' => 'speech_metadata'] + $annotation];
            }
            $items[] = $textItem;
        }
    }

    if ($items === []) {
        failRequest(400, 'No speech text was provided.');
    }

    $voice = $payload['generationConfig']['speechConfig']['voiceConfig']['voice'] ?? 'Kore';
    return [
        'input' => [[
            'type' => 'user_input',
            'content' => $items,
        ]],
        'response_format' => ['type' => 'audio'],
        'generation_config' => [
            'speech_config' => [['voice' => (string) $voice]],
        ],
    ];
}

function normalizeAudioResponse(array $response): array
{
    // Keep compatibility with the existing browser code, which expects the
    // generateContent inlineData shape.
    if (isset($response['candidates'][0]['content']['parts'][0]['inlineData']['data'])) {
        return $response;
    }

    $audio = null;
    foreach (($response['steps'] ?? []) as $step) {
        foreach (($step['content'] ?? []) as $content) {
            if (($content['type'] ?? '') === 'audio' && !empty($content['data'])) {
                $audio = $content;
            }
        }
    }
    if ($audio === null) {
        return $response;
    }

    return [
        'candidates' => [[
            'content' => [
                'parts' => [[
                    'inlineData' => [
                        'mimeType' => $audio['mime_type'] ?? 'audio/wav',
                        'data' => $audio['data'],
                    ],
                ]],
            ],
        ]],
        'audio' => $audio,
    ];
}

function findInteractionText(mixed $value): string
{
    if (is_array($value)) {
        foreach (['text', 'output_text'] as $key) {
            if (isset($value[$key]) && is_string($value[$key]) && trim($value[$key]) !== '') {
                return trim($value[$key]);
            }
        }
        foreach ($value as $child) {
            $found = findInteractionText($child);
            if ($found !== '') {
                return $found;
            }
        }
    }
    return '';
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    failRequest(405, 'POST only.');
}
if (!sameOrigin()) {
    failRequest(403, 'Forbidden origin.');
}

$input = requestJson();
$env = loadEnv([
    '/home/noorgeec/cred/it-VO.env',
    dirname(__DIR__, 2) . '/cred/it-VO.env',
    dirname(__DIR__, 2) . '/vo.env',
    __DIR__ . '/.env',
]);
$endpoint = trim((string) ($input['endpoint'] ?? 'generateContent'), '/');
$clientKey = trim((string) ($input['api_key'] ?? ''));
$key = resolveGeminiApiKey($endpoint, $clientKey, $env);
$groqKey = trim((string) ($env['GROQ_API_KEY'] ?? ''));
if ($key === '' && !in_array($endpoint, ['diacritize', 'ipa'], true)) {
    failRequest(500, 'No Gemini API key is configured for this endpoint.');
}
if ($key === '' && $groqKey === '' && in_array($endpoint, ['diacritize', 'ipa'], true)) {
    failRequest(500, 'No Gemini or Groq API key is configured for this endpoint.');
}

$model = trim((string) ($input['model'] ?? 'gemini-3.8-flash-tts'));
$allowedModels = [
    'gemini-3.8-flash-tts',
    'gemini-3.8-flash-lite-tts',
    'gemini-3.1-flash-tts-preview',
    'gemini-2.5-flash-preview-tts',
];
if ($endpoint === 'generateContent' && !in_array($model, $allowedModels, true)) {
    failRequest(400, 'Unsupported Gemini TTS model.');
}

if ($endpoint === 'models') {
    [$status, $result] = curlJson('https://generativelanguage.googleapis.com/v1beta/models', 'GET', $key);
    respond($status, $result);
}

function voDebugLog(string $message): void
{
    $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $message . "\n";
    @file_put_contents(__DIR__ . '/voice-ng-debug.log', $line, FILE_APPEND);
}

if ($endpoint === 'diacritize') {
    $text = trim((string) ($input['text'] ?? ''));
    if ($text === '' || mb_strlen($text, 'UTF-8') > 12000) {
        failRequest(400, 'Diacritization text is empty or exceeds 12,000 characters.');
    }

    voDebugLog('diacritize start text_len=' . mb_strlen($text, 'UTF-8'));
    $memorySource = 'database';
    try {
        $memory = voRelevantCorrections(voCorrectionsPdo(), voCorrectionOwner(), $text, 10);
    } catch (Throwable $databaseError) {
        // Keep diacritization available if database setup is incomplete.
        // Browser memory is fallback only; database remains authoritative when available.
        $memorySource = 'browser_fallback';
        $memory = [];
        $fallbackCorrections = is_array($input['corrections'] ?? null) ? array_slice($input['corrections'], -200) : [];
        foreach ($fallbackCorrections as $item) {
            if (!is_array($item)) {
                continue;
            }
            $original = trim((string) ($item['original'] ?? ''));
            $corrected = trim((string) ($item['corrected'] ?? ''));
            if ($original !== '' && $corrected !== ''
                && mb_strlen($original, 'UTF-8') <= 120
                && mb_strlen($corrected, 'UTF-8') <= 120) {
                $memory[] = ['original' => $original, 'corrected' => $corrected];
            }
            if (count($memory) >= 40) {
                break;
            }
        }
    }
    $examples = $memory === [] ? 'کوئی محفوظ correction مثال موجود نہیں۔' : json_encode($memory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $prompt = "You are an expert Urdu TTS pronunciation editor. Add only the Urdu diacritics needed for correct intended pronunciation: zabar, zer, pesh, jazm, tashdeed, madd, and tanween. Preserve every word, punctuation mark, whitespace, line break, XML-like vocal tag, and meaning. Do not translate, paraphrase, add commentary, or remove tags. Use sentence context to resolve words with multiple readings. Apply these previously approved correction examples when the same word matches: {$examples}\n\nReturn JSON only with one key named text. Input:\n" . $text;
    $model = trim((string) ($env['GEMINI_DIACRITIC_MODEL'] ?? 'gemini-3.8-flash'));
    if (!preg_match('/^[a-zA-Z0-9._\/-]+$/', $model)) {
        failRequest(400, 'Invalid Gemini diacritization model.');
    }
    voDebugLog('diacritize after db memory=' . count($memory) . ' source=' . $memorySource . ' model=' . $model);
    $requestPayload = geminiTextPayload($prompt);
    [$status, $result] = withGeminiOverloadRetries(
        static fn (): array => curlJson(
            geminiGenerateContentUrl($model),
            'POST',
            $key,
            $requestPayload
        )
    );
    voDebugLog('diacritize after gemini status=' . $status);
    $provider = 'gemini';
    $corrected = '';
    if ($status < 400) {
        $rawText = findInteractionText($result);
        $cleanJson = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $rawText);
        $decoded = json_decode((string) $cleanJson, true);
        $corrected = is_array($decoded) ? trim((string) ($decoded['text'] ?? '')) : '';
    }
    if ($corrected === '') {
        // Gemini failed (connection, quota or empty reply): fall back to Groq.
        voDebugLog('diacritize groq model=' . trim((string) ($env['GROQ_DIACRITIC_MODEL'] ?? 'openai/gpt-oss-20b')));
        [$groqStatus, $groqText, $groqError] = groqJsonText($prompt, $env, 'GROQ_DIACRITIC_MODEL', 'text');
        voDebugLog('diacritize after groq status=' . $groqStatus . ' error=' . $groqError);
        if ($groqStatus === 200 && $groqText !== null && $groqText !== '') {
            $provider = 'groq';
            $corrected = $groqText;
        } else {
            $upstreamError = $result['error'] ?? $result;
            if (is_array($upstreamError)) {
                $message = $upstreamError['message'] ?? $upstreamError['status'] ?? '';
                if (is_array($message)) {
                    $message = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if (trim((string) $message) === '') {
                    $message = json_encode($upstreamError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } else {
                $message = (string) $upstreamError;
            }
            $detail = trim((string) $message) ?: 'Gemini diacritization request failed.';
            if ($groqError !== '') {
                $detail .= ' Groq fallback also failed: ' . $groqError;
            }
            error_log('Voice-NG diacritize failed: gemini_status=' . $status . ' groq_error=' . $groqError . ' detail=' . $detail);
            respond($status >= 400 ? $status : 502, [
                'error' => [
                    'message' => $detail,
                    'status' => $status >= 400 ? $status : 502,
                ],
            ]);
        }
    }
    respond(200, [
        'text' => $corrected,
        'provider' => $provider,
        'correctionsUsed' => count($memory),
        'correctionsSource' => $memorySource,
    ]);
}

if ($endpoint === 'ipa') {
    $text = trim((string) ($input['text'] ?? ''));
    if ($text === '' || mb_strlen($text, 'UTF-8') > 12000) {
        failRequest(400, 'IPA source text is empty or exceeds 12,000 characters.');
    }

    $prompt = "You are an expert phonetician transcribing Urdu for voice production. Convert the input into a broad, readable IPA transcription for standard Pakistani Urdu as spoken in Karachi. Use authentic IPA symbols, not Roman Urdu or respelling. Preserve every word in order, meaning, and punctuation; do not translate, summarize, or explain. Keep word boundaries. Put the complete transcription between one pair of slashes / /. Use phonemic contrasts and long-vowel marks where appropriate. Transcribe clearly recognizable non-Urdu words in their spoken pronunciation. If pronunciation is ambiguous, choose the most likely reading from context. Return JSON only with one key named ipa. Input text:\n" . $text;
    $ipaModel = trim((string) ($env['GEMINI_IPA_MODEL'] ?? 'gemini-3.8-flash'));
    if (!preg_match('/^[a-zA-Z0-9._-]{1,120}$/', $ipaModel)) {
        failRequest(400, 'Invalid Gemini IPA model.');
    }
    $requestPayload = geminiTextPayload($prompt);
    [$status, $result] = withGeminiOverloadRetries(
        static fn (): array => curlJson(
            geminiGenerateContentUrl($ipaModel),
            'POST',
            $key,
            $requestPayload
        ),
        null,
        [1000000, 2000000, 4000000]
    );
    $provider = 'gemini';
    $ipa = '';
    if ($status < 400) {
        $rawText = findInteractionText($result);
        $cleanJson = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', $rawText);
        $decoded = json_decode((string) $cleanJson, true);
        $ipa = is_array($decoded) ? trim((string) ($decoded['ipa'] ?? '')) : trim($rawText);
        $ipa = preg_replace('/^```(?:text)?\s*|\s*```$/i', '', $ipa);
        $ipa = trim((string) $ipa);
    }
    if ($ipa === '' || mb_strlen($ipa, 'UTF-8') > 24000) {
        // Gemini failed (connection, quota or empty reply): fall back to Groq.
        [$groqStatus, $groqText, $groqError] = groqJsonText($prompt, $env, 'GROQ_IPA_MODEL', 'ipa');
        if ($groqStatus === 200 && $groqText !== null && $groqText !== '' && mb_strlen($groqText, 'UTF-8') <= 24000) {
            $provider = 'groq';
            $ipa = $groqText;
        } else {
            $upstreamError = $result['error'] ?? $result;
            if (is_array($upstreamError)) {
                $message = $upstreamError['message'] ?? $upstreamError['status'] ?? '';
                if (is_array($message)) {
                    $message = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
                if (trim((string) $message) === '') {
                    $message = json_encode($upstreamError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            } else {
                $message = (string) $upstreamError;
            }
            $detail = trim((string) $message) ?: 'Gemini IPA request failed.';
            if ($groqError !== '') {
                $detail .= ' Groq fallback also failed: ' . $groqError;
            }
            respond($status >= 400 ? $status : 502, [
                'error' => [
                    'message' => $detail,
                    'status' => $status >= 400 ? $status : 502,
                ],
            ]);
        }
    }
    respond(200, ['ipa' => $ipa, 'provider' => $provider]);
}

if ($endpoint === 'voices') {
    [$status, $result] = curlJson(
        'https://generativelanguage.googleapis.com/v1beta/voices',
        'POST',
        $key,
        is_array($input['payload'] ?? null) ? $input['payload'] : []
    );
    respond($status, $result);
}

if (str_starts_with($endpoint, 'voices/')) {
    $voiceId = rawurlencode(substr($endpoint, strlen('voices/')));
    [$status, $result] = curlJson(
        'https://generativelanguage.googleapis.com/v1beta/voices/' . $voiceId,
        'DELETE',
        $key
    );
    respond($status, $result);
}

if ($endpoint !== 'generateContent') {
    failRequest(400, 'Unsupported proxy endpoint.');
}

$payload = is_array($input['payload'] ?? null) ? $input['payload'] : [];
$interactionPayload = normalizeInteractionPayload($payload);
[$status, $result] = curlJson(
    'https://generativelanguage.googleapis.com/v1beta/interactions',
    'POST',
    $key,
    [
        'model' => $model,
        ...$interactionPayload,
    ]
);
respond($status, normalizeAudioResponse($result));
