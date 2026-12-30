<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\Utilities\IpHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Spam protection for forms that are sent through Joomla: changing sum, minimum time,
 * every question can be used only once, limited number of messages per hour.
 *
 * The question itself is not stored. The token carries only signed values, never the answer.
 */
final class Guard
{
    private const MAX_AGE  = 43200;
    private const MAX_FAIL = 20;

    /**
     * @return array{text: string, token: string}
     */
    public static function question(int $formId, int $minSeconds): array
    {
        $a    = random_int(2, 12);
        $b    = random_int(2, 9);
        $plus = $a <= $b || random_int(0, 1) === 1;

        $answer = $plus ? $a + $b : $a - $b;
        $time   = time();
        $nonce  = bin2hex(random_bytes(12));

        return [
            'text'  => Lang::text($plus ? 'LIB_MAUTICCONNECT_FORM_QUESTION_PLUS' : 'LIB_MAUTICCONNECT_FORM_QUESTION_MINUS', $a, $b),
            'token' => implode('.', [$time, $minSeconds, $nonce, self::sign('q', $formId, $time, $minSeconds, $nonce, $answer)]),
        ];
    }

    /**
     * Checks token, time and answer. Returns '' or the language key of the problem.
     */
    public static function check(int $formId, string $token, string $answer): string
    {
        self::purge();

        if (self::count('sent') >= max(1, (int) Config::system()->get('form_limit', 5)) || self::count('fail') >= self::MAX_FAIL) {
            return 'LIB_MAUTICCONNECT_FORM_ERROR_LIMIT';
        }

        if (!preg_match('/^(\d{10})\.(\d{1,2})\.([a-f0-9]{24})\.([a-f0-9]{64})$/', $token, $m)) {
            return self::fail('LIB_MAUTICCONNECT_FORM_ERROR_EXPIRED');
        }

        [, $time, $min, $nonce, $signature] = $m;
        $answer = trim($answer);

        if (!preg_match('/^\d{1,3}$/', $answer) || !hash_equals(self::sign('q', $formId, (int) $time, (int) $min, $nonce, (int) $answer), $signature)) {
            return self::fail('LIB_MAUTICCONNECT_FORM_ERROR_ANSWER');
        }

        $age = time() - (int) $time;

        if ($age > self::MAX_AGE || $age < 0) {
            return 'LIB_MAUTICCONNECT_FORM_ERROR_EXPIRED';
        }

        if ($age < (int) $min) {
            return self::fail('LIB_MAUTICCONNECT_FORM_ERROR_FAST');
        }

        // Each question only once
        if (!Store::add('guard.used.' . $nonce, '1', self::MAX_AGE)) {
            return self::fail('LIB_MAUTICCONNECT_FORM_ERROR_EXPIRED');
        }

        return '';
    }

    public static function countSent(): void
    {
        self::note('sent');
    }

    public static function countFail(): void
    {
        self::note('fail');
    }

    public static function sign(string|int ...$parts): string
    {
        return hash_hmac('sha256', 'mauticconnect|' . implode('|', $parts), (string) Factory::getApplication()->get('secret'));
    }

    private static function fail(string $key): string
    {
        self::note('fail');

        return $key;
    }

    private static function note(string $kind): void
    {
        Store::add(self::visitor($kind) . bin2hex(random_bytes(6)), '1', 3600);
    }

    private static function count(string $kind): int
    {
        return Store::countPrefix(self::visitor($kind));
    }

    /**
     * The address is never stored, only a signed short value that is deleted after one hour.
     */
    private static function visitor(string $kind): string
    {
        $ip     = (string) IpHelper::getIp();
        $packed = @inet_pton($ip);

        // IPv6 visitors own a whole /64 network
        if ($packed !== false && \strlen($packed) === 16) {
            $ip = bin2hex(substr($packed, 0, 8));
        }

        return 'guard.' . $kind . '.' . substr(self::sign('ip', $ip), 0, 24) . '.';
    }

    private static function purge(): void
    {
        Store::purge('guard.');
    }
}
