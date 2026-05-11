<?php

declare(strict_types=1);

/**
 * Пример использования HttpClient v2 для получения списка моделей
 * через API http://192.168.250.4:8080/v1/models.
 *
 * Запуск: php example.php
 */

// Подключаем файлы напрямую (без Composer)
require_once __DIR__ . '/v2/HttpClientConfig.php';
require_once __DIR__ . '/v2/CacheInterface.php';
require_once __DIR__ . '/v2/FileCache.php';
require_once __DIR__ . '/v2/ParserException.php';
require_once __DIR__ . '/v2/HttpClient.php';

use HttpClient\HttpClient;
use HttpClient\HttpClientConfig;
use HttpClient\FileCache;
use HttpClient\ParserException;

// ---------------------------------------------------------------------------
// 1. Настройка пути к кэшу (локальная директория)
// ---------------------------------------------------------------------------
$cacheDir = __DIR__ . '/.cache';

// ---------------------------------------------------------------------------
// 2. Инициализация FileCache
// ---------------------------------------------------------------------------
// FileCache принимает: basePath (string), defaultTtl (int)
$fileCache = new FileCache($cacheDir, defaultTtl: 3600);

// ---------------------------------------------------------------------------
// 3. Инициализация HttpClientConfig
// ---------------------------------------------------------------------------
// HttpClientConfig принимает:
//   cachePath           (string)  — путь к директории кэша
//   maxThreads          (int)     — макс. кол-во параллельных потоков (по умолч. 5)
//   retries             (int)     — кол-во повторных попыток (по умолч. 3)
//   failWait            (int)     — пауза между неудачными попытками в секундах (по умолч. 2)
//   cacheExpire         (int)     — время жизни кэша в секундах (по умолч. 8640000)
//   defaultCharset      (string)  — целевая кодировка (по умолч. 'utf-8')
//   defaultSrcCharset   (string)  — кодировка по умолчанию для исходных данных (по умолч. 'windows-1251')
//   userAgent           (string)  — User-Agent (по умолч. 'Mozilla/5.0 ...')
//   cacheEnabled        (bool)    — включён ли кэш (по умолч. true)
$config = new HttpClientConfig(
    cachePath: $cacheDir,
    maxThreads: 5,
    retries: 3,
    failWait: 2,
    cacheExpire: 3600,
    defaultCharset: 'utf-8',
    defaultSrcCharset: 'windows-1251',
    userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    cacheEnabled: true,
);

// ---------------------------------------------------------------------------
// 4. Инициализация HttpClient
// ---------------------------------------------------------------------------
// HttpClient конструктор: (HttpClientConfig $config, ?CacheInterface $cache = null, ?object $events = null)
$client = new HttpClient($config, $fileCache);

// ---------------------------------------------------------------------------
// 5. Запрос к API
// ---------------------------------------------------------------------------
//$url = 'http://192.168.250.4:8080/v1/models';
$url = 'https://jsonplaceholder.typicode.com/todos/1';

echo "Запрос к API: {$url}\n";
echo str_repeat('-', 60) . "\n";

try {
    // getUrlText(url, postData, useCache): ?string
    // Возвращает строку с ответом или null при ошибке
    $response = $client->getUrlText($url);

    if ($response === null) {
        echo "Ошибка: не удалось получить ответ от сервера.\n";
        exit(1);
    }

    // ------------------------------------------------------------------
    // 6. Декодирование JSON
    // ------------------------------------------------------------------
    $data = json_decode($response, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        throw new ParserException(
            "Ошибка декодирования JSON: " . json_last_error_msg()
        );
    }

    // ------------------------------------------------------------------
    // 7. Вывод списка моделей
    // ------------------------------------------------------------------
    // Структура ответа LMStudio:
    //   models[] — массив моделей с полями: name, model, type, description
    //   data[]   — массив с полями: id, object, created, owned_by, meta
    // ------------------------------------------------------------------
    if (isset($data['models']) && is_array($data['models'])) {
        echo "Найдено моделей: " . count($data['models']) . "\n";
        echo str_repeat('-', 60) . "\n";

        foreach ($data['models'] as $index => $model) {
            $modelName = $model['name'] ?? $model['model'] ?? 'без имени';
            $modelType = $model['type'] ?? 'не указан';
            $desc      = $model['description'] ?? '';

            printf(
                "%3d. Название: %-40s | Тип: %-15s\n",
                $index + 1,
                $modelName,
                $modelType
            );

            if ($desc !== '') {
                printf("   Описание: %s\n", $desc);
            }
        }

        // Дополнительно — подробная информация из data[]
        if (isset($data['data']) && is_array($data['data']) && count($data['data']) > 0) {
            echo "\n" . str_repeat('-', 60) . "\n";
            echo "Подробная информация:\n";
            echo str_repeat('-', 60) . "\n";

            foreach ($data['data'] as $index => $item) {
                $id      = $item['id'] ?? 'без ID';
                $ownedBy = $item['owned_by'] ?? 'не указан';
                $created = $item['created'] ?? 'неизвестно';
                $meta    = $item['meta'] ?? [];

                printf("ID: %s\n", $id);
                printf("Владелец: %s\n", $ownedBy);
                printf("Создан: %s\n", $created !== 'неизвестно' ? date('Y-m-d H:i:s', $created) : $created);

                if (!empty($meta)) {
                    echo "Мета:\n";
                    foreach ($meta as $key => $value) {
                        if ($value !== '' && $value !== null) {
                            printf("  %s: %s\n", $key, $value);
                        }
                    }
                }
            }
        }
    } else {
        echo "Ответ от сервера:\n";
        echo json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    }

} catch (ParserException $e) {
    echo "Ошибка парсера: " . $e->getMessage() . "\n";
    exit(1);
} catch (\Throwable $e) {
    echo "Неожиданная ошибка: " . $e->getMessage() . "\n";
    exit(1);
}
