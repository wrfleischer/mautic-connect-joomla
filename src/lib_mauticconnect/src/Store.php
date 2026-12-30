<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Small key/value store (table #__mauticconnect_store) for OAuth tokens and API caches.
 * Tokens are kept outside the plugin parameters so saving the plugin form never wipes them.
 */
final class Store
{
    public const TABLE = '#__mauticconnect_store';

    public static function get(string $key): ?string
    {
        try {
            $db    = self::db();
            $now   = time();
            $query = $db->createQuery()
                ->select($db->quoteName('store_value'))
                ->from($db->quoteName(self::TABLE))
                ->where($db->quoteName('store_key') . ' = :key')
                ->where('(' . $db->quoteName('expires') . ' = 0 OR ' . $db->quoteName('expires') . ' > :now)')
                ->bind(':key', $key)
                ->bind(':now', $now, ParameterType::INTEGER);

            $value = $db->setQuery($query)->loadResult();

            return $value === null ? null : (string) $value;
        } catch (\Throwable $e) {
            Log::error('Store read failed: ' . $e->getMessage());

            return null;
        }
    }

    public static function set(string $key, string $value, int $ttl = 0): void
    {
        $db      = self::db();
        $expires = $ttl > 0 ? time() + $ttl : 0;
        $now     = Factory::getDate()->toSql();

        self::delete($key);

        $query = $db->createQuery()
            ->insert($db->quoteName(self::TABLE))
            ->columns($db->quoteName(['store_key', 'store_value', 'expires', 'modified']))
            ->values(':key, :value, :expires, :modified')
            ->bind(':key', $key)
            ->bind(':value', $value)
            ->bind(':expires', $expires, ParameterType::INTEGER)
            ->bind(':modified', $now);

        $db->setQuery($query)->execute();
    }

    public static function delete(string $key): void
    {
        $db    = self::db();
        $query = $db->createQuery()
            ->delete($db->quoteName(self::TABLE))
            ->where($db->quoteName('store_key') . ' = :key')
            ->bind(':key', $key);

        $db->setQuery($query)->execute();
    }

    public static function deletePrefix(string $prefix): void
    {
        $db    = self::db();
        $like  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
        $query = $db->createQuery()
            ->delete($db->quoteName(self::TABLE))
            ->where($db->quoteName('store_key') . ' LIKE :prefix')
            ->bind(':prefix', $like);

        $db->setQuery($query)->execute();
    }

    /**
     * Adds an entry only if the key is new. Returns false if it already exists.
     */
    public static function add(string $key, string $value, int $ttl): bool
    {
        try {
            $db      = self::db();
            $expires = time() + $ttl;
            $now     = Factory::getDate()->toSql();
            $query   = $db->createQuery()
                ->insert($db->quoteName(self::TABLE))
                ->columns($db->quoteName(['store_key', 'store_value', 'expires', 'modified']))
                ->values(':key, :value, :expires, :modified')
                ->bind(':key', $key)
                ->bind(':value', $value)
                ->bind(':expires', $expires, ParameterType::INTEGER)
                ->bind(':modified', $now);

            return (bool) $db->setQuery($query)->execute();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Number of entries that are still valid.
     */
    public static function countPrefix(string $prefix): int
    {
        $db    = self::db();
        $like  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
        $now   = time();
        $query = $db->createQuery()
            ->select('COUNT(*)')
            ->from($db->quoteName(self::TABLE))
            ->where($db->quoteName('store_key') . ' LIKE :prefix')
            ->where($db->quoteName('expires') . ' > :now')
            ->bind(':prefix', $like)
            ->bind(':now', $now, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult();
    }

    /**
     * Deletes expired entries with this prefix.
     */
    public static function purge(string $prefix): void
    {
        $db    = self::db();
        $like  = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
        $now   = time();
        $query = $db->createQuery()
            ->delete($db->quoteName(self::TABLE))
            ->where($db->quoteName('store_key') . ' LIKE :prefix')
            ->where($db->quoteName('expires') . ' > 0')
            ->where($db->quoteName('expires') . ' <= :now')
            ->bind(':prefix', $like)
            ->bind(':now', $now, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    public static function getJson(string $key): ?array
    {
        $raw = self::get($key);

        if ($raw === null) {
            return null;
        }

        $data = json_decode($raw, true);

        return \is_array($data) ? $data : null;
    }

    public static function setJson(string $key, array $data, int $ttl = 0): void
    {
        self::set($key, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $ttl);
    }

    /**
     * Returns a cached value or computes and stores it.
     */
    public static function remember(string $key, int $ttl, callable $callback): array
    {
        $key = 'cache.' . $key;

        if ($ttl > 0) {
            $cached = self::getJson($key);

            if ($cached !== null) {
                return $cached;
            }
        }

        $data = $callback();

        if ($ttl > 0) {
            try {
                self::setJson($key, $data, $ttl);
            } catch (\Throwable $e) {
                Log::error('Cache write failed: ' . $e->getMessage());
            }
        }

        return $data;
    }

    public static function clearCache(): void
    {
        self::deletePrefix('cache.');
    }

    private static function db(): DatabaseInterface
    {
        return Factory::getContainer()->get(DatabaseInterface::class);
    }
}
