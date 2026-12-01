<?php
namespace TorrentMonitor\Data;

use TorrentMonitor\Storage\Files;

// User settings (config.json).
final class Settings
{
    /** @return array<string,string> all settings with defaults applied */
    public static function all(): array
    {
        $config = Files::config()->read();
        return array_map('strval', $config['settings'] + Files::settingsDefaults());
    }

    public static function get(string $key): ?string
    {
        $all = self::all();
        return isset($all[$key]) ? $all[$key] : NULL;
    }

    public static function on(string $key): bool
    {
        return ! empty(self::get($key));
    }

    public static function set(string $key, $value): void
    {
        self::setMany(array($key => $value));
    }

    public static function setMany(array $values): void
    {
        Files::config()->update(function (&$data) use ($values) {
            $changed = FALSE;
            foreach ($values as $key => $value)
            {
                $value = (string)$value;
                if (isset($data['settings'][$key]) && $data['settings'][$key] === $value)
                    continue;
                $data['settings'][$key] = $value;
                $changed = TRUE;
            }
            return $changed;
        });
    }
}
