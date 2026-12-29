<?php
/**
 * UnitCatalog — the single source of truth for unit stats and costs.
 * Reads backend/config/units.json. The server uses it for validation and
 * combat; the client receives it in the `init` response and syncs its
 * display definitions from it.
 */
final class UnitCatalog
{
    private static ?array $units = null;

    public static function all(): array
    {
        if (self::$units === null) {
            $raw = file_get_contents(__DIR__ . '/../config/units.json');
            $data = json_decode($raw ?: '', true);
            if (!is_array($data)) {
                throw new RuntimeException('units.json is missing or invalid');
            }
            self::$units = $data;
        }
        return self::$units;
    }

    public static function get(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
