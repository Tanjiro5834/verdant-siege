<?php
/**
 * Config — tiny .env reader (no Composer dependency).
 *
 * Lookup order for each key:
 *   1. backend/.env                        (local dev)
 *   2. <above web root>/verdant-siege.env  (recommended on Hostinger)
 *   3. real environment variables
 *   4. the default passed by the caller
 */
final class Config
{
    private static ?array $values = null;

    public static function get(string $key, ?string $default = null): ?string
    {
        if (self::$values === null) {
            self::load();
        }
        if (isset(self::$values[$key]) && self::$values[$key] !== '') {
            return self::$values[$key];
        }
        $env = getenv($key);
        return ($env !== false && $env !== '') ? $env : $default;
    }

    private static function load(): void
    {
        self::$values = [];
        $candidates = [
            __DIR__ . '/../.env',
            dirname(__DIR__, 3) . '/verdant-siege.env',
        ];
        foreach ($candidates as $file) {
            if (!is_readable($file)) continue;
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k);
                if (!isset(self::$values[$k])) {          // first file wins
                    self::$values[$k] = trim(trim($v), "\"'");
                }
            }
        }
    }
}
