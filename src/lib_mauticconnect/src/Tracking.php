<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Collects data during page rendering (from shortcodes, articles, modules)
 * that the system plugin sends with the Mautic page view.
 */
final class Tracking
{
    /** @var string[] */
    private static array $tags = [];

    /** @var array<string, string> */
    private static array $fields = [];

    private static bool $needsTracking = false;

    /**
     * Tags to add (or remove with a leading "-") on the page view.
     */
    public static function addTags(array|string $tags): void
    {
        if (\is_string($tags)) {
            $tags = explode(',', $tags);
        }

        foreach ($tags as $tag) {
            $tag = trim((string) $tag);

            if ($tag !== '') {
                self::$tags[$tag] = $tag;
            }
        }
    }

    public static function getTags(): array
    {
        return array_values(self::$tags);
    }

    /**
     * Extra (publicly updatable) contact fields for the page view, e.g. ['interesse' => 'Lasergravur'].
     */
    public static function setField(string $alias, string $value): void
    {
        self::$fields[$alias] = $value;
    }

    public static function getFields(): array
    {
        return self::$fields;
    }

    /**
     * Marks that the page contains elements that only work with mtc.js (dynamic content, videos).
     */
    public static function require(): void
    {
        self::$needsTracking = true;
    }

    public static function isRequired(): bool
    {
        return self::$needsTracking;
    }
}
