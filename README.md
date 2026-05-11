# HttpClient v2 — Modern PHP 8.3

> Рефакторинг legacy-класса `httpClient.php` (908 строк, старый PHP) в современную версию на PHP 8.3.

## Содержание

- [Назначение](#-назначение)
- [Ключевые изменения](#-ключевые-изменения)
- [Требования](#-требования)
- [Быстрый старт](#-быстрый-старт)
- [Структура файлов](#-структура-файлов)
- [Публичный API](#-публичный-api)
- [Кэширование](#-кэширование)
- [Сравнение с legacy](#-сравнение-с-legacy)

---

## Назначение

`HttpClient` — HTTP-клиент для загрузки веб-страниц и бинарных данных с поддержкой:

- Одновременных запросов через `curl_multi` с `select()`
- Файлового кэширования с TTL и атомарной записью
- Автоматической конвертации кодировок (charset detection)
- Повторных попыток при ошибках
- POST-запросов

Новая версия полностью совместима по API с legacy-классом, но написана с нуля с использованием современных возможностей PHP 8.3.

---

## Ключевые изменения

| Legacy (v1) | Modern (v2) |
|---|---|
| `Cache_Lite` (внешний пакет) | Нативный `FileCache` (JSON + atomic write) |
| БД-кэш | Удалён |
| Setter-методы (`setConfig`, `setCookieJar`...) | DI через `HttpClientConfig` |
| `array()` синтаксис | `[]` синтаксис |
| Нет type-hints | Полная типизация + `strict_types` |
| `serialize/unserialize` кэш | `json_encode/json_decode` кэш |
| `curl_multi` без `select()` | `curl_multi` с `curl_multi_select()` |
| Глобальные константы (`SITES_PARSERS_DATA_PATH`) | Конфигурация через DI |
| `CURLOPT_BINARYTRANSFER` (deprecated) | `CURLOPT_RETURNTRANSFER` |
| Cookie-файл по `md5(microtime())` | Cookie-файл по `bin2hex(random_bytes())` |
| `ParserException` не объявлен | Собственный класс `ParserException` |
| Нет namespace | `namespace AiAgent\HttpClient` |
| `private var` без visibility | `private readonly` properties |

---

## Требования

- PHP 8.3+
- Расширения: `curl`, `mbstring`
- Файловая система с поддержкой `rename()` (atomic)

---

## Быстрый старт

### 1. Инициализация

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/v2/HttpClientConfig.php';
require_once __DIR__ . '/v2/CacheInterface.php';
require_once __DIR__ . '/v2/FileCache.php';
require_once __DIR__ . '/v2/HttpClient.php';

use AiAgent\HttpClient\HttpClient;
use AiAgent\HttpClient\HttpClientConfig;
use AiAgent\HttpClient\FileCache;

// Создаём конфигурацию
$config = new HttpClientConfig(
    cachePath: '/tmp/http-client-cache',
    maxThreads: 5,
    retries: 3,
    failWait: 2,
    cacheExpire: 8640000,
    defaultCharset: 'utf-8',
    defaultSrcCharset: 'windows-1251',
    userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
    cacheEnabled: true,
);

// Создаём кэш (опционально — передайте null для отключения)
$cache = new FileCache(
    basePath: '/tmp/http-client-cache',
    defaultTtl: 8640000,
);

// Создаём HTTP-клиент
$client = new HttpClient($config, $cache);
```

### 2. Загрузка одной страницы

```php
// Простой GET-запрос
$html = $client->getUrlText('https://example.com');

if ($html !== null) {
    echo "Загружено: " . strlen($html) . " байт\n";
} else {
    echo "Ошибка загрузки\n";
}
```

### 3. POST-запрос

```php
$html = $client->getUrlText(
    url: 'https://example.com/api',
    postData: ['key' => 'value', 'action' => 'submit'],
    useCache: true,
);
```

### 4. Многопоточная загрузка

```php
$urls = [
    'https://example.com/page1',
    'https://example.com/page2',
    'https://example.com/page3',
];

$results = $client->getMultiUrlText($urls);

foreach ($results as $url => $html) {
    if ($html !== null) {
        echo "{$url}: " . strlen($html) . " байт\n";
    }
}
```

### 5. Бинарные данные

```php
$binary = $client->getUrlBinary('https://example.com/image.png');

if ($binary !== null) {
    file_put_contents('/tmp/image.png', $binary);
}
```

---

## Структура файлов

```
v2/
├── HttpClient.php          # Основной класс HTTP-клиента
├── HttpClientConfig.php    # Конфигурация (DI-объект)
├── CacheInterface.php      # Интерфейс кэширования
├── FileCache.php           # Нативная файловая реализация кэша
└── ParserException.php     # Исключение для ошибок парсинга
```

### HttpClientConfig

```php
final class HttpClientConfig
{
    public function __construct(
        public readonly string $cachePath,      // Путь к кэшу
        public readonly int $maxThreads = 5,    // Макс. потоков
        public readonly int $retries = 3,       // Повторные попытки
        public readonly int $failWait = 2,      // Пауза между попытками (сек)
        public readonly int $cacheExpire = 8640000, // TTL кэша (сек)
        public readonly string $defaultCharset = 'utf-8',   // Целевая кодировка
        public readonly string $defaultSrcCharset = 'windows-1251', // Исходная кодировка
        public readonly string $userAgent = 'Mozilla/5.0...', // User-Agent
        public readonly bool $cacheEnabled = true,  // Вкл/выкл кэш
    ) {}
}
```

### FileCache

Реализует `CacheInterface` с форматом хранения `<timestamp>\n<json_data>`. Использует атомарную запись через временный файл + `rename()` для защиты от повреждения при параллельном доступе.

---

## Публичный API

| Метод | Описание |
|-------|----------|
| `getUrlText(string $url, ?array $postData = null, bool $useCache = true): string\|null` | Загрузить текстовый контент по URL |
| `getMultiUrlText(array $masUrls, $handler = false, $handlerOptions = null, ?array $postData = null, bool $useCache = true): array\|bool` | Загрузить текстовый контент по массиву URL |
| `getUrlBinary(string $url, ?array $postData = null, bool $useCache = true): string\|null` | Загрузить бинарные данные по URL |
| `getMultiUrlBinary(array $masUrls, $handler = false, $handlerOptions = null, ?array $postData = null, bool $useCache = true): array\|bool` | Загрузить бинарные данные по массиву URL |

**Все setter-методы удалены.** Конфигурация передаётся через `HttpClientConfig` в конструктор.

---

## Кэширование

### Как работает

1. Ключ кэша генерируется через `hash('xxh3', json_encode([$url, $postData]))`
2. Данные сохраняются в формате `<timestamp>\n<json_data>`
3. При чтении проверяется TTL — если истёк, файл удаляется и возвращается `null`
4. Запись атомарная: данные пишутся во временный файл, затем `rename()`

### Отключение кэша

Передайте `null` вместо `FileCache` в конструктор `HttpClient`:

```php
$client = new HttpClient($config, cache: null);
```

Или отключите кэширование в конфиге:

```php
$config = new HttpClientConfig(
    cachePath: '/tmp/http-client-cache',
    cacheEnabled: false,
    // ...
);
```

---

## Сравнение с legacy

| Аспект | Legacy (`httpClient.php`) | Modern (`v2/`) |
|--------|--------------------------|----------------|
| Размер | 908 строк | ~390 строк (HttpClient) |
| Зависимости | `Cache_Lite` (внешний) | Только PHP stdlib |
| Кэширование | `serialize()` + БД | `json_encode()` + файлы |
| Типизация | Нет | Полная (`strict_types`) |
| Конфигурация | Setter-методы | DI через `HttpClientConfig` |
| Многопоточность | `curl_multi` без `select()` | `curl_multi` + `select()` |
| Cookie | `md5(microtime())` (коллизии) | `bin2hex(random_bytes())` |
| Namespace | Нет | `AiAgent\HttpClient` |
| Видимость свойств | public (по умолчанию) | `private readonly` |

> **Legacy-файл `httpClient.php` не тронут.** Новая версия существует параллельно в каталоге `v2/`.

---

## License

Проект является частью `AiAgent` и наследует лицензию родительского проекта.
