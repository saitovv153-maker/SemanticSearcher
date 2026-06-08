<?php
// config.php
// Настройки базы данных
define('DB_HOST', 'localhost');
define('DB_NAME', 'semanticsearcher');
define('DB_USER', 'root');
define('DB_PASS', '');

// Настройки API
define('OPENROUTER_API_KEY', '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');
define('OPENROUTER_URL', 'https://openrouter.ai/api/v1/chat/completions');

// Настройки путей
define('PDF_TO_TEXT_PATH', 'C:/xpdf-tools-win-4.06/bin64/pdftotext.exe');
define('TEMP_DIR', __DIR__ . '/temp/');
define('UPLOAD_DIR', __DIR__ . '/uploads/');
define('OPENROUTER_MODEL', 'deepseek/deepseek-chat');

// Кэш онтологии
define('ONTOLOGY_CACHE_FILE', TEMP_DIR . 'ontology_cache.json');
define('ONTOLOGY_CACHE_TTL', 86400); // 24 часа
define('ONTOLOGY_URL', 'https://ontomathpro.org/ontology');

// Создаем необходимые директории
if (!is_dir(TEMP_DIR)) mkdir(TEMP_DIR, 0777, true);
if (!is_dir(UPLOAD_DIR)) mkdir(UPLOAD_DIR, 0777, true);

// Функция для отладки
function debug_log($message, $data = null) {
    $logFile = TEMP_DIR . 'debug.log';
    $timestamp = date('Y-m-d H:i:s');
    $log = "[$timestamp] $message";
    if ($data !== null) {
        $log .= ": " . print_r($data, true);
    }
    file_put_contents($logFile, $log . PHP_EOL, FILE_APPEND);
}
?>