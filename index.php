<?php
require_once 'config.php';

error_reporting(E_ALL);
ini_set('display_errors', 0);

/**
 * Класс для работы с онтологией OntoMathPro
 */
class OntologyMatcher {
    private $ontologyClasses = [];
    private $debug = false;

    public function __construct($debug = false) {
        $this->debug = $debug;
        $this->loadOntology();
    }

    /**
     * Загружает онтологию из кэша или с сайта
     */
    private function loadOntology() {
        // Пытаемся загрузить из кэша
        if ($this->loadFromCache()) {
            if ($this->debug) debug_log("Онтология загружена из кэша. Количество классов: " . count($this->ontologyClasses));
            return;
        }

        // Загружаем с сайта
        if ($this->fetchFromWeb()) {
            $this->saveToCache();
            if ($this->debug) debug_log("Онтология загружена с сайта. Количество классов: " . count($this->ontologyClasses));
        } else {
            if ($this->debug) debug_log("Не удалось загрузить онтологию. Используется резервный список.");
            $this->loadFallbackOntology();
        }
    }

    /**
     * Загружает онтологию из кэш-файла
     */
    private function loadFromCache() {
        $cacheFile = TEMP_DIR . 'ontology_cache.json';
        if (!file_exists($cacheFile)) {
            return false;
        }

        $cacheTime = filemtime($cacheFile);
        if (time() - $cacheTime > 86400) { // 24 часа
            return false;
        }

        $data = file_get_contents($cacheFile);
        $classes = json_decode($data, true);
        
        if (json_last_error() === JSON_ERROR_NONE && is_array($classes)) {
            $this->ontologyClasses = $classes;
            return true;
        }

        return false;
    }

    /**
     * Сохраняет онтологию в кэш
     */
    private function saveToCache() {
        $cacheFile = TEMP_DIR . 'ontology_cache.json';
        file_put_contents($cacheFile, json_encode($this->ontologyClasses, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Загружает онтологию с веб-сайта
     */
    private function fetchFromWeb() {
        $ch = curl_init("https://ontomathpro.org/ontology");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; OntologyMatcher/1.0)'
        ]);
        
        $html = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        
        if ($httpCode !== 200 || empty($html)) {
            return false;
        }
        
        return $this->parseOntologyFromHTML($html);
    }

    /**
     * Парсит HTML-страницу онтологии
     */
    private function parseOntologyFromHTML($html) {
        $classes = [];
        
        if (preg_match_all('/<li[^>]*>([^<]+(?:<(?!\/li)[^>]*>[^<]*)*)<\/li>/i', $html, $matches)) {
            foreach ($matches[1] as $item) {
                $cleanItem = strip_tags($item);
                $cleanItem = trim($cleanItem);
                $cleanItem = preg_replace('/\s+/', ' ', $cleanItem);
                
                if (!empty($cleanItem) && strlen($cleanItem) > 2) {
                    $cleanItem = preg_replace('/^\d+\.\s*/', '', $cleanItem);
                    $cleanItem = preg_replace('/^[\d\-]+\s*/', '', $cleanItem);
                    
                    if (!empty($cleanItem)) {
                        $classes[] = $cleanItem;
                    }
                }
            }
        }
        
        if (empty($classes)) {
            $body = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $html);
            $body = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $body);
            $body = strip_tags($body, '<br><p><div><li>');
            
            if (preg_match_all('/[A-Z][a-z]+(?:\s+[A-Z][a-z]+)*(?:\s+\([^)]+\))?/u', $body, $matches)) {
                foreach ($matches[0] as $item) {
                    $item = trim($item);
                    if (strlen($item) > 5 && strlen($item) < 100) {
                        $classes[] = $item;
                    }
                }
            }
        }
        
        $this->ontologyClasses = array_unique($classes);
        sort($this->ontologyClasses);
        
        return !empty($this->ontologyClasses);
    }

    /**
     * Резервный список классов
     */
    private function loadFallbackOntology() {
        $this->ontologyClasses = [
            "Equation", "Inequality", "Function", "Integral", "Derivative", "Matrix",
            "DifferentialEquation", "AlgebraicEquation", "LinearEquation", "QuadraticEquation",
            "Theorem", "Lemma", "Corollary", "Statement", "Proposition", "Definition",
            "DifferentialOperator", "IntegralOperator", "LinearOperator",
            "FourierTransform", "LaplaceTransform", "HilbertSpace", "BanachSpace",
            "MetricSpace", "TopologicalSpace", "VectorField", "ScalarField",
            "TensorField", "RiemannianManifold", "LieGroup", "LieAlgebra",
            "GroupRing", "GaloisField", "ProbabilityDistribution", "RandomVariable"
        ];
    }

    /**
     * Поиск наиболее подходящего концепта с нечетким сравнением
     */
    public function findBestMatch($formulaName) {
        if (empty($formulaName) || empty($this->ontologyClasses)) {
            return 'MathematicalFormula';
        }
        
        $bestMatch = null;
        $bestScore = 0;
        
        $formulaName = mb_strtolower(trim($formulaName));
        $formulaName = preg_replace('/[^\p{L}\p{N}\s]/u', '', $formulaName);
        $formulaWords = explode(' ', $formulaName);
        $formulaWords = array_filter($formulaWords, function($w) { return strlen($w) > 2; });
        
        foreach ($this->ontologyClasses as $class) {
            $classLower = mb_strtolower($class);
            $classClean = preg_replace('/[^\p{L}\p{N}\s]/u', '', $classLower);
            $classWords = explode(' ', $classClean);
            
            // Полное совпадение
            if ($formulaName === $classClean) {
                return $class;
            }
            
            // Jaccard similarity для сравнения наборов слов
            $intersection = array_intersect($formulaWords, $classWords);
            $union = array_unique(array_merge($formulaWords, $classWords));
            $jaccardScore = count($union) > 0 ? count($intersection) / count($union) : 0;
            
            // Поиск общих слов
            $commonWords = 0;
            foreach ($formulaWords as $word) {
                foreach ($classWords as $cWord) {
                    similar_text($word, $cWord, $percent);
                    if ($percent > 70) {
                        $commonWords++;
                        break;
                    }
                }
            }
            $wordScore = count($formulaWords) > 0 ? $commonWords / count($formulaWords) : 0;
            
            // Общая похожесть строк
            similar_text($formulaName, $classClean, $stringPercent);
            $stringScore = $stringPercent / 100;
            
            // Итоговый счет с весами
            $totalScore = ($jaccardScore * 0.4) + ($wordScore * 0.3) + ($stringScore * 0.3);
            
            if ($totalScore > $bestScore && $totalScore > 0.5) {
                $bestScore = $totalScore;
                $bestMatch = $class;
            }
        }
        
        if ($bestMatch !== null && $bestScore >= 0.6) {
            if ($this->debug) debug_log("Найден концепт '{$bestMatch}' для '{$formulaName}' (score: {$bestScore})");
            return $bestMatch;
        }
        
        // Fallback по ключевым словам
        if (strpos($formulaName, 'уравнени') !== false) return 'Equation';
        if (strpos($formulaName, 'неравенств') !== false) return 'Inequality';
        if (strpos($formulaName, 'функци') !== false) return 'Function';
        if (strpos($formulaName, 'интеграл') !== false) return 'Integral';
        if (strpos($formulaName, 'производн') !== false) return 'Derivative';
        if (strpos($formulaName, 'матриц') !== false) return 'Matrix';
        if (strpos($formulaName, 'дифференциальн') !== false) return 'DifferentialEquation';
        if (strpos($formulaName, 'теорем') !== false) return 'Theorem';
        if (strpos($formulaName, 'лемм') !== false) return 'Lemma';
        
        return 'MathematicalFormula';
    }
    
    public function getAllClasses() {
        return $this->ontologyClasses;
    }
}

/**
 * Основной класс обработки статей
 */
class ArticleProcessor {
    private $db;
    private $debug = false;
    private $ontologyMatcher;
    
    public function __construct($debug = false, $ontologyMatcher = null) {
        $this->debug = $debug;
        $this->ontologyMatcher = $ontologyMatcher ?? new OntologyMatcher($debug);
        $this->connectDB();
    }
    
    private function connectDB() {
        try {
            $this->db = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false
                ]
            );
            if ($this->debug) debug_log("База данных подключена успешно");
        } catch(PDOException $e) {
            throw new Exception("Ошибка подключения к БД: " . $e->getMessage());
        }
    }
    
    public function extractTextFromPDF($pdfPath) {
        if (!file_exists(PDF_TO_TEXT_PATH)) {
            throw new Exception("pdftotext.exe не найден по пути: " . PDF_TO_TEXT_PATH);
        }
        
        if (!file_exists($pdfPath)) {
            throw new Exception("PDF файл не найден: " . $pdfPath);
        }
        
        if (!file_exists(TEMP_DIR)) {
            mkdir(TEMP_DIR, 0777, true);
        }
        
        $tempTxt = TEMP_DIR . uniqid('article_') . '.txt';
        $command = '"' . PDF_TO_TEXT_PATH . '" -layout -enc UTF-8 "' . $pdfPath . '" "' . $tempTxt . '" 2>&1';
        
        if ($this->debug) debug_log("Выполняется команда: " . $command);
        
        exec($command, $output, $returnCode);
        
        if ($returnCode !== 0 || !file_exists($tempTxt)) {
            throw new Exception("Ошибка извлечения текста из PDF. Код: $returnCode");
        }
        
        $text = file_get_contents($tempTxt);
        if (file_exists($tempTxt)) {
            unlink($tempTxt);
        }
        
        if (empty($text)) {
            throw new Exception("Извлеченный текст пуст");
        }
        
        if ($this->debug) debug_log("Текст извлечен, длина: " . strlen($text) . " символов");
        
        return $text;
    }
    
    public function getMetadataFromAI($text) {
        $text = mb_substr($text, 0, 6000, 'UTF-8');
        
        $systemPrompt = "Ты - помощник по извлечению метаданных научных статей. Отвечай ТОЛЬКО в формате JSON. Не добавляй никакой дополнительный текст, размышления, пояснения или маркеры кода. Верни только чистый JSON объект.";
        
        $userPrompt = "Извлеки метаданные из текста научной статьи. Верни ТОЛЬКО JSON в следующем формате (никакого другого текста до или после JSON):
{
    \"Название\": \"полное название статьи\",
    \"Авторы\": \"список авторов через запятую\",
    \"Год_издания\": \"2024\",
    \"Наименование_журнала\": \"название журнала или сборника\",
    \"УДК\": \"УДК код если есть, иначе пустая строка\",
    \"Аннотация\": \"текст аннотации\"
}

Если какое-то поле не найдено, используй пустую строку. Для года используй '0' если не найден.

Текст статьи:
\"$text\"";
        
        if ($this->debug) debug_log("Отправляем первый запрос к API (метаданные)...");
        
        $response = $this->callAPI($systemPrompt, $userPrompt, 1500);
        
        $metadata = $this->extractMetadataFromResponse($response);
        
        if ($this->debug) debug_log("Метаданные получены: " . json_encode($metadata, JSON_UNESCAPED_UNICODE));
        
        return $metadata;
    }
    
    private function extractMetadataFromResponse($response) {
        $response = trim($response);
        $response = preg_replace('/^```json\s*/i', '', $response);
        $response = preg_replace('/^```\s*/', '', $response);
        $response = preg_replace('/\s*```$/', '', $response);
        $response = preg_replace('/^[^{]*/', '', $response);
        $response = preg_replace('/[^}]*$/', '', $response);
        
        $metadata = json_decode($response, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $this->validateMetadata($metadata);
        }
        
        return $this->getDefaultMetadata();
    }
    
    private function validateMetadata($metadata) {
        $defaults = [
            'Название' => '',
            'Авторы' => '',
            'Год_издания' => '1900',
            'Наименование_журнала' => '',
            'УДК' => '',
            'Аннотация' => ''
        ];
        
        foreach ($defaults as $key => $defaultValue) {
            if (!isset($metadata[$key]) || $metadata[$key] === null) {
                $metadata[$key] = $defaultValue;
            }
            if (is_string($metadata[$key])) {
                $metadata[$key] = trim($metadata[$key]);
                $metadata[$key] = str_replace(['\n', '\r', '\t', '\\"'], [' ', ' ', ' ', '"'], $metadata[$key]);
                $metadata[$key] = preg_replace('/\s+/', ' ', $metadata[$key]);
            }
        }
        
        if (!is_numeric($metadata['Год_издания'])) {
            if (preg_match('/\d{4}/', $metadata['Год_издания'], $matches)) {
                $metadata['Год_издания'] = $matches[0];
            } else {
                $metadata['Год_издания'] = '1900';
            }
        }
        
        $year = intval($metadata['Год_издания']);
        if ($year < 1900 || $year > date('Y') + 1) {
            $metadata['Год_издания'] = '1900';
        }
        
        return $metadata;
    }
    
    private function getDefaultMetadata() {
        return [
            'Название' => 'Неизвестное название',
            'Авторы' => 'Авторы не указаны',
            'Год_издания' => '1900',
            'Наименование_журнала' => '',
            'УДК' => '',
            'Аннотация' => 'Аннотация не извлечена'
        ];
    }
    
    public function extractResultsAndFormulas($fullText, $abstract) {
        $fullText = mb_substr($fullText, 0, 8000, 'UTF-8');
        
        $systemPrompt = "Ты - эксперт по извлечению математических формул и результатов из научных статей. Отвечай ТОЛЬКО в формате JSON. Не добавляй никакой дополнительный текст, только JSON.";
        
        $userPrompt = "Проанализируй текст научной статьи и извлеки основные результаты и связанные с ними математические формулы.

Аннотация статьи: \"$abstract\"

Инструкции:
1. Выдели из текста статьи фрагменты текста, содержащие основные результаты.
2. Фрагменты текста должны быть взяты из текста статьи.
3. Выдели в найденных фрагментах математические формулы.
4. Формулы запиши в формате LaTeX.
5. Дай описание переменных в формуле.
6. Определи тип результата (лемма, теорема, следствие, утверждение).

Верни ТОЛЬКО JSON в следующем формате:
{
    \"results\": [
        {
            \"result_number\": 1,
            \"fragment_text\": \"текст фрагмента с результатом\",
            \"concept_type\": \"теорема\",
            \"formulas\": [
                {
                    \"formula_number\": 1,
                    \"formula_name\": \"название формулы\",
                    \"latex_formula\": \"формула в LaTeX\",
                    \"variable_description\": \"где: x - описание, y - описание\"
                }
            ]
        }
    ]
}

Если формул несколько, перечисли их все. Если формулы отсутствуют, оставь массив formulas пустым.

Текст статьи для анализа:
\"$fullText\"";
        
        if ($this->debug) debug_log("Отправляем второй запрос к API (результаты и формулы)...");
        
        $response = $this->callAPI($systemPrompt, $userPrompt, 8000);
        
        $response = trim($response);
        $response = preg_replace('/^```json\s*/', '', $response);
        $response = preg_replace('/^```\s*/', '', $response);
        $response = preg_replace('/\s*```$/', '', $response);
        
        if (preg_match('/\{(?:[^{}]|(?R))*\}/s', $response, $matches)) {
            $data = json_decode($matches[0], true);
            if (json_last_error() === JSON_ERROR_NONE && isset($data['results'])) {
                return $data;
            }
        }
        
        return ['results' => []];
    }
    
    private function callAPI($systemPrompt, $userPrompt, $maxTokens = 4000) {
        $requestData = [
            'model' => OPENROUTER_MODEL,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt]
            ],
            'temperature' => 0.1,
            'max_tokens' => $maxTokens,
            'top_p' => 0.9
        ];
        
        $ch = curl_init(OPENROUTER_URL);
        
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . OPENROUTER_API_KEY,
                'HTTP-Referer: http://localhost',
                'X-Title: Article Metadata Extractor'
            ],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($requestData, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        
        if ($httpCode !== 200) {
            debug_log("Ошибка API", ['http_code' => $httpCode, 'response' => substr($response, 0, 500)]);
            throw new Exception("Ошибка API: HTTP код $httpCode");
        }
        
        $result = json_decode($response, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception("Ошибка декодирования JSON ответа API: " . json_last_error_msg());
        }
        
        if (!isset($result['choices'][0]['message']['content'])) {
            throw new Exception("Неверный формат ответа от API");
        }
        
        return $result['choices'][0]['message']['content'];
    }
    
    public function saveArticleToDatabase($metadata, $pdfContent = null, $fileName = null) {
        $year = !empty($metadata['Год_издания']) && is_numeric($metadata['Год_издания']) && $metadata['Год_издания'] > 0 
                ? intval($metadata['Год_издания']) 
                : 1900;
        
        $sql = "INSERT INTO Статья 
                (Название, Авторы, Год_издания, Наименование_журнала, УДК, Аннотация, Файл, Имя_файла) 
                VALUES 
                (:title, :authors, :year, :journal, :udk, :abstract, :file, :filename)";
        
        $stmt = $this->db->prepare($sql);
        $stmt->execute([
            ':title' => $metadata['Название'],
            ':authors' => $metadata['Авторы'],
            ':year' => $year,
            ':journal' => $metadata['Наименование_журнала'],
            ':udk' => $metadata['УДК'],
            ':abstract' => $metadata['Аннотация'],
            ':file' => $pdfContent,
            ':filename' => $fileName
        ]);
        
        $articleId = $this->db->lastInsertId();
        
        if ($this->debug) debug_log("Статья сохранена с ID: " . $articleId);
        
        return $articleId;
    }
    
    private function determineResultConcept($conceptType) {
        $mapping = [
            'лемма' => 'Lemma',
            'теорема' => 'Theorem',
            'следствие' => 'Corollary',
            'утверждение' => 'Statement',
            'предложение' => 'Proposition',
            'lemma' => 'Lemma',
            'theorem' => 'Theorem',
            'corollary' => 'Corollary',
            'statement' => 'Statement',
            'proposition' => 'Proposition'
        ];
        
        $conceptType = strtolower(trim($conceptType));
        return $mapping[$conceptType] ?? 'MathematicalStatement';
    }
    
    private function determineFormulaConcept($formulaName) {
        $ontologyConcept = $this->ontologyMatcher->findBestMatch($formulaName);
        
        if ($ontologyConcept !== 'MathematicalFormula') {
            if ($this->debug) debug_log("Онтология определила концепт '{$ontologyConcept}' для формулы '{$formulaName}'");
            return $ontologyConcept;
        }
        
        $formulaNameLower = strtolower($formulaName);
        
        if (strpos($formulaNameLower, 'уравнени') !== false) return 'Equation';
        if (strpos($formulaNameLower, 'неравенств') !== false) return 'Inequality';
        if (strpos($formulaNameLower, 'функци') !== false) return 'Function';
        if (strpos($formulaNameLower, 'интеграл') !== false) return 'Integral';
        if (strpos($formulaNameLower, 'производн') !== false) return 'Derivative';
        if (strpos($formulaNameLower, 'матриц') !== false) return 'Matrix';
        if (strpos($formulaNameLower, 'дифференциальн') !== false) return 'DifferentialEquation';
        if (strpos($formulaNameLower, 'теорем') !== false) return 'Theorem';
        if (strpos($formulaNameLower, 'лемм') !== false) return 'Lemma';
        
        return 'MathematicalFormula';
    }
    
    public function saveResultsAndFormulasToDatabase($articleId, $resultsData) {
        if (!isset($resultsData['results']) || empty($resultsData['results'])) {
            if ($this->debug) debug_log("Нет результатов для сохранения");
            return ['results' => 0, 'formulas' => 0];
        }
        
        $resultsCount = 0;
        $formulasCount = 0;
        
        foreach ($resultsData['results'] as $resultData) {
            $resultNumber = $resultData['result_number'] ?? ($resultsCount + 1);
            $fragmentText = $resultData['fragment_text'] ?? '';
            $conceptType = $resultData['concept_type'] ?? 'утверждение';
            
            $resultConcept = $this->determineResultConcept($conceptType);
            
            $sql = "INSERT INTO Результат 
                    (Номер_статьи, Номер_результата, Наименование, Фрагмент_текста, Концепт) 
                    VALUES 
                    (:article_id, :result_number, :name, :fragment_text, :concept)";
            
            $stmt = $this->db->prepare($sql);
            $stmt->execute([
                ':article_id' => $articleId,
                ':result_number' => $resultNumber,
                ':name' => "Результат {$resultNumber}",
                ':fragment_text' => $fragmentText,
                ':concept' => $resultConcept
            ]);
            
            $resultsCount++;
            
            if (isset($resultData['formulas']) && !empty($resultData['formulas'])) {
                foreach ($resultData['formulas'] as $formulaData) {
                    $formulaNumber = $formulaData['formula_number'] ?? ($formulasCount + 1);
                    $formulaName = $formulaData['formula_name'] ?? "Формула {$formulaNumber}";
                    $latexFormula = $formulaData['latex_formula'] ?? '';
                    $variableDescription = $formulaData['variable_description'] ?? '';
                    
                    $formulaConcept = $this->determineFormulaConcept($formulaName);
                    
                    $sql = "INSERT INTO Формула 
                            (Номер_статьи, Номер_результата, Номер_формулы, Наименование, LaTeX_формула, Описание_переменных, Концепт) 
                            VALUES 
                            (:article_id, :result_number, :formula_number, :name, :latex, :description, :concept)";
                    
                    $stmtFormula = $this->db->prepare($sql);
                    $stmtFormula->execute([
                        ':article_id' => $articleId,
                        ':result_number' => $resultNumber,
                        ':formula_number' => $formulaNumber,
                        ':name' => $formulaName,
                        ':latex' => $latexFormula,
                        ':description' => $variableDescription,
                        ':concept' => $formulaConcept
                    ]);
                    
                    $formulasCount++;
                }
            }
        }
        
        if ($this->debug) debug_log("Сохранено результатов: {$resultsCount}, формул: {$formulasCount}");
        
        return ['results' => $resultsCount, 'formulas' => $formulasCount];
    }
    
    /**
     * НЕЧЕТКИЙ ПОИСК формул по наименованию и/или концепту (80% совпадение)
     */
    public function fuzzySearchFormula($searchQuery, $conceptFilter = null) {
        try {
            $sql = "SELECT f.*, 
                           s.Название as статья_название, 
                           s.Авторы, 
                           s.Год_издания, 
                           s.Наименование_журнала, 
                           s.УДК, 
                           s.Аннотация,
                           s.Имя_файла,
                           s.Номер as статья_номер
                    FROM Формула f 
                    LEFT JOIN Статья s ON f.Номер_статьи = s.Номер 
                    WHERE 1=1";
            $params = [];
            
            // НЕЧЕТКИЙ ПОИСК по наименованию формулы
            if (!empty($searchQuery)) {
                $searchTerms = preg_split('/\s+/', trim($searchQuery));
                $searchTerms = array_filter($searchTerms, function($term) { return strlen($term) > 1; });
                
                if (count($searchTerms) > 0) {
                    $conditions = [];
                    foreach ($searchTerms as $index => $term) {
                        $paramName = ":search_term_{$index}";
                        $conditions[] = "f.Наименование LIKE {$paramName}";
                        $params[$paramName] = '%' . $term . '%';
                    }
                    $sql .= " AND (" . implode(' OR ', $conditions) . ")";
                } else {
                    $sql .= " AND f.Наименование LIKE :search";
                    $params[':search'] = '%' . $searchQuery . '%';
                }
            }
            
            // Фильтр по концепту
            if (!empty($conceptFilter) && trim($conceptFilter) !== '' && trim($conceptFilter) !== 'all') {
                $sql .= " AND f.Концепт = :concept";
                $params[':concept'] = trim($conceptFilter);
            }
            
            $sql .= " ORDER BY f.Номер_формулы DESC LIMIT 100";
            
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            $matches = $stmt->fetchAll();
            
            // Пост-обработка для достижения 80% точности
            if (!empty($searchQuery) && count($matches) > 0) {
                $filteredMatches = [];
                $searchQueryLower = mb_strtolower($searchQuery);
                $searchWords = preg_split('/\s+/', $searchQueryLower);
                $searchWords = array_filter($searchWords, function($w) { return strlen($w) > 2; });
                
                foreach ($matches as $match) {
                    $formulaName = mb_strtolower($match['Наименование']);
                    $formulaWords = preg_split('/\s+/', $formulaName);
                    
                    // Вычисляем процент совпадения
                    $matchedWords = 0;
                    foreach ($searchWords as $searchWord) {
                        foreach ($formulaWords as $formulaWord) {
                            similar_text($searchWord, $formulaWord, $percent);
                            if ($percent > 70) {
                                $matchedWords++;
                                break;
                            }
                        }
                    }
                    
                    $matchPercent = count($searchWords) > 0 ? ($matchedWords / count($searchWords)) * 100 : 0;
                    
                    // Полное строковое сравнение
                    similar_text($searchQueryLower, $formulaName, $stringPercent);
                    $finalPercent = max($matchPercent, $stringPercent);
                    
                    if ($finalPercent >= 60) { // 60% порог для включения в результаты
                        $match['_match_percent'] = round($finalPercent, 1);
                        $filteredMatches[] = $match;
                    }
                }
                
                usort($filteredMatches, function($a, $b) {
                    return $b['_match_percent'] <=> $a['_match_percent'];
                });
                
                $matches = $filteredMatches;
            }
            
            return [
                'success' => true,
                'results' => $matches,
                'count' => count($matches),
                'search_query' => $searchQuery,
                'concept_filter' => $conceptFilter
            ];
            
        } catch (Exception $e) {
            error_log("Ошибка поиска: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Получение статьи по ID для скачивания
     */
    public function getArticleFile($articleId) {
        try {
            $sql = "SELECT Файл, Имя_файла, Название FROM Статья WHERE Номер = :id";
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':id' => $articleId]);
            $result = $stmt->fetch();
            
            if ($result && !empty($result['Файл'])) {
                return [
                    'success' => true,
                    'content' => $result['Файл'],
                    'filename' => $result['Имя_файла'] ?? "article_{$articleId}.pdf",
                    'title' => $result['Название']
                ];
            }
            
            return ['success' => false, 'error' => 'Файл не найден'];
        } catch (Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
    
    /**
     * Получение статистики по концептам
     */
    public function getOntologyStats() {
        try {
            $sql = "SELECT Концепт, COUNT(*) as count FROM Формула GROUP BY Концепт ORDER BY count DESC";
            $stmt = $this->db->prepare($sql);
            $stmt->execute();
            $stats = $stmt->fetchAll();
            
            return [
                'success' => true,
                'stats' => $stats,
                'total_concepts' => count($stats),
                'ontology_classes_count' => count($this->ontologyMatcher->getAllClasses())
            ];
            
        } catch (Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
    
    /**
     * Основной метод обработки статьи
     */
    public function processArticle($pdfFilePath, $originalFileName) {
        try {
            if ($this->debug) debug_log("=== НАЧАЛО ОБРАБОТКИ СТАТЬИ ===");
            
            if ($this->debug) debug_log("Шаг 1: Извлекаем текст из PDF...");
            $fullText = $this->extractTextFromPDF($pdfFilePath);
            
            // Читаем содержимое PDF для сохранения в БД
            $pdfContent = file_get_contents($pdfFilePath);
            
            if ($this->debug) debug_log("Шаг 2: ПЕРВЫЙ ЗАПРОС к API - извлечение метаданных...");
            $metadata = $this->getMetadataFromAI($fullText);
            
            if ($this->debug) debug_log("Шаг 3: Сохраняем статью в базу данных...");
            $articleId = $this->saveArticleToDatabase($metadata, $pdfContent, $originalFileName);
            
            if ($this->debug) debug_log("Шаг 4: ВТОРОЙ ЗАПРОС к API - извлечение результатов и формул...");
            $resultsData = $this->extractResultsAndFormulas($fullText, $metadata['Аннотация']);
            
            if ($this->debug) debug_log("Шаг 5: Сохраняем результаты и формулы в базу данных с использованием онтологии...");
            $counts = $this->saveResultsAndFormulasToDatabase($articleId, $resultsData);
            
            if ($this->debug) debug_log("=== ОБРАБОТКА ЗАВЕРШЕНА ===");
            
            return [
                'success' => true,
                'article_id' => $articleId,
                'metadata' => $metadata,
                'results_count' => $counts['results'],
                'formulas_count' => $counts['formulas']
            ];
            
        } catch (Exception $e) {
            if ($this->debug) debug_log("ОШИБКА: " . $e->getMessage());
            return [
                'success' => false,
                'error' => $e->getMessage()
            ];
        }
    }
}

// ============================================
// ОБРАБОТКА AJAX ЗАПРОСОВ
// ============================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    while (ob_get_level()) {
        ob_end_clean();
    }
    
    header('Content-Type: application/json; charset=utf-8');
    
    try {
        $ontologyMatcher = new OntologyMatcher(true);
        $processor = new ArticleProcessor(true, $ontologyMatcher);
        
        // Скачивание файла статьи
        if (isset($_POST['action']) && $_POST['action'] === 'download') {
            $articleId = $_POST['article_id'] ?? 0;
            $result = $processor->getArticleFile($articleId);
            
            if ($result['success']) {
                header('Content-Type: application/pdf');
                header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
                header('Content-Length: ' . strlen($result['content']));
                echo $result['content'];
                exit;
            } else {
                echo json_encode($result, JSON_UNESCAPED_UNICODE);
                exit;
            }
        }
        
        // Поиск формул
        if (isset($_POST['action']) && $_POST['action'] === 'search') {
            $query = $_POST['query'] ?? '';
            $concept = $_POST['concept'] ?? '';
            
            error_log("Поиск: query='$query', concept='$concept'");
            
            $result = $processor->fuzzySearchFormula($query, $concept);
            
            error_log("Найдено результатов: " . ($result['count'] ?? 0));
            
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            exit;
        }
        
        // Получение статистики
        if (isset($_POST['action']) && $_POST['action'] === 'stats') {
            $result = $processor->getOntologyStats();
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            exit;
        }
        
        // Загрузка PDF файла
        if (isset($_FILES['article_pdf'])) {
            if ($_FILES['article_pdf']['error'] !== UPLOAD_ERR_OK) {
                throw new Exception('Ошибка загрузки файла');
            }
            
            if (!file_exists(TEMP_DIR)) {
                mkdir(TEMP_DIR, 0777, true);
            }
            
            $originalName = $_FILES['article_pdf']['name'];
            $filename = uniqid('article_') . '.pdf';
            $pdfPath = TEMP_DIR . $filename;
            
            if (!move_uploaded_file($_FILES['article_pdf']['tmp_name'], $pdfPath)) {
                throw new Exception('Ошибка сохранения файла');
            }
            
            $result = $processor->processArticle($pdfPath, $originalName);
            
            if (file_exists($pdfPath)) {
                unlink($pdfPath);
            }
            
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            exit;
        }
        
        echo json_encode(['success' => false, 'error' => 'Неизвестное действие'], JSON_UNESCAPED_UNICODE);
        exit;
        
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// ============================================
// ОТОБРАЖЕНИЕ HTML ИНТЕРФЕЙСА
// ============================================

function renderInterface() {
    ?>
    <!DOCTYPE html>
    <html lang="ru">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Система семантического поиска формул с онтологией OntoMathPro</title>
        <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body {
        font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        min-height: 100vh;
        padding: 20px;
    }
    .container { max-width: 1400px; margin: 0 auto; }
    .header { text-align: center; color: white; margin-bottom: 30px; }
    .header h1 { font-size: 2.5em; margin-bottom: 10px; }
    .header p { opacity: 0.9; font-size: 14px; }
    .card {
        background: white;
        border-radius: 15px;
        padding: 25px;
        margin-bottom: 25px;
        box-shadow: 0 10px 30px rgba(0,0,0,0.2);
    }
    .card h2 {
        color: #667eea;
        margin-bottom: 20px;
        border-bottom: 2px solid #667eea;
        padding-bottom: 10px;
    }
    .search-box {
        display: flex;
        gap: 10px;
        margin-bottom: 20px;
        flex-wrap: wrap;
    }
    .search-box input {
        flex: 2;
        padding: 12px 20px;
        font-size: 16px;
        border: 2px solid #e0e0e0;
        border-radius: 25px;
        transition: all 0.3s;
    }
    .search-box input:focus {
        outline: none;
        border-color: #667eea;
    }
    .btn {
        padding: 12px 30px;
        font-size: 16px;
        border: none;
        border-radius: 25px;
        cursor: pointer;
        transition: all 0.3s;
        font-weight: bold;
    }
    .btn-primary {
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        color: white;
    }
    .btn-primary:hover {
        transform: translateY(-2px);
        box-shadow: 0 5px 15px rgba(102,126,234,0.4);
    }
    .btn-secondary {
        background: #6c757d;
        color: white;
    }
    .btn-secondary:hover {
        transform: translateY(-2px);
        background: #5a6268;
    }
    .btn-success {
        background: #28a745;
        color: white;
    }
    .btn-success:hover {
        transform: translateY(-2px);
        background: #218838;
    }
    .upload-area {
        border: 2px dashed #667eea;
        border-radius: 10px;
        padding: 30px;
        text-align: center;
        cursor: pointer;
        transition: all 0.3s;
    }
    .upload-area:hover {
        background: #f0f0ff;
        border-color: #764ba2;
    }
    .upload-area input { display: none; }
    .upload-area div { pointer-events: none; }
    .result-item {
        background: #f8f9fa;
        border-radius: 10px;
        padding: 20px;
        margin-bottom: 20px;
        border-left: 4px solid #667eea;
        overflow-x: auto;
    }
    /* Формула - ЧЕРНЫЙ текст на БЕЛОМ фоне с принудительным переносом */
    .formula-latex {
        background: #ffffff;
        color: #000000;
        padding: 15px;
        border-radius: 8px;
        border: 1px solid #e0e0e0;
        font-family: 'Courier New', monospace;
        margin: 10px 0;
        font-size: 16px;
        overflow-x: auto;
        word-wrap: break-word;
        word-break: break-all;
        white-space: pre-wrap;
        line-height: 1.4;
    }
    /* Описание переменных - ПРИНУДИТЕЛЬНЫЙ ПЕРЕНОС */
    /* Описание переменных - исправленное */
.variable-description {
    background: #ffffff;
    color: #333333;
    padding: 15px;
    border-radius: 8px;
    border: 1px solid #e0e0e0;
    margin: 10px 0;
    font-size: 14px;
    line-height: 1.6;
    word-wrap: break-word;
    word-break: break-word;
    white-space: normal;
    overflow-wrap: anywhere;
    max-width: 100%;
    box-sizing: border-box;
    overflow-x: auto;
}

.variable-description strong {
    display: block;
    margin-bottom: 8px;
}

.variable-description div {
    word-wrap: break-word;
    word-break: break-word;
    white-space: normal;
    overflow-wrap: anywhere;
    max-width: 100%;
}
    .loading {
        text-align: center;
        padding: 20px;
        display: none;
    }
    .spinner {
        border: 4px solid #f3f3f3;
        border-top: 4px solid #667eea;
        border-radius: 50%;
        width: 40px;
        height: 40px;
        animation: spin 1s linear infinite;
        margin: 0 auto;
    }
    @keyframes spin {
        0% { transform: rotate(0deg); }
        100% { transform: rotate(360deg); }
    }
    .alert {
        padding: 15px;
        border-radius: 8px;
        margin-bottom: 20px;
    }
    .alert-success {
        background: #d4edda;
        color: #155724;
        border: 1px solid #c3e6cb;
    }
    .alert-error {
        background: #f8d7da;
        color: #721c24;
        border: 1px solid #f5c6cb;
    }
    .alert-info {
        background: #d1ecf1;
        color: #0c5460;
        border: 1px solid #bee5eb;
    }
    .result-header {
        display: flex;
        justify-content: space-between;
        align-items: flex-start;
        margin-bottom: 15px;
        flex-wrap: wrap;
        gap: 10px;
    }
    .result-header strong {
        word-break: break-word;
        overflow-wrap: break-word;
        max-width: 100%;
        display: inline-block;
        font-size: 16px;
    }
    .badge {
        background: #667eea;
        color: white;
        padding: 5px 12px;
        border-radius: 15px;
        font-size: 12px;
        white-space: nowrap;
    }
    .badge-ontology {
        background: #28a745;
    }
    .badge-percent {
        background: #ffc107;
        color: #333;
    }
    .progress-bar {
        width: 100%;
        height: 6px;
        background: #e0e0e0;
        border-radius: 3px;
        overflow: hidden;
        margin-top: 10px;
        display: none;
    }
    .progress-fill {
        width: 0%;
        height: 100%;
        background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        transition: width 0.3s;
    }
    .steps {
        display: flex;
        justify-content: center;
        flex-wrap: wrap;
        margin-top: 15px;
        gap: 10px;
    }
    .step {
        display: inline-block;
        padding: 6px 12px;
        background: #f0f0f0;
        border-radius: 20px;
        font-size: 11px;
        color: #666;
    }
    .step.active {
        background: #667eea;
        color: white;
    }
    .step.completed {
        background: #11998e;
        color: white;
    }
    .stats-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
        gap: 10px;
        margin-top: 15px;
    }
    .stat-item {
        background: #f8f9fa;
        padding: 10px;
        border-radius: 8px;
        text-align: center;
    }
    .stat-value {
        font-size: 24px;
        font-weight: bold;
        color: #667eea;
    }
    .stat-label {
        font-size: 12px;
        color: #666;
    }
    .download-link {
        display: inline-block;
        margin-top: 10px;
        color: #667eea;
        text-decoration: none;
        font-weight: bold;
    }
    .download-link:hover {
        text-decoration: underline;
    }
    .article-meta {
        background: #f8f9fa;
        padding: 12px;
        border-radius: 8px;
        margin: 10px 0;
        font-size: 13px;
        border-left: 3px solid #667eea;
        word-break: break-word;
        overflow-wrap: break-word;
        box-sizing: border-box;
    }
    .article-meta p {
        margin: 5px 0;
        word-break: break-word;
        overflow-wrap: break-word;
    }
    .annotation-full {
        margin-top: 10px;
        padding-top: 5px;
        border-top: 1px dashed #dee2e6;
    }
    .annotation-text {
        background: #f8f9fa;
        padding: 10px;
        border-radius: 6px;
        margin-top: 5px;
        font-size: 13px;
        line-height: 1.6;
        color: #495057;
        white-space: pre-wrap;
        word-break: break-word;
        overflow-wrap: break-word;
        max-height: 300px;
        overflow-y: auto;
    }
    @media (max-width: 768px) {
        .search-box { flex-direction: column; }
        .btn { width: 100%; }
        .step { font-size: 9px; padding: 4px 8px; }
        .result-header strong {
            max-width: 100%;
            margin-bottom: 8px;
        }
        .badge {
            white-space: normal;
            word-break: keep-all;
        }
        .annotation-text {
            max-height: 200px;
        }
        .variable-description {
            font-size: 12px;
            padding: 10px;
        }
    }
    select {
        cursor: pointer;
        background-color: white;
        transition: all 0.3s;
        padding: 12px 20px;
        font-size: 16px;
        border: 2px solid #e0e0e0;
        border-radius: 25px;
    }
    select:hover {
        border-color: #667eea;
    }
    select:focus {
        outline: none;
        border-color: #667eea;
        box-shadow: 0 0 0 3px rgba(102,126,234,0.1);
    }
    .search-group {
        flex: 2;
        display: flex;
        gap: 10px;
    }
    .concept-input {
        flex: 1;
    }
    
    /* Дополнительные стили для гарантии переноса */
    * {
        max-width: 100%;
        box-sizing: border-box;
    }
    
    .result-item * {
        max-width: 100%;
        box-sizing: border-box;
    }
    
    p, div, span, strong, br {
        max-width: 100%;
    }
</style>
        <script src="https://cdn.jsdelivr.net/npm/mathjax@3/es5/tex-mml-chtml.js"></script>
    </head>
    <body>
        <div class="container">
            <div class="header">
                <h1>📐 Система семантического поиска формул</h1>
                <p>Интеграция с онтологией OntoMathPro | Нечеткий поиск формул | Скачивание статей</p>
            </div>
            
            <div class="card">
                <h2>🔍 Поиск формул</h2>
                <div class="search-box">
                    <div class="search-group">
                        <input type="text" id="searchInput" placeholder="Введите наименование формулы (нечеткий поиск)..." onkeypress="if(event.key==='Enter') searchFormulas()">
                        <input type="text" id="conceptInput" placeholder="Концепт (Теорема, Уравнение, Лемма...)" onkeypress="if(event.key==='Enter') searchFormulas()" class="concept-input">
                    </div>
                    <button class="btn btn-primary" onclick="searchFormulas()">🔍 Найти</button>
                    <button class="btn btn-secondary" onclick="clearSearch()">🗑️ Очистить</button>
                    <button class="btn btn-success" onclick="showStats()">📊 Статистика</button>
                </div>
                <div id="searchResults"></div>
            </div>
            
            <div class="card">
                <h2>📄 Загрузить статью</h2>
                <div class="upload-area" onclick="document.getElementById('pdfFile').click()">
                    <input type="file" id="pdfFile" accept=".pdf" onchange="uploadArticle()">
                    <div>📁 Нажмите для выбора PDF файла</div>
                    <div style="font-size: 12px; color: #666; margin-top: 10px;">После загрузки будут отправлены 2 запроса к AI</div>
                </div>
                <div id="uploadStatus"></div>
            </div>
            
            <div class="loading" id="loading">
                <div class="spinner"></div>
                <p style="margin-top: 10px;">Обработка статьи через AI...</p>
                <div class="steps" id="steps">
                    <span class="step" id="step1">1. Извлечение текста</span>
                    <span class="step" id="step2">2. Запрос 1: Метаданные</span>
                    <span class="step" id="step3">3. Сохранение статьи</span>
                    <span class="step" id="step4">4. Запрос 2: Формулы</span>
                    <span class="step" id="step5">5. Сохранение с онтологией</span>
                </div>
                <div class="progress-bar" id="progressBar">
                    <div class="progress-fill" id="progressFill"></div>
                </div>
            </div>
        </div>
        
        <script>
            let currentStep = 0;
            
            function updateStep(step, status) {
                const stepElement = document.getElementById(`step${step}`);
                if (stepElement) {
                    stepElement.classList.remove('active', 'completed');
                    if (status === 'active') {
                        stepElement.classList.add('active');
                    } else if (status === 'completed') {
                        stepElement.classList.add('completed');
                    }
                }
            }
            
            function resetSteps() {
                for (let i = 1; i <= 5; i++) {
                    updateStep(i, '');
                }
                updateProgress(0);
            }
            
            async function searchFormulas() {
                const query = document.getElementById('searchInput').value;
                const concept = document.getElementById('conceptInput').value;
                
                console.log('Поиск:', {query, concept});
                
                if (!query.trim() && !concept.trim()) {
                    showAlert('Введите текст для поиска или концепт', 'error', 'searchResults');
                    return;
                }
                
                showLoading(true, 'search');
                
                try {
                    const formData = new FormData();
                    formData.append('action', 'search');
                    formData.append('query', query);
                    formData.append('concept', concept);
                    
                    const response = await fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    });
                    
                    const data = await response.json();
                    console.log('Результат поиска:', data);
                    displaySearchResults(data);
                } catch (error) {
                    console.error('Ошибка:', error);
                    showAlert('Ошибка при поиске: ' + error.message, 'error', 'searchResults');
                } finally {
                    showLoading(false);
                }
            }
            
            async function showStats() {
                showLoading(true, 'search');
                
                try {
                    const formData = new FormData();
                    formData.append('action', 'stats');
                    
                    const response = await fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    });
                    
                    const data = await response.json();
                    displayStats(data);
                } catch (error) {
                    showAlert('Ошибка при получении статистики: ' + error.message, 'error', 'searchResults');
                } finally {
                    showLoading(false);
                }
            }
            
            function displayStats(data) {
                const container = document.getElementById('searchResults');
                
                if (!data.success) {
                    container.innerHTML = `<div class="alert alert-error">${escapeHtml(data.error)}</div>`;
                    return;
                }
                
                let html = `
                    <div class="alert alert-info">
                        <h3>📊 Статистика по онтологии OntoMathPro</h3>
                        <div class="stats-grid">
                            <div class="stat-item">
                                <div class="stat-value">${data.total_concepts}</div>
                                <div class="stat-label">Всего концептов в БД</div>
                            </div>
                        </div>
                    </div>
                    <h3>📌 Распределение концептов формул:</h3>
                `;
                
                if (data.stats && data.stats.length > 0) {
                    data.stats.forEach(stat => {
                        html += `
                            <div class="result-item" onclick="setConceptAndSearch('${escapeHtml(stat.Концепт)}')" style="cursor: pointer;">
                                <div class="result-header">
                                    <strong>${escapeHtml(stat.Концепт)}</strong>
                                    <span class="badge badge-ontology">${stat.count} формул</span>
                                </div>
                            </div>
                        `;
                    });
                } else {
                    html += '<p>Нет данных о концептах</p>';
                }
                
                container.innerHTML = html;
            }
            
            function setConceptAndSearch(concept) {
                document.getElementById('conceptInput').value = concept;
                document.getElementById('searchInput').value = '';
                searchFormulas();
            }
            
            function clearSearch() {
                document.getElementById('searchInput').value = '';
                document.getElementById('conceptInput').value = '';
                document.getElementById('searchResults').innerHTML = '';
            }
            
            function downloadArticle(articleId, fileName) {
                const formData = new FormData();
                formData.append('action', 'download');
                formData.append('article_id', articleId);
                
                fetch(window.location.href, {
                    method: 'POST',
                    body: formData
                })
                .then(response => {
                    if (response.headers.get('content-type') === 'application/json') {
                        return response.json().then(data => {
                            showAlert('Ошибка: ' + data.error, 'error', 'searchResults');
                        });
                    }
                    return response.blob();
                })
                .then(blob => {
                    if (blob && blob.type === 'application/pdf') {
                        const url = window.URL.createObjectURL(blob);
                        const a = document.createElement('a');
                        a.href = url;
                        a.download = fileName;
                        document.body.appendChild(a);
                        a.click();
                        document.body.removeChild(a);
                        window.URL.revokeObjectURL(url);
                    }
                })
                .catch(error => {
                    console.error('Ошибка скачивания:', error);
                    showAlert('Ошибка при скачивании файла', 'error', 'searchResults');
                });
            }
            
            function displaySearchResults(data) {
    const container = document.getElementById('searchResults');
    
    if (!data.success) {
        container.innerHTML = `<div class="alert alert-error">${escapeHtml(data.error)}</div>`;
        return;
    }
    
    if (!data.results || data.results.length === 0) {
        container.innerHTML = '<div class="alert alert-error">Формулы не найдены</div>';
        return;
    }
    
    const conceptColors = {
        'MathematicalFormula': '#667eea',
        'Equation': '#11998e',
        'Inequality': '#ff6b6b',
        'Function': '#4ecdc4',
        'Integral': '#45b7d1',
        'Derivative': '#f9ca24',
        'Matrix': '#6c5ce7',
        'DifferentialEquation': '#a29bfe'
    };
    
    let html = `<h3>📌 Найдено формул: ${data.count}</h3>`;
    if (data.concept_filter && data.concept_filter !== '') {
        html += `<p style="color: #666; margin-bottom: 15px;">🔍 Фильтр по концепту: <strong>${escapeHtml(data.concept_filter)}</strong></p>`;
    }
    if (data.search_query && data.search_query !== '') {
        html += `<p style="color: #666; margin-bottom: 15px;">🔍 Поиск: <strong>${escapeHtml(data.search_query)}</strong></p>`;
    }
    
    data.results.forEach(formula => {
        const concept = formula.Концепт || 'MathematicalFormula';
        const color = conceptColors[concept] || '#667eea';
        const matchPercent = formula._match_percent || 100;
        
        // Полная аннотация
        const fullAnnotation = formula.Аннотация || '—';
        
        // Описание переменных с форматированием
        let variableDesc = '';
        if (formula.Описание_переменных) {
            // Заменяем LaTeX команды для читаемости
            let desc = formula.Описание_переменных;
            desc = desc.replace(/\$\$?/g, '');
            desc = desc.replace(/\\rightarrow/g, '→');
            desc = desc.replace(/\\Rightarrow/g, '⇒');
            desc = desc.replace(/\\Leftrightarrow/g, '⇔');
            desc = desc.replace(/\\alpha/g, 'α');
            desc = desc.replace(/\\beta/g, 'β');
            desc = desc.replace(/\\gamma/g, 'γ');
            desc = desc.replace(/\\delta/g, 'δ');
            desc = desc.replace(/\\epsilon/g, 'ε');
            desc = desc.replace(/\\pi/g, 'π');
            desc = desc.replace(/\\sigma/g, 'σ');
            desc = desc.replace(/\\theta/g, 'θ');
            desc = desc.replace(/\\lambda/g, 'λ');
            desc = desc.replace(/\\mu/g, 'μ');
            
            variableDesc = `
                <div class="variable-description">
                    <strong>📖 Описание переменных:</strong>
                    <div style="margin-top: 8px; word-wrap: break-word; word-break: break-word; white-space: normal;">
                        ${escapeHtml(desc)}
                    </div>
                </div>
            `;
        }
        
        html += `
            <div class="result-item" style="border-left-color: ${color};">
                <div class="result-header">
                    <strong>${escapeHtml(formula.Наименование)}</strong>
                    <div>
                        <span class="badge" style="background: ${color};">${escapeHtml(concept)}</span>
                        ${matchPercent < 100 ? `<span class="badge badge-percent">Совпадение: ${matchPercent}%</span>` : ''}
                    </div>
                </div>
                
                <!-- Формула -->
                <div class="formula-latex">
                    ${escapeHtml(formula.LaTeX_формула || '—')}
                </div>
                
                <!-- Описание переменных с гарантированным переносом -->
                ${variableDesc}
                
                <!-- Метаданные статьи -->
                <div class="article-meta">
                    <p><strong>📚 Статья:</strong> <span style="word-break: break-word;">${escapeHtml(formula.статья_название || '—')}</span></p>
                    <p><strong>👨‍🔬 Авторы:</strong> ${escapeHtml(formula.Авторы || '—')}</p>
                    <p><strong>📅 Год издания:</strong> ${escapeHtml(formula.Год_издания || '—')}</p>
                    <p><strong>📰 Журнал:</strong> ${escapeHtml(formula.Наименование_журнала || '—')}</p>
                    <p><strong>🔢 УДК:</strong> ${escapeHtml(formula.УДК || '—')}</p>
                    <div class="annotation-full">
                        <strong>📝 Аннотация:</strong>
                        <div class="annotation-text">${escapeHtml(fullAnnotation)}</div>
                    </div>
                    ${formula.Имя_файла ? `
                    <a href="javascript:void(0)" class="download-link" onclick="downloadArticle(${formula.статья_номер}, '${escapeHtml(formula.Имя_файла)}')">
                        📥 Скачать статью (PDF)
                    </a>
                    ` : ''}
                </div>
            </div>
        `;
    });
    
    container.innerHTML = html;
    if (window.MathJax) {
        MathJax.typesetPromise();
    }
}
            
            async function uploadArticle() {
                const fileInput = document.getElementById('pdfFile');
                const file = fileInput.files[0];
                
                if (!file) {
                    showAlert('Выберите файл для загрузки', 'error', 'uploadStatus');
                    return;
                }
                
                if (file.type !== 'application/pdf') {
                    showAlert('Файл должен быть в формате PDF', 'error', 'uploadStatus');
                    return;
                }
                
                resetSteps();
                showLoading(true, 'upload');
                updateStep(1, 'active');
                updateProgress(10);
                
                const formData = new FormData();
                formData.append('article_pdf', file);
                
                try {
                    updateProgress(20);
                    updateStep(1, 'completed');
                    updateStep(2, 'active');
                    updateProgress(30);
                    
                    const response = await fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    });
                    
                    updateProgress(80);
                    const data = await response.json();
                    updateProgress(100);
                    
                    if (data.success) {
                        updateStep(2, 'completed');
                        updateStep(3, 'completed');
                        updateStep(4, 'completed');
                        updateStep(5, 'completed');
                        
                        showAlert(`
                            ✅ <strong>Статья успешно обработана!</strong><br>
                            📚 ID статьи: ${data.article_id}<br>
                            📊 Найдено результатов: ${data.results_count || 0}<br>
                            📐 Найдено формул: ${data.formulas_count || 0}<br>
                            <hr>
                            <small>🤖 Концепты формул сопоставлены с онтологией OntoMathPro</small>
                        `, 'success', 'uploadStatus');
                        fileInput.value = '';
                    } else {
                        showAlert('❌ Ошибка: ' + data.error, 'error', 'uploadStatus');
                    }
                } catch (error) {
                    showAlert('❌ Ошибка при загрузке: ' + error.message, 'error', 'uploadStatus');
                } finally {
                    showLoading(false, 'upload');
                }
            }
            
            function showAlert(message, type, containerId) {
                const container = document.getElementById(containerId);
                container.innerHTML = `<div class="alert alert-${type}">${message}</div>`;
                setTimeout(() => {
                    if (container.innerHTML.includes(message)) {
                        container.innerHTML = '';
                    }
                }, 10000);
            }
            
            function showLoading(show, type) {
                const loadingDiv = document.getElementById('loading');
                if (type === 'search') {
                    if (!show) return;
                    loadingDiv.style.display = show ? 'block' : 'none';
                    return;
                }
                loadingDiv.style.display = show ? 'block' : 'none';
                if (show && type === 'upload') {
                    document.getElementById('progressBar').style.display = 'block';
                } else if (!show) {
                    document.getElementById('progressBar').style.display = 'none';
                }
            }
            
            function updateProgress(percent) {
                const fill = document.getElementById('progressFill');
                fill.style.width = percent + '%';
            }
            
            function escapeHtml(text) {
                if (!text) return '';
                const div = document.createElement('div');
                div.textContent = text;
                return div.innerHTML;
            }
        </script>
    </body>
    </html>
    <?php
}

// Отображаем интерфейс только если это не AJAX запрос
if (empty($_POST) && empty($_FILES)) {
    renderInterface();
}
?>