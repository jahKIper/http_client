<?php
declare(strict_types=1);

namespace HttpClient;

final class HttpClientConfig
{
    public function __construct(
        public readonly string $cachePath,
        public readonly int $maxThreads = 5,
        public readonly int $retries = 3,
        public readonly int $failWait = 2,
        public readonly int $cacheExpire = 8640000,
        public readonly string $defaultCharset = 'utf-8',
        public readonly string $defaultSrcCharset = 'windows-1251',
        public readonly string $userAgent = 'Mozilla/5.0 (Windows NT 1.0; Win64; x64) AppleWebKit/537.36',
        public readonly bool $cacheEnabled = true,
    ) {}
}
