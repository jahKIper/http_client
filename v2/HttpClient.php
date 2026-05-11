<?php
declare(strict_types=1);

namespace HttpClient;

final class HttpClient
{
    private readonly HttpClientConfig $config;
    private readonly ?CacheInterface $cache;
    private readonly ?object $events;

    private readonly int $maxThreads;
    private readonly int $retries;
    private readonly int $failWait;
    private readonly int $cacheExpire;
    private readonly string $defaultCharset;
    private readonly string $defaultSrcCharset;
    private readonly string $userAgent;
    private readonly bool $cacheEnabled;
    private readonly bool $autoConv;
    private readonly bool $ignoreBadCodes;
    private readonly int $reqPause;

    private ?\CurlHandle $curl;
    private array $options;
    private ?string $lastCache;
    private ?string $lastCtype;
    private ?int $lastHttpStatus;
    private ?\DateTimeImmutable $lastReqTime = null;
    private ?string $cookieFile;

    public function __construct(
        HttpClientConfig $config,
        ?CacheInterface $cache = null,
        ?object $events = null,
    ) {
        $this->config = $config;
        $this->cache = $cache;
        $this->events = $events;
        $this->maxThreads = $config->maxThreads;
        $this->retries = $config->retries;
        $this->failWait = $config->failWait;
        $this->cacheExpire = $config->cacheExpire;
        $this->defaultCharset = $config->defaultCharset;
        $this->defaultSrcCharset = $config->defaultSrcCharset;
        $this->userAgent = $config->userAgent;
        $this->cacheEnabled = $config->cacheEnabled;
        $this->autoConv = true;
        $this->ignoreBadCodes = false;
        $this->reqPause = 0;
        $this->curl = curl_init();
        $this->setCurlDefaults();
    }

    public function getUrlText(
        string $url,
        ?array $postData = null,
        bool $useCache = true,
    ): string|null {
        return $this->loadPage($url, $postData, $useCache, true);
    }

    public function getMultiUrlText(
        array $masUrls,
        $handler = false,
        $handlerOptions = null,
        ?array $postData = null,
        bool $useCache = true,
    ): array|bool {
        return $this->loadPages($masUrls, $postData, $useCache, $handler, $handlerOptions, true);
    }

    public function getUrlBinary(
        string $url,
        ?array $postData = null,
        bool $useCache = true,
    ): string|null {
        return $this->loadPage($url, $postData, $useCache, false);
    }

    public function getMultiUrlBinary(
        array $masUrls,
        $handler = false,
        $handlerOptions = null,
        ?array $postData = null,
        bool $useCache = true,
    ): array|bool {
        return $this->loadPages($masUrls, $postData, $useCache, $handler, $handlerOptions, false);
    }

    private function loadPage(
        string $url,
        ?array $postData = null,
        bool $useCache = true,
        bool $bText = false,
    ): string|null {
        // 1. Проверка кэша
        if ($this->cacheEnabled && $useCache && $this->cache !== null) {
            $key = $this->generateCacheKey($url, $postData);
            $cached = $this->cache->get($key);
            if ($cached !== null) {
                $data = json_decode($cached, true);
                if ($data !== null && isset($data['data'])) {
                    $this->lastCtype = $data['contentType'] ?? '';
                    $this->lastCache = $key;
                    return $data['data'];
                }
            }
        }

        // 2. Пауза между запросами
        $this->waitPause();

        // 3. Загрузка с retry
        $retData = null;
        for ($try = 0; $try < $this->retries; $try++) {
            curl_reset($this->curl);
            $this->setCurlDefaults();
            curl_setopt($this->curl, CURLOPT_URL, $url);

            if ($postData !== null) {
                curl_setopt($this->curl, CURLOPT_POST, 1);
                curl_setopt($this->curl, CURLOPT_POSTFIELDS, $postData);
            }

            ob_start();
            curl_exec($this->curl);
            $retData = ob_get_clean();

            $curl_errno = curl_errno($this->curl);
            if ($curl_errno !== 0) {
                if ($this->failWait > 0) {
                    sleep($this->failWait);
                }
                continue;
            }
            break;
        }

        // 4. Проверка HTTP-кода
        $responseCode = curl_getinfo($this->curl, CURLINFO_HTTP_CODE);
        $this->lastHttpStatus = $responseCode;

        if ($responseCode !== 200 && !$this->ignoreBadCodes) {
            $this->log("HTTP code '{$responseCode}' != 200 at url: '{$url}'!");
            return null;
        }

        $ctype = curl_getinfo($this->curl, CURLINFO_CONTENT_TYPE);
        $ctype = strtolower(trim($ctype));
        $this->lastCtype = $ctype;

        if ($retData === false || $retData === null) {
            throw new ParserException("Can't get response for url: '{$url}'!");
        }

        // 5. Конвертация кодировки
        if ($bText) {
            $retData = $this->convertEncoding($retData, $ctype);
        }

        // 6. Сохранение в кэш
        if ($this->cacheEnabled && $useCache && $this->cache !== null && ($responseCode === 200 || $this->ignoreBadCodes)) {
            $key = $this->generateCacheKey($url, $postData);
            $cacheData = json_encode([
                'data' => $retData,
                'contentType' => $ctype,
            ], JSON_THROW_ON_ERROR);
            $this->cache->set($key, $cacheData, $this->cacheExpire);
            $this->lastCache = $key;
        }

        $this->lastReqTime = new \DateTimeImmutable();
        return $retData;
    }

    private function loadPages(
        array $urls,
        ?array $postData = null,
        bool $useCache = true,
        $handler = false,
        $handlerOptions = null,
        bool $bText = false,
    ): array|bool {
        $results = [];
        $mh = curl_multi_init();
        if ($mh === false) {
            return false;
        }

        $chs = [];
        foreach ($urls as $ind => $url) {
            // Проверка кэша
            if ($this->cacheEnabled && $useCache && $this->cache !== null) {
                $key = $this->generateCacheKey($url, $postData);
                $cached = $this->cache->get($key);
                if ($cached !== null) {
                    $data = json_decode($cached, true);
                    if ($data !== null && isset($data['data'])) {
                        if ($handler !== false && $handler !== 'false') {
                            call_user_func($handler, $handlerOptions, $url, $data['data']);
                        } else {
                            $results[$url] = $data['data'];
                        }
                        continue;
                    }
                }
            }

            $ch = curl_init();
            $chs[] = $ch;

            if (isset($this->options['timeout'])) {
                curl_setopt($ch, CURLOPT_TIMEOUT, $this->options['timeout']);
            }

            if (isset($this->options['curloptions'])) {
                foreach ($this->options['curloptions'] as $key => $value) {
                    curl_setopt($ch, $key, $value);
                }
            }

            if (isset($this->options['useragent'])) {
                $this->userAgent = $this->options['useragent'];
                curl_setopt($ch, CURLOPT_USERAGENT, $this->userAgent);
            }

            curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
            curl_setopt($ch, CURLOPT_MAXREDIRS, 7);
            curl_setopt($ch, CURLOPT_URL, $url);

            if ($postData !== null) {
                curl_setopt($ch, CURLOPT_POST, 1);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
            }

            curl_multi_add_handle($mh, $ch);
        }

        $this->waitPause();

        $prevRunning = $running = null;
        do {
            $content = null;
            $status = curl_multi_exec($mh, $running);
            if ($status === CURLM_OK) {
                curl_multi_select($mh, 1.0);
            }

            if ($running !== $prevRunning) {
                $info = curl_multi_info_read($mh);
                if (is_array($info) && ($ch = $info['handle'])) {
                    $url = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
                    $this->log("Multi Downloading '{$url}'...");
                    $content = curl_multi_getcontent($ch);
                    $curl_errno = curl_errno($ch);

                    if ($curl_errno !== 0) {
                        $this->log("Multi CURL error '{$curl_errno}' at url: '{$url}'!");
                    }

                    $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $this->lastHttpStatus = $responseCode;

                    if ($responseCode !== 200) {
                        $this->log("Multi HTTP code '{$responseCode}' != 200 at url: '{$url}'!");
                        if (!$this->ignoreBadCodes) {
                            if ($handler !== false && $handler !== 'false') {
                                call_user_func($handler, $handlerOptions, $url, null);
                            } else {
                                $results[$url] = null;
                            }
                        }
                    }

                    $ctype = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
                    $ctype = strtolower(trim($ctype));
                    $this->lastCtype = $ctype;

                    if ($responseCode !== 301) {
                        if ($content === false || $content === null) {
                            throw new ParserException("Multi Can't get response for url: '{$url}'!");
                        }
                    }

                    if ($bText) {
                        $content = $this->convertEncoding($content, $ctype);
                    }

                    if ($this->cacheEnabled && $useCache && $this->cache !== null && ($responseCode === 200 || $this->ignoreBadCodes)) {
                        $key = $this->generateCacheKey($url, $postData);
                        $cacheData = json_encode([
                            'data' => $content,
                            'contentType' => $ctype,
                        ], JSON_THROW_ON_ERROR);
                        $this->cache->set($key, $cacheData, $this->cacheExpire);
                    }

                    $this->lastReqTime = new \DateTimeImmutable();

                    if ($handler !== false && $handler !== 'false') {
                        call_user_func($handler, $handlerOptions, $url, $content);
                    } else {
                        $results[$url] = $content;
                    }
                }
                $prevRunning = $running;
            }
        } while ($running > 0);

        foreach ($chs as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);

        if ($handler === 'false') {
            return [];
        }
        return ($handler !== false) ? true : $results;
    }

    private function generateCacheKey(string $url, ?array $postData): string
    {
        return hash('xxh3', json_encode([$url, $postData], JSON_THROW_ON_ERROR));
    }

    private function convertEncoding(string $data, string $ctype): string
    {
        if (!$this->autoConv) {
            return $data;
        }

        $srcCharset = null;

        if (preg_match('/charset=([^;]+)$/', $ctype, $regs)) {
            $srcCharset = strtolower($regs[1]);
        }

        $pregMetaCharset = '#(<meta\s+(http-equiv=["\']?Content-Type["\']?\s+)?content=["\']?[^>]*?charset=)([^"\'\s;]+)#i';
        if ($srcCharset === null && preg_match($pregMetaCharset, $data, $regs)) {
            $srcCharset = strtolower($regs[3]);
        }

        if (preg_match('/-1251/', $srcCharset ?? '')) {
            $srcCharset = 'windows-1251';
        }

        $srcCharset = $srcCharset ?? $this->defaultSrcCharset;

        $data = preg_replace($pregMetaCharset, '$1' . $this->defaultCharset, $data);
        $data = mb_convert_encoding($data, $this->defaultCharset, $srcCharset);
        return $data;
    }

    private function waitPause(): void
    {
        if ($this->lastReqTime === null || $this->reqPause === 0) {
            return;
        }

        $curTime = microtime(true);
        if ($curTime - $this->lastReqTime->getTimestamp() < $this->reqPause) {
            $waitSeconds = $this->reqPause - ($curTime - $this->lastReqTime->getTimestamp());
            $this->log("Waiting: {$waitSeconds} seconds");
            usleep(floor(1000000 * $waitSeconds));
        }
    }

    private function log(string $message): void
    {
        if ($this->events !== null) {
            $this->events->addAutoParser(PARSER_EVENT_REPORT, $message);
        } else {
            printf("[%s] %s\n", date('H:i:s'), $message);
        }
    }

    private function setCurlDefaults(): void
    {
        curl_setopt($this->curl, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($this->curl, CURLOPT_USERAGENT, $this->userAgent);
        curl_setopt($this->curl, CURLOPT_FRESH_CONNECT, true);
        curl_setopt($this->curl, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($this->curl, CURLOPT_MAXREDIRS, 3);
    }
}
