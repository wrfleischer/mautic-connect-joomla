<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Reads the settings of the Mautic Connect plugins directly from the database,
 * independent of access levels, so every part of the package sees the same values.
 */
final class Config
{
    /** @var array<string, array{params: Registry, enabled: bool}> */
    private static array $cache = [];

    public static function plugin(string $group = 'system', string $element = 'mauticconnect'): Registry
    {
        return self::load($group, $element)['params'];
    }

    public static function isEnabled(string $group = 'system', string $element = 'mauticconnect'): bool
    {
        return self::load($group, $element)['enabled'];
    }

    public static function system(): Registry
    {
        return self::plugin('system', 'mauticconnect');
    }

    /**
     * Base URL of the Mautic installation without trailing slash, e.g. https://mautic.example.com
     */
    public static function baseUrl(): string
    {
        $url = trim((string) self::system()->get('base_url', ''));

        // Users often paste the API URL – strip it.
        $url = preg_replace('#/(api|index\.php)(/.*)?$#i', '', $url) ?? $url;

        return rtrim($url, '/');
    }

    /**
     * Name under which this website appears in Mautic. One Mautic can serve several websites.
     */
    public static function siteName(): string
    {
        $name = trim((string) self::system()->get('site_name', ''));

        if ($name === '') {
            try {
                $name = (string) Factory::getApplication()->get('sitename', '');
            } catch (\Throwable) {
                // No application (e.g. during installation)
            }
        }

        // Commas separate tags, a leading minus would remove the tag
        return mb_substr(ltrim((string) preg_replace('/[\s,|]+/u', ' ', $name), '- '), 0, 60);
    }

    /**
     * Tag that every contact gets, so it stays visible which website it came from. Empty if switched off.
     */
    public static function siteTag(): string
    {
        $name = self::siteName();

        return $name !== '' && (int) self::system()->get('site_tag', 1) === 1 ? 'Webseite: ' . $name : '';
    }

    public static function reset(): void
    {
        self::$cache = [];
    }

    /**
     * @return array{params: Registry, enabled: bool}
     */
    private static function load(string $group, string $element): array
    {
        $key = $group . '.' . $element;

        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }

        $result = ['params' => new Registry(), 'enabled' => false];

        try {
            /** @var DatabaseInterface $db */
            $db    = Factory::getContainer()->get(DatabaseInterface::class);
            $query = $db->createQuery()
                ->select($db->quoteName(['params', 'enabled']))
                ->from($db->quoteName('#__extensions'))
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('folder') . ' = :folder')
                ->where($db->quoteName('element') . ' = :element')
                ->bind(':folder', $group)
                ->bind(':element', $element);

            $row = $db->setQuery($query)->loadObject();

            if ($row) {
                $result = [
                    'params'  => new Registry($row->params ?: '{}'),
                    'enabled' => (int) $row->enabled === 1,
                ];
            }
        } catch (\Throwable) {
            // Database not ready (e.g. during installation) – return empty settings.
        }

        return self::$cache[$key] = $result;
    }
}
