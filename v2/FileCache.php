<?php
declare(strict_types=1);

namespace HttpClient;

final class FileCache implements CacheInterface
{
    /**
     * Формат файла: "<ttl>\n<json_data>"
     * TTL хранится в начале файла для корректной проверки без stat().
     */
    private const FORMAT_VERSION = 1;

    public function __construct(
        private readonly string $basePath,
        private readonly int $defaultTtl,
    ) {}

    public function get(string $key): ?string
    {
        $path = $this->resolvePath($key);
        if (!is_file($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if ($content === false) {
            return null;
        }

        // Парсим формат: "<ttl>\n<json_data>"
        $parts = explode("\n", $content, 2);
        if (count($parts) !== 2) {
            // Старый формат или повреждённый файл — удаляем
            $this->delete($key);
            return null;
        }

        [$ttlStr, $data] = $parts;
        $ttl = (int) $ttlStr;

        // Проверяем TTL
        if ($this->defaultTtl > 0 && (time() - $ttl) > $this->defaultTtl) {
            $this->delete($key);
            return null;
        }

        return $data;
    }

    public function set(string $key, string $data, int $ttl): bool
    {
        $path = $this->resolvePath($key);
        $dir = dirname($path);

        if (!is_dir($dir)) {
            if (!mkdir($dir, 0o755, true)) {
                return false;
            }
        }

        // Формат: "<created_timestamp>\n<json_data>"
        // Сохраняем timestamp создания для проверки TTL при чтении
        $content = time() . "\n" . $data;

        // Атомарная запись через временный файл
        $tmpFile = $path . '.tmp.' . bin2hex(random_bytes(8));
        $result = file_put_contents($tmpFile, $content, LOCK_EX);

        if ($result === false) {
            @unlink($tmpFile);
            return false;
        }

        return rename($tmpFile, $path);
    }

    public function delete(string $key): bool
    {
        $path = $this->resolvePath($key);
        return @unlink($path);
    }

    private function resolvePath(string $key): string
    {
        // Безопасная генерация пути (исключаем ../)
        $safeKey = str_replace(['/', '\\', '..'], '', $key);
        return $this->basePath . '/' . $safeKey;
    }
}
