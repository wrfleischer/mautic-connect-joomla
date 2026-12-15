<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Log\Log as JLog;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Writes to administrator/logs/mauticconnect.php (errors always, details only with debug logging on).
 */
final class Log
{
    private static bool $registered = false;

    public static function error(string $message): void
    {
        self::write($message, JLog::ERROR);
    }

    public static function warning(string $message): void
    {
        self::write($message, JLog::WARNING);
    }

    public static function debug(string $message): void
    {
        if ((int) Config::system()->get('log_debug', 0) !== 1) {
            return;
        }

        self::write($message, JLog::DEBUG);
    }

    private static function write(string $message, int $priority): void
    {
        if (!self::$registered) {
            JLog::addLogger(
                ['text_file' => 'mauticconnect.php'],
                JLog::ALL,
                ['mauticconnect']
            );
            self::$registered = true;
        }

        // Never log secrets or tokens.
        $message = preg_replace(
            '/("?(access_token|refresh_token|client_secret|password|code)"?\s*[:=]\s*"?)[^"&,\s]+/i',
            '$1***',
            $message
        ) ?? $message;

        try {
            JLog::add($message, $priority, 'mauticconnect');
        } catch (\Throwable) {
            // Logging must never break the site.
        }
    }
}
