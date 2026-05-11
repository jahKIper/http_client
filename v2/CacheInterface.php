<?php
declare(strict_types=1);

namespace HttpClient;

interface CacheInterface
{
    public function get(string $key): ?string;
    public function set(string $key, string $data, int $ttl): bool;
    public function delete(string $key): bool;
}
