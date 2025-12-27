<?php
// =================================================================================
// CONFIGURATION LOADING (ЗАГРУЗКА КОНФИГУРАЦИИ)
// =================================================================================

function loadConfig() {
    $configFile = __DIR__ . '/config.json';
    $exampleFile = __DIR__ . '/config.example.json';
    
    if (!file_exists($configFile)) {
        if (file_exists($exampleFile)) {
            die("Ошибка: Файл config.json не найден. Скопируйте config.example.json в config.json и настройте его.");
        } else {
            die("Ошибка: Файл config.json не найден и отсутствует config.example.json");
        }
    }
    
    $configContent = file_get_contents($configFile);
    $config = json_decode($configContent, true);
    
    if (json_last_error() !== JSON_ERROR_NONE) {
        die("Ошибка в файле config.json: " . json_last_error_msg());
    }
    
    return $config;
}

$config = loadConfig();

// Извлечение настроек из конфигурации
$ENABLE_LOGGING = $config['security']['enable_logging'] ?? false;
$ACCESS_KEY = $config['security']['access_key'] ?? 'default';
$TARGET_BASE_URL = $config['proxy']['target_base_url'] ?? '';
$TARGET_NAME = $config['proxy']['target_name'] ?? 'Unknown';
$PRICING_SOURCE_URL = $config['pricing']['source_url'] ?? '';
$CACHE_FILE = __DIR__ . '/' . ($config['pricing']['cache_file'] ?? 'pricing_cache.json');
$CACHE_TTL = $config['pricing']['cache_ttl'] ?? 86400;
$LOG_FILE = __DIR__ . '/' . ($config['logging']['log_file'] ?? 'traffic.log');
$MAX_LOG_SIZE = $config['logging']['max_log_size'] ?? 524288;
$MAX_CONTEXT_TOKENS = $config['token_settings']['max_context_tokens'] ?? 200000;
$PROMPT_DIVISOR = $config['token_settings']['prompt_divisor'] ?? 3.5;
$COMPLETION_DIVISOR = $config['token_settings']['completion_divisor'] ?? 14.0;
$REFERER = $config['headers']['referer'] ?? 'https://example.com';
$TITLE = $config['headers']['title'] ?? 'Universal Proxy';

// =================================================================================
// 1. SECURITY & HEADERS
// =================================================================================

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-Title, HTTP-Referer, X-Context-Window');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

function appendLog($file, $content) {
    global $ENABLE_LOGGING;
    if (!$ENABLE_LOGGING) return;
    file_put_contents($file, $content, FILE_APPEND | LOCK_EX);
}

if ($ENABLE_LOGGING && file_exists($LOG_FILE) && filesize($LOG_FILE) > $MAX_LOG_SIZE) {
    file_put_contents($LOG_FILE, "");
}

// --- АВТОРИЗАЦИЯ КЛИЕНТА ---
$clientKey = $_GET['key'] ?? '';
$requestEndpoint = '';

// Парсинг URL
if (empty($clientKey)) {
    $uriParts = parse_url($_SERVER['REQUEST_URI']);
    if (isset($uriParts['query'])) {
        parse_str($uriParts['query'], $queryParams);
        $clientKey = $queryParams['key'] ?? '';
    }
}
if (empty($clientKey) && preg_match('/[?&]key=([^&]+)/', $_SERVER['REQUEST_URI'], $matches)) {
    $clientKey = $matches[1];
}
if (str_contains($clientKey, '/')) {
    $parts = explode('/', $clientKey, 2);
    $clientKey = $parts[0];
    $requestEndpoint = $parts[1] ?? '';
}
if (empty($requestEndpoint) && isset($_SERVER['PATH_INFO'])) {
    $requestEndpoint = ltrim($_SERVER['PATH_INFO'], '/');
}

if ($clientKey !== $ACCESS_KEY) {
    http_response_code(403);
    die('ACCESS DENIED');
}

// =================================================================================
// 2. HELPER: PRICE LOOKUP (SIDE CHANNEL)
// =================================================================================
// Эта функция обновляет файл с ценами, не мешая основному потоку
function getModelPrice($modelId) {
    global $PRICING_SOURCE_URL, $CACHE_FILE, $CACHE_TTL;

    // 1. Проверяем кэш
    $cacheValid = false;
    if (file_exists($CACHE_FILE) && (time() - filemtime($CACHE_FILE) < $CACHE_TTL)) {
        $cacheValid = true;
    }

    // 2. Если кэш старый, обновляем (тихо, с OpenRouter)
    if (!$cacheValid) {
        $ch = curl_init($PRICING_SOURCE_URL);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3); // Быстрый тайм-аут, чтобы не тупить
        $resp = curl_exec($ch);
        curl_close($ch);
        if ($resp) {
            file_put_contents($CACHE_FILE, $resp);
        }
    }

    // 3. Ищем цену модели
    if (file_exists($CACHE_FILE)) {
        $data = json_decode(file_get_contents($CACHE_FILE), true);
        if (isset($data['data'])) {
            foreach ($data['data'] as $m) {
                if ($m['id'] === $modelId) {
                    return [
                            'prompt' => (float)($m['pricing']['prompt'] ?? 0),
                            'completion' => (float)($m['pricing']['completion'] ?? 0)
                    ];
                }
            }
        }
    }
    return ['prompt' => 0, 'completion' => 0];
}

// =================================================================================
// 3. MAIN PROXY HANDLER (ALL TRAFFIC -> VOIDAI)
// =================================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST' || ($_SERVER['REQUEST_METHOD'] === 'GET' && !empty($requestEndpoint))) {

    // Определяем, куда слать запрос внутри целевого API
    // Если endpoint пустой, считаем что это chat/completions (дефолт)
    $targetEndpoint = empty($requestEndpoint) ? 'chat/completions' : $requestEndpoint;

    // Формируем полный URL к целевому серверу
    $finalUrl = rtrim($TARGET_BASE_URL, '/') . '/' . ltrim($targetEndpoint, '/');

    // Читаем входные данные
    $inputBody = file_get_contents('php://input');

    // --- ПОДГОТОВКА ЗАГОЛОВКОВ ---
    header('Content-Type: text/event-stream'); // Всегда стримим для KiloCode
    header('Cache-Control: no-cache');
    header('X-Accel-Buffering: no');
    header('X-Context-Window: ' . $MAX_CONTEXT_TOKENS); // Хардкод 200к

    // Достаем Auth Token для целевого API
    $authHeader = null;
    if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
        $authHeader = $_SERVER['HTTP_AUTHORIZATION'];
    } elseif (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') { $authHeader = $v; break; }
        }
    }

    $proxyHeaders = [
            'Content-Type: application/json',
            'HTTP-Referer: ' . $REFERER,
            'X-Title: ' . $TITLE
    ];
    if ($authHeader) $proxyHeaders[] = "Authorization: $authHeader";

    // --- ЛОГИКА ДЛЯ CHAT COMPLETIONS (С ЦЕНАМИ И ТОКЕНАМИ) ---
    if (strpos($targetEndpoint, 'chat/completions') !== false) {

        $reqJson = json_decode($inputBody, true);
        $modelId = $reqJson['model'] ?? '';

        // 1. Получаем цену (ИЗ OPENROUTER CACHE)
        $prices = getModelPrice($modelId);

        // 2. Считаем входные токены (Simple Math)
        $estPromptTokens = (int)(strlen($inputBody) / $PROMPT_DIVISOR);
        if ($estPromptTokens < 1) $estPromptTokens = 1;

        if ($ENABLE_LOGGING) {
            $timestamp = date('H:i:s');
            $logInfo = "Model: $modelId | Price: \${$prices['prompt']}/\${$prices['completion']}";
            appendLog($LOG_FILE, "<div class='log-entry'>[$timestamp] <strong>REQ</strong> $logInfo<br><span class='req'>[IN: $estPromptTokens tokens]</span></div>");
        }

        // 3. Настраиваем контекст для стриминга
        $proxyContext = [
                'bytes' => 0,
                'usageReceived' => false,
                'promptTokens' => $estPromptTokens,
                'compDivisor' => $COMPLETION_DIVISOR,
                'maxContext' => $MAX_CONTEXT_TOKENS, // 200k
                'prices' => $prices // Цены для расчета
        ];

        // 4. cURL к целевому серверу
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $finalUrl);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $inputBody);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $proxyHeaders);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        // Callback
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $chunk) use (&$proxyContext) {
            $len = strlen($chunk);
            $proxyContext['bytes'] += $len;

            if (!$proxyContext['usageReceived'] && strpos($chunk, '"usage":') !== false) {
                $proxyContext['usageReceived'] = true;
            }

            // Ищем [DONE] для вставки статистики
            if (str_contains($chunk, 'data: [DONE]')) {
                if (!$proxyContext['usageReceived']) {

                    // Считаем токены выхода
                    $c_tokens = (int)($proxyContext['bytes'] / $proxyContext['compDivisor']);
                    $p_tokens = $proxyContext['promptTokens'];
                    $t_tokens = $p_tokens + $c_tokens;

                    // Считаем стоимость (Prompt * Price + Completion * Price)
                    $cost = ($p_tokens * $proxyContext['prices']['prompt']) +
                            ($c_tokens * $proxyContext['prices']['completion']);

                    $fakeUsage = json_encode([
                            "id" => "gen-" . time(),
                            "object" => "chat.completion.chunk",
                            "created" => time(),
                            "model" => "ivol-proxy",
                            "choices" => [],
                            "usage" => [
                                    "prompt_tokens" => $p_tokens,
                                    "completion_tokens" => $c_tokens,
                                    "total_tokens" => $t_tokens,
                                // Вставляем твои 200к токенов
                                    "context_window" => $proxyContext['maxContext']
                            ],
                        // Вставляем рассчитанную цену
                            "x_cost_est" => number_format($cost, 8)
                    ]);

                    $chunk = str_replace('data: [DONE]', "data: $fakeUsage\n\ndata: [DONE]", $chunk);
                }
            }

            echo $chunk;
            if (ob_get_level() > 0) ob_flush();
            flush();
            return $len;
        });

        curl_exec($ch);

        if ($ENABLE_LOGGING && curl_errno($ch)) {
            appendLog($LOG_FILE, "CURL ERROR: " . curl_error($ch));
        }
        curl_close($ch);
        exit;

    } else {
        // --- ЛОГИКА ДЛЯ ДРУГИХ ЗАПРОСОВ (/models и т.д.) ---
        // Просто прокидываем запрос на целевой API и отдаем ответ как есть.

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $finalUrl);
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $inputBody);
        } else {
            curl_setopt($ch, CURLOPT_HTTPGET, true);
        }

        curl_setopt($ch, CURLOPT_HTTPHEADER, $proxyHeaders);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        // Тут стриминг не обязателен, но для универсальности оставим прямую отдачу
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        // Простой callback для прозрачной передачи
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $chunk) {
            echo $chunk;
            return strlen($chunk);
        });

        curl_exec($ch);
        curl_close($ch);
        exit;
    }
}

// =================================================================================
// 4. DASHBOARD (HTML)
// =================================================================================
if (isset($_GET['action'])) {
    if ($_GET['action'] === 'clear') {
        if ($ENABLE_LOGGING) file_put_contents($LOG_FILE, '');
        echo "Logs cleared";
        exit;
    }
    if ($_GET['action'] === 'poll') {
        if ($ENABLE_LOGGING && file_exists($LOG_FILE)) echo file_get_contents($LOG_FILE);
        exit;
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && empty($requestEndpoint)) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <body style="background:#111;color:#ddd;font-family:monospace;padding:20px;">
    <h1>Universal Proxy</h1>
    <p>Target: <strong><?php echo htmlspecialchars($TARGET_NAME); ?></strong> (<?php echo htmlspecialchars($TARGET_BASE_URL); ?>)</p>
    <p>Pricing Source: <strong><?php echo parse_url($PRICING_SOURCE_URL, PHP_URL_HOST); ?></strong> (Background Only)</p>
    <p>Context Hardcoded: <strong><?php echo number_format($MAX_CONTEXT_TOKENS); ?></strong></p>
    <p>Logging: <?php echo $ENABLE_LOGGING ? 'ON' : 'OFF'; ?></p>
    </body>
    </html>
    <?php
}
?>