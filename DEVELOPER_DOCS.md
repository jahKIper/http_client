# DEVELOPER DOCS — HttpClient v2 (PHP 8.3)

> Полная техническая документация для разработчиков.
> Путь к исходникам: `v2/`
> Пространство имён: `AiAgent\HttpClient`

---

## Содержание

1. [Архитектура](#1-архитектура)
2. [Жизненный цикл запроса](#2-жизненный-цикл-запроса)
3. [Кэширование (детали FileCache)](#3-кэширование-детали-filecache)
4. [Многопоточность (curl_multi)](#4-многопоточность-curl_multi)
5. [Обработка ошибок](#5-обработка-ошибок)
6. [Расширение (как добавить свой кэш)](#6-расширение-как-добавить-свой-кэш)
7. [Чек-лист для разработчика](#7-чек-лист-для-разработчика)

---

## 1. Архитектура

### 1.1. Обзор

HttpClient v2 — это HTTP-клиент для загрузки веб-страниц и бинарных данных, написанный на PHP 8.3 с полной типизацией, `declare(strict_types=1)` и namespace `AiAgent\HttpClient`.

Проект состоит из 5 файлов:

```
v2/
├── HttpClient.php          # Основной класс, ядро HTTP-клиента
├── HttpClientConfig.php    # Immutable-конфигурация (DI-объект)
├── CacheInterface.php      # Контракт кэширования
├── FileCache.php           # Нативная файловая реализация кэша
└── ParserException.php     # Исключение для ошибок парсинга
```

### 1.2. Классы и их роли

#### HttpClient (final class)

Фасад-клиент. Инкапсулирует всю логику HTTP-запросов: одиночные и мульти-запросы, кэширование, конвертация кодировок, retry-механизм.

```
HttpClient
├── config: HttpClientConfig    (readonly)
├── cache: ?CacheInterface      (readonly)
├── events: ?object             (readonly)
├── curl: ?CurlHandle           (mutable)
├── options: array              (mutable)
├── lastCache: ?string          (mutable)
├── lastCtype: ?string          (mutable)
├── lastHttpStatus: ?int        (mutable)
├── lastReqTime: ?DateTimeImmutable (mutable)
└── cookieFile: ?string         (mutable)
```

**Ключевые свойства:**

| Свойство | Тип | Описание |
|-----------|-----|----------|
| `config` | `HttpClientConfig` | Immutable-конфигурация |
| `cache` | `?CacheInterface` | Кэш (null = отключён) |
| `events` | `?object` | Объект событий для логирования |
| `curl` | `?CurlHandle` | Основной cURL-хендл |
| `options` | `array` | Дополнительные cURL-опции |
| `lastHttpStatus` | `?int` | HTTP-код последнего ответа |
| `lastCtype` | `?string` | Content-Type последнего ответа |

#### HttpClientConfig (final class)

Immutable-конфигурация через конструктор. Все поля `public readonly` — после создания объект не может быть изменён.

```php
final class HttpClientConfig
{
    public readonly string $cachePath;          // Путь к кэшу (обязательно)
    public readonly int    $maxThreads = 5;     // Макс. потоков curl_multi
    public readonly int    $retries = 3;        // Повторные попытки
    public readonly int    $failWait = 2;       // Пауза между попытками (сек)
    public readonly int    $cacheExpire = 8640000; // TTL кэша (сек)
    public readonly string $defaultCharset = 'utf-8';   // Целевая кодировка
    public readonly string $defaultSrcCharset = 'windows-1251'; // Исходная по умолчанию
    public readonly string $userAgent = 'Mozilla/5.0...'; // User-Agent
    public readonly bool   $cacheEnabled = true;  // Вкл/выкл кэш
}
```

**Почему readonly-конструктор?**

- Объект-конфигурация создаётся один раз и передаётся в HttpClient через DI.
- `readonly` гарантирует, что HttpClient не может изменить конфигурацию «на лету».
- Это позволяет сделать свойства HttpClient тоже `readonly` (кроме `curl`, `options`, `lastHttpStatus` и т.д., которые меняются в процессе работы).

#### CacheInterface (interface)

Контракт для кэширования. HttpClient не зависит от конкретной реализации кэша.

```php
interface CacheInterface
{
    public function get(string $key): ?string;
    public function set(string $key, string $data, int $ttl): bool;
    public function delete(string $key): bool;
}
```

**Методы:**

| Метод | Описание |
|-------|----------|
| `get(string $key): ?string` | Получить данные по ключу. Возвращает `null` если ключ не найден или истёк TTL. |
| `set(string $key, string $data, int $ttl): bool` | Сохранить данные. `ttl` — время жизни в секундах. Возвращает `false` при ошибке записи. |
| `delete(string $key): bool` | Удалить ключ. Возвращает `false` если файл не существует. |

#### FileCache (final class)

Нативная файловая реализация `CacheInterface`. Использует формат `<unix_timestamp>\n<json_data>` и атомарную запись через `tmp + rename`.

Подробности — в разделе 3.

#### ParserException (class)

Расширяет `\RuntimeException`. Используется для сигнализации ошибок парсинга/загрузки.

```php
class ParserException extends \RuntimeException { ... }
```

### 1.3. Диаграмма взаимодействия

```
┌─────────────────────────────────────────────────────────────┐
│                        HttpClient                            │
│                                                             │
│  ┌──────────────┐    ┌──────────────┐    ┌─────────────┐  │
│  │  getUrlText() │───>│  loadPage()  │───>│  curl_exec()│  │
│  │  getUrlBinary │    │              │    └─────────────┘  │
│  │              │    │              │                       │
│  │  getMulti... │───>│  loadPages() │───>│  curl_multi_* │  │
│  └──────────────┘    └──────────────┘    └─────────────┘  │
│           │                │                │               │
│           │                │                │               │
│           │                ▼                ▼               │
│           │         ┌──────────┐    ┌─────────────┐       │
│           │         │  Cache   │    │  Network    │       │
│           │         │  (get/set)│   │  (curl)     │       │
│           │         └──────────┘    └─────────────┘       │
│           │                │                               │
│           │                ▼                               │
│           │         ┌──────────────┐                      │
│           │         │ convertEncoding() │                  │
│           │         └──────────────┘                      │
└─────────────────────────────────────────────────────────────┘
```

---

## 2. Жизненный цикл запроса

### 2.1. Одиночный запрос (loadPage)

```
getUrlText(url, postData, useCache)
    │
    ▼
loadPage(url, postData, useCache, bText)
    │
    ├─► 1. Проверка кэша
    │     generateCacheKey(url, postData)
    │     cache->get(key)
    │     if (cached !== null) → return decoded data
    │
    ├─► 2. waitPause()
    │     if (lastReqTime exists && reqPause > 0)
    │         sleep(until next request)
    │
    ├─► 3. Retry-цикл (retries раз)
    │     curl_reset(curl)
    │     setCurlDefaults()
    │     curl_setopt(url, postData, ...)
    │     ob_start() + curl_exec()
    │     if (curl_errno != 0) → sleep(failWait) → continue
    │     else → break
    │
    ├─► 4. Проверка HTTP-кода
    │     httpCode = curl_getinfo(HTTP_CODE)
    │     if (httpCode != 200 && !ignoreBadCodes) → return null
    │
    ├─► 5. Проверка данных
    │     if (retData === false || retData === null)
    │         throw ParserException
    │
    ├─► 6. Конвертация кодировки (если bText)
    │     convertEncoding(data, contentType)
    │
    ├─► 7. Сохранение в кэш (если enabled)
    │     cache->set(key, json_encode(data), cacheExpire)
    │
    └─► return data
```

### 2.2. Многопоточный запрос (loadPages)

```
getMultiUrlText(urls, handler, handlerOptions, postData, useCache)
    │
    ▼
loadPages(urls, postData, useCache, handler, handlerOptions, bText)
    │
    ├─► 1. Инициализация curl_multi
    │     mh = curl_multi_init()
    │
    ├─► 2. Подготовка handles
    │     for each url:
    │         if (cache hit) → add to results / call handler → continue
    │         ch = curl_init()
    │         setCurlDefaults(ch)
    │         curl_multi_add_handle(mh, ch)
    │
    ├─► 3. waitPause()
    │
    ├─► 4. Основной цикл
    │     do {
    │         curl_multi_exec(mh, running)
    │         if (running changed) {
    │             info = curl_multi_info_read(mh)
    │             handle = info['handle']
    │             content = curl_multi_getcontent(handle)
    │             process content (encoding, cache, handler)
    │         }
    │         curl_multi_select(mh, 1.0)  // sleep until activity
    │     } while (running > 0)
    │
    ├─► 5. Очистка
    │     for each ch: curl_multi_remove_handle(mh, ch); curl_close(ch)
    │     curl_multi_close(mh)
    │
    └─► return results / true (if handler)
```

### 2.3. Генерация ключа кэша

```php
private function generateCacheKey(string $url, ?array $postData): string
{
    return hash('xxh3', json_encode([$url, $postData], JSON_THROW_ON_ERROR));
}
```

**Почему xxh3?**

- xxh3 — 64-битный хеш с отличной скоростью и распределением.
- `json_encode([$url, $postData])` обеспечивает детерминированную сериализацию.
- Результат — строка длиной 16 символов (hex), что делает её удобной для использования в качестве имени файла.

**Пример:**

```php
generateCacheKey('https://example.com', null)
    → hash('xxh3', '["https://example.com",null]')
    → 'a1b2c3d4e5f67890' (16 hex chars)
```

### 2.4. Конвертация кодировки

```php
private function convertEncoding(string $data, string $ctype): string
{
    // 1. Если autoConv отключён — вернуть как есть
    if (!$this->autoConv) return $data;

    // 2. Определить исходную кодировку
    //    а) Из Content-Type заголовка: charset=xxx
    //    б) Из <meta charset="..."> тега
    //    в) По умолчанию: defaultSrcCharset (windows-1251)

    // 3. Заменить charset в meta-тегах на целевой
    $data = preg_replace($metaCharsetPattern, '$1' . $this->defaultCharset, $data);

    // 4. Конвертировать
    $data = mb_convert_encoding($data, $this->defaultCharset, $srcCharset);

    return $data;
}
```

**Алгоритм определения charset:**

1. **Content-Type заголовок:** `preg_match('/charset=([^;]+)$/', $ctype, $regs)`
2. **Meta-тег:** `preg_match('#(<meta\s+(http-equiv=["\']?Content-Type["\']?\s+)?content=["\']?[^>]*?charset=)([^"\'\s;]+)#i', $data, $regs)`
3. **Fallback:** `defaultSrcCharset` (по умолчанию `windows-1251`)

**Особенность:** `-1251` в названии charset автоматически заменяется на `windows-1251`.

---

## 3. Кэширование (детали FileCache)

### 3.1. Формат файла

```
<unix_timestamp>\n<json_encoded_payload>
```

**Пример файла на диске:**

```
1716000000
{"data":"<html>...</html>","contentType":"text/html; charset=utf-8"}
```

**Структура:**

| Часть | Описание |
|-------|----------|
| Строка 1 | Unix timestamp момента создания кэша |
| `\n` | Разделитель |
| Строка 2+ | JSON-кодированные данные (data + contentType) |

### 3.2. Метод get()

```
get(key):
    path = resolvePath(key)
    if (!is_file(path)) → return null

    content = file_get_contents(path)
    if (content === false) → return null

    parts = explode("\n", content, 2)
    if (count(parts) != 2) → delete(key), return null

    ttlStr, data = parts
    ttl = (int) ttlStr

    if (defaultTtl > 0 && (time() - ttl) > defaultTtl)
        delete(key)
        return null

    return data
```

**Ключевые моменты:**

- **TTL проверяется при чтении**, а не при записи. Это означает, что кэш может «пережить» перезапись файла — если файл был записан давно, но прочитан только сейчас, TTL всё равно будет проверен.
- **Повреждённые файлы** (не соответствующие формату) автоматически удаляются.
- **`resolvePath()`** экранирует `/`, `\` и `..` в ключе для безопасности.

### 3.3. Метод set()

```
set(key, data, ttl):
    path = resolvePath(key)
    dir = dirname(path)

    if (!is_dir(dir))
        mkdir(dir, 0o755, recursive=true)

    content = time() . "\n" . data

    tmpFile = path + '.tmp.' + bin2hex(random_bytes(8))
    result = file_put_contents(tmpFile, content, LOCK_EX)

    if (result === false)
        @unlink(tmpFile)
        return false

    return rename(tmpFile, path)
```

**Почему атомарная запись?**

- `file_put_contents` с `LOCK_EX` блокирует файл на запись.
- `rename()` на POSIX — атомарная операция (даже если файл назначения существует).
- Если процесс упадёт между `file_put_contents` и `rename`, временный файл останется на диске, но не будет прочитан (так как `get()` ищет файлы без `.tmp.xxx` суффикса).
- `bin2hex(random_bytes(8))` обеспечивает уникальность имени временного файла (64-битное пространство, вероятность коллизии ~10^-19).

### 3.4. Метод delete()

```
delete(key):
    path = resolvePath(key)
    return @unlink(path)
```

### 3.5. Структура кэша на диске

```
/tmp/http-client-cache/
├── a1b2c3d4e5f67890
├── b2c3d4e5f6789012
├── c3d4e5f678901234
└── ...
```

Каждый ключ — это имя файла. Путь формируется как `basePath + safeKey`, где safeKey — хеш без `/`, `\` и `..`.

### 3.6. Жизненный цикл кэшированного элемента

```
1. HttpClient.loadPage() запрашивает страницу
2. Ключ генерируется: generateCacheKey(url, postData)
3. Если кэш включён:
   a. cache->get(key) — проверка
   b. Если кэш пуст — загрузка с сети
   c. После загрузки: cache->set(key, json_data, cacheExpire)
4. При следующем запросе — данные берутся из кэша
5. При истечении TTL — кэш автоматически удаляется при чтении
```

---

## 3.7. FileCache vs legacy Cache_Lite

| Аспект | Legacy (Cache_Lite) | Modern (FileCache) |
|--------|---------------------|---------------------|
| Зависимость | Внешний пакет | Только PHP stdlib |
| Формат | `serialize()` | `json_encode()` |
| TTL | Встроенный механизм | Собственный (timestamp в файле) |
| Атомарность | Нет | Да (tmp + rename) |
| БД-кэш | Да (gzcompress) | Нет |
| Размер кода | ~200 строк (Cache_Lite) | ~90 строк (FileCache) |

---

## 4. Многопоточность (curl_multi)

### 4.1. Архитектура curl_multi

HttpClient использует `curl_multi_*` API для параллельных HTTP-запросов. Это не потоки в смысле pthreads — это мультиплексирование нескольких cURL-хендлов в одном потоке через libcurl.

```
┌─────────────────────────────────────────────────┐
│                  Main Thread                      │
│                                                   │
│  curl_multi_init()                                │
│  ├── curl_init() → curl_multi_add_handle(mh, ch1) │
│  ├── curl_init() → curl_multi_add_handle(mh, ch2) │
│  ├── curl_init() → curl_multi_add_handle(mh, ch3) │
│  └── ...                                          │
│                                                   │
│  ┌───────────────────────────────────────────┐   │
│  │  curl_multi_exec(mh, running)             │   │
│  │  curl_multi_select(mh, 1.0)  ← sleep      │   │
│  │  curl_multi_info_read(mh)  ← check done   │   │
│  │  curl_multi_getcontent(ch) ← read data    │   │
│  └───────────────────────────────────────────┘   │
│                                                   │
│  curl_multi_close(mh)                             │
└─────────────────────────────────────────────────┘
```

### 4.2. curl_multi_select()

`curl_multi_select()` — ключевой метод для эффективного ожидания. Вместо busy-waiting (постоянного опроса), select() блокирует поток до появления событий на файловых дескрипторах cURL.

```php
do {
    $status = curl_multi_exec($mh, $running);
    if ($status === CURLM_OK) {
        curl_multi_select($mh, 1.0);  // Sleep until activity or 1s timeout
    }

    if ($running !== $prevRunning) {
        $info = curl_multi_info_read($mh);
        // Process completed request...
    }
    $prevRunning = $running;
} while ($running > 0);
```

**Почему `curl_multi_select(mh, 1.0)` с таймаутом 1 секунды?**

- Без select() цикл будет busy-wait, потребляя 100% CPU.
- С select() без таймаута — поток может зависнуть, если libcurl не сообщит о завершении.
- Таймаут 1 секунда — компромисс между отзывчивостью и нагрузкой на CPU.

### 4.3. Обработка завершённых запросов

```php
if ($running !== $prevRunning) {
    $info = curl_multi_info_read($mh);
    if (is_array($info) && ($ch = $info['handle'])) {
        $url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $content = curl_multi_getcontent($ch);
        $curl_errno = curl_errno($ch);

        // Обработка ошибки
        if ($curl_errno !== 0) {
            $this->log("Multi CURL error '{$curl_errno}' at url: '{$url}'!");
        }

        // Обработка HTTP-кода
        $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        // Конвертация кодировки
        if ($bText) {
            $content = $this->convertEncoding($content, $ctype);
        }

        // Кэширование
        if ($this->cacheEnabled && ...) {
            $this->cache->set(...);
        }

        // Callback или результат
        if ($handler !== false) {
            call_user_func($handler, $handlerOptions, $url, $content);
        } else {
            $results[$url] = $content;
        }
    }
}
```

### 4.4. Очистка ресурсов

```php
foreach ($chs as $ch) {
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
}
curl_multi_close($mh);
```

**Важно:** Каждый хендл должен быть удалён из multi-handle перед закрытием. Пропуск `curl_multi_remove_handle()` приводит к утечке ресурсов.

### 4.5. Распределение URL по батчам

`getMultiUrlText()` разбивает массив URL на батчи по `maxThreads` элементов:

```php
// Пример: 13 URL, maxThreads = 5
// Батч 1: URL[0..4]   (5 элементов)
// Батч 2: URL[5..9]   (5 элементов)
// Батч 3: URL[10..12] (3 элемента)
```

Каждый батч обрабатывается последовательно через `loadPages()`.

---

## 5. Обработка ошибок

### 5.1. ParserException

```php
throw new ParserException("Can't get response for url: '{$url}'!");
```

Исключение выбрасывается в двух случаях:

1. **loadPage():** `curl_exec()` вернул `false` или `null` после всех retry-попыток.
2. **loadPages():** `curl_multi_getcontent()` вернул `false` или `null` (кроме HTTP 301).

### 5.2. Поведение при HTTP != 200

| Сценарий | Поведение |
|----------|----------|
| `ignoreBadCodes = false` (по умолчанию) | Возврат `null` для одиночного запроса; `null` в результатах для мульти |
| `ignoreBadCodes = true` | Данные возвращаются, лог пишется |

### 5.3. Retry-механизм

```php
for ($try = 0; $try < $this->retries; $try++) {
    curl_reset($this->curl);
    $this->setCurlDefaults();
    // ... curl_exec ...
    $curl_errno = curl_errno($this->curl);
    if ($curl_errno !== 0) {
        if ($this->failWait > 0) {
            sleep($this->failWait);
        }
        continue;
    }
    break;
}
```

**Параметры:**

| Параметр | Значение по умолчанию | Описание |
|----------|----------------------|----------|
| `retries` | 3 | Максимум попыток |
| `failWait` | 2 сек | Пауза между неудачными попытками |

**Пример:** При `retries=3, failWait=2`:
- Попытка 1 → ошибка → sleep(2)
- Попытка 2 → ошибка → sleep(2)
- Попытка 3 → ошибка → цикл завершён
- Итого: до 4 секунд задержки

### 5.4. Логирование

```php
private function log(string $message): void
{
    if ($this->events !== null) {
        $this->events->addAutoParser(PARSER_EVENT_REPORT, $message);
    } else {
        printf("[%s] %s\n", date('H:i:s'), $message);
    }
}
```

**Два режима:**

1. **С events-объектом:** сообщения передаются через `$this->events->addAutoParser(PARSER_EVENT_REPORT, $message)`.
2. **Без events:** сообщения выводятся в stdout с временной меткой.

### 5.5. Таблица ошибок

| Ошибка | Исключение | Возврат |
|--------|-----------|---------|
| curl_errno != 0 после всех retry | Нет | `null` (или данные из последнего retry) |
| HTTP != 200, ignoreBadCodes=false | Нет | `null` |
| curl_multi_getcontent = false | `ParserException` | — |
| curl_multi_init() = false | Нет | `false` |
| cache->set() = false | Нет | Данные всё равно возвращаются |
| convertEncoding: charset не найден | Нет | `defaultSrcCharset` |

---

## 6. Расширение (как добавить свой кэш)

### 6.1. Реализация CacheInterface

Для добавления собственного кэша (Redis, Memcached, APCu и т.д.) реализуйте `CacheInterface`:

```php
<?php
declare(strict_types=1);

namespace AiAgent\HttpClient;

class RedisCache implements CacheInterface
{
    private \Redis $redis;

    public function __construct(string $host = '127.0.0.1', int $port = 6379)
    {
        $this->redis = new \Redis();
        $this->redis->connect($host, $port);
    }

    public function get(string $key): ?string
    {
        $data = $this->redis->get($key);
        if ($data === false || $data === null) {
            return null;
        }
        // Парсим формат: "<ttl>\n<json_data>"
        $parts = explode("\n", $data, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$ttlStr, $payload] = $parts;
        $ttl = (int) $ttlStr;
        if ((time() - $ttl) > 0) {
            $this->delete($key);
            return null;
        }
        return $payload;
    }

    public function set(string $key, string $data, int $ttl): bool
    {
        // Формат: "<timestamp>\n<json_data>"
        $content = time() . "\n" . $data;
        return $this->redis->set($key, $content, $ttl) === true;
    }

    public function delete(string $key): bool
    {
        return $this->redis->del($key) >= 0;
    }
}
```

### 6.2. Использование с HttpClient

```php
$config = new HttpClientConfig(
    cachePath: '/tmp/http-client-cache',
    cacheEnabled: true,
);

$cache = new RedisCache('127.0.0.1', 6379);
$client = new HttpClient($config, $cache);
```

### 6.3. Важные правила для реализации CacheInterface

1. **Формат данных:** `"<unix_timestamp>\n<json_data>"` — HttpClient ожидает именно этот формат.
2. **TTL-проверка:** `get()` должен проверять TTL и удалять истёкшие записи.
3. **Атомарность:** `set()` должен быть атомарным (используйте `rename` или транзакции).
4. **null для отсутствующих ключей:** `get()` возвращает `null` если ключ не найден или истёк.
5. **Безопасность путей:** `resolvePath()` должен экранировать `/`, `\` и `..`.

### 6.4. Пример: APCu-кэш

```php
class ApcuCache implements CacheInterface
{
    public function get(string $key): ?string
    {
        $data = apcu_fetch($key, $success);
        if (!$success) {
            return null;
        }
        $parts = explode("\n", $data, 2);
        if (count($parts) !== 2) {
            return null;
        }
        [$ttlStr, $payload] = $parts;
        $ttl = (int) $ttlStr;
        if ((time() - $ttl) > 0) {
            apcu_delete($key);
            return null;
        }
        return $payload;
    }

    public function set(string $key, string $data, int $ttl): bool
    {
        $content = time() . "\n" . $data;
        return apcu_store($key, $content, $ttl);
    }

    public function delete(string $key): bool
    {
        return apcu_delete($key);
    }
}
```

---

## 7. Чек-лист для разработчика

### Перед коммитом

- [ ] Все новые классы имеют `declare(strict_types=1)`
- [ ] Все новые классы в namespace `AiAgent\HttpClient`
- [ ] Все свойства типизированы
- [ ] Все публичные методы имеют return type hints
- [ ] Все параметры методов имеют type hints
- [ ] Нет `array()` — использовать `[]`
- [ ] Нет `serialize/unserialize` — использовать `json_encode/json_decode`
- [ ] Нет `CURLOPT_BINARYTRANSFER` (deprecated)
- [ ] Нет глобальных констант — использовать DI
- [ ] Нет setter-методов в HttpClientConfig
- [ ] HttpClient — `final class`
- [ ] HttpClientConfig — `final class`
- [ ] FileCache — `final class`
- [ ] ParserException extends `\RuntimeException`

### При добавлении нового метода в HttpClient

- [ ] Метод приватный (если не публичный API)
- [ ] Все параметры типизированы
- [ ] Return type указан
- [ ] Кэш проверяется/сохраняется при необходимости
- [ ] `curl_reset()` вызывается перед каждым новым запросом
- [ ] `ParserException` бросается при критических ошибках
- [ ] Логирование через `$this->log()` или `$this->events`

### При добавлении нового кэша

- [ ] Реализован `CacheInterface`
- [ ] Формат данных: `"<timestamp>\n<json_data>"`
- [ ] `get()` проверяет TTL и удаляет истёкшие записи
- [ ] `set()` атомарный (tmp + rename или транзакция)
- [ ] `delete()` возвращает `bool`
- [ ] Протестирован с HttpClient

### При работе с curl_multi

- [ ] Каждый handle добавляется через `curl_multi_add_handle()`
- [ ] Каждый handle удаляется через `curl_multi_remove_handle()` перед `curl_close()`
- [ ] `curl_multi_close()` вызывается в конце
- [ ] `curl_multi_select()` используется для sleep
- [ ] `curl_multi_info_read()` проверяется при изменении `running`
- [ ] `curl_multi_getcontent()` проверяется на `false`/`null`
- [ ] URL разбивается на батчи по `maxThreads`

### При конвертации кодировки

- [ ] `convertEncoding()` вызывается только для текстовых данных (`bText = true`)
- [ ] Charset определяется из Content-Type, затем из meta-тегов
- [ ] Fallback — `defaultSrcCharset`
- [ ] `-1251` заменяется на `windows-1251`
- [ ] `mb_convert_encoding()` вызывается с корректными параметрами

### Безопасность

- [ ] Ключи кэша экранированы (нет `../` инъекций)
- [ ] Временные файлы кэша уникальны (`random_bytes`)
- [ ] `rename()` атомарен на целевой ФС
- [ ] `json_encode()` с `JSON_THROW_ON_ERROR` для безопасности
- [ ] `curl_reset()` вызывается перед каждым запросом (очистка состояния)

---

## 8. Интеграция в другие проекты

### 8.1. Необходимые файлы

Для использования HttpClient v2 в другом проекте скопируйте содержимое каталога `v2/`:

```
v2/
├── HttpClient.php
├── HttpClientConfig.php
├── CacheInterface.php
├── FileCache.php
└── ParserException.php
```

### 8.2. Способы подключения

#### Вариант А: Composer Autoloader (рекомендуется)

Если ваш проект использует Composer, добавьте путь к каталогу `v2/` в `composer.json`:

```json
{
    "autoload": {
        "psr-4": {
            "AiAgent\\HttpClient\\": "path/to/v2/"
        }
    }
}
```

Затем выполните `composer dump-autoload`.

#### Вариант Б: Ручное подключение

Для простых скриптов подключите файлы вручную:

```php
require_once __DIR__ . '/path/to/v2/HttpClientConfig.php';
require_once __DIR__ . '/path/to/v2/CacheInterface.php';
require_once __DIR__ . '/path/to/v2/FileCache.php';
require_once __DIR__ . '/path/to/v2/ParserException.php';
require_once __DIR__ . '/path/to/v2/HttpClient.php';
```

### 8.3. Пример минимального использования

```php
<?php
declare(strict_types=1);

use AiAgent\HttpClient\HttpClient;
use AiAgent\HttpClient\HttpClientConfig;
use AiAgent\HttpClient\FileCache;

// 1. Настройка кэша
$cacheDir = sys_get_temp_dir() . '/http_client_cache';
if (!is_dir($cacheDir)) {
    mkdir($cacheDir, 0755, true);
}

$cache = new FileCache($cacheDir, 3600); // TTL 1 час

// 2. Конфигурация
$config = new HttpClientConfig(
    cachePath: $cacheDir,
    retries: 3,
    failWait: 2,
    cacheExpire: 3600,
    defaultCharset: 'utf-8',
    cacheEnabled: true
);

// 3. Инициализация клиента
$client = new HttpClient($config, $cache);

// 4. Запрос
try {
    $response = $client->getUrlText('https://api.example.com/data');
    if ($response !== null) {
        echo "Успешно загружено: " . strlen($response) . " байт\n";
    } else {
        echo "Ошибка загрузки\n";
    }
} catch (ParserException $e) {
    echo "Ошибка парсера: " . $e->getMessage() . "\n";
}
```

---

## Приложение A: Сводка публичного API

| Метод | Подпись | Описание |
|-------|---------|----------|
| `getUrlText` | `(string $url, ?array $postData = null, bool $useCache = true): string\|null` | GET/POST текстовый контент |
| `getUrlBinary` | `(string $url, ?array $postData = null, bool $useCache = true): string\|null` | GET/POST бинарные данные |
| `getMultiUrlText` | `(array $masUrls, $handler, $handlerOptions, ?array $postData, bool $useCache): array\|bool` | Мульти GET/POST текст |
| `getMultiUrlBinary` | `(array $masUrls, $handler, $handlerOptions, ?array $postData, bool $useCache): array\|bool` | Мульти GET/POST бинарные |

## Приложение B: Сводка HttpClientConfig

| Параметр | Тип | По умолчанию | Описание |
|----------|-----|-------------|----------|
| `cachePath` | `string` | (обязательно) | Путь к кэшу |
| `maxThreads` | `int` | 5 | Макс. потоков curl_multi |
| `retries` | `int` | 3 | Повторные попытки |
| `failWait` | `int` | 2 | Пауза между retry (сек) |
| `cacheExpire` | `int` | 8640000 | TTL кэша (сек) |
| `defaultCharset` | `string` | `'utf-8'` | Целевая кодировка |
| `defaultSrcCharset` | `string` | `'windows-1251'` | Исходная кодировка по умолчанию |
| `userAgent` | `string` | `'Mozilla/5.0...'` | User-Agent |
| `cacheEnabled` | `bool` | `true` | Вкл/выкл кэш |

## Приложение C: Сводка FileCache

| Метод | Подпись | Описание |
|-------|---------|----------|
| `__construct` | `(string $basePath, int $defaultTtl)` | Инициализация кэша |
| `get` | `(string $key): ?string` | Получить данные по ключу |
| `set` | `(string $key, string $data, int $ttl): bool` | Сохранить данные |
| `delete` | `(string $key): bool` | Удалить ключ |
| `resolvePath` | `(string $key): string` | Безопасный путь (private) |

---

*Документ создан для версии HttpClient v2. Legacy-файл `httpClient.php` не изменён.*