<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Texts of the library for the website (loads the language file when needed).
 */
final class Lang
{
    public static function text(string $key, string|int ...$values): string
    {
        Factory::getApplication()->getLanguage()->load('lib_mauticconnect', JPATH_SITE);

        return $values ? Text::sprintf($key, ...$values) : Text::_($key);
    }
}
