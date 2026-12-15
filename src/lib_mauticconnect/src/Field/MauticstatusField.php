<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use RalfFleischer\Library\MauticConnect\MauticClient;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Connection status with the buttons Connect / Test / Disconnect / Clear cache.
 */
class MauticstatusField extends FormField
{
    protected $type = 'Mauticstatus';

    public static function callbackUrl(): string
    {
        return rtrim(Uri::root(), '/') . '/administrator/index.php?option=com_ajax&plugin=mauticconnect&group=system&format=raw&task=callback';
    }

    protected function getLabel()
    {
        return '';
    }

    protected function getInput()
    {
        $app = Factory::getApplication();
        $app->getLanguage()->load('lib_mauticconnect', JPATH_SITE);

        $client = MauticClient::getInstance();
        $mode   = $client->getMode();
        $token  = $client->getTokenInfo();
        $return = base64_encode('index.php?option=com_plugins&task=plugin.edit&extension_id=' . $app->getInput()->getInt('extension_id'));
        $base   = 'index.php?option=com_ajax&plugin=mauticconnect&group=system&format=raw&'
            . Session::getFormToken() . '=1&return=' . urlencode($return) . '&task=';

        $html = '<div class="card mb-3"><div class="card-body">';

        if (!$client->isConfigured()) {
            $html .= '<div class="alert alert-warning mb-2">' . Text::_('LIB_MAUTICCONNECT_STATUS_NOT_CONFIGURED') . '</div>';
        } elseif ($mode === MauticClient::MODE_BASIC) {
            $html .= '<div class="alert alert-info mb-2">' . Text::_('LIB_MAUTICCONNECT_STATUS_BASIC') . '</div>';
        } elseif ($token['connected'] ?? false) {
            $html .= '<div class="alert alert-success mb-2">' . Text::_('LIB_MAUTICCONNECT_STATUS_CONNECTED');

            if ($mode === MauticClient::MODE_CODE && !empty($token['refresh_expires_at'])) {
                $html .= '<br>' . Text::sprintf(
                    'LIB_MAUTICCONNECT_STATUS_REFRESH_UNTIL',
                    HTMLHelper::_('date', $token['refresh_expires_at'], Text::_('DATE_FORMAT_LC2'))
                );
            }

            $html .= '</div>';
        } elseif ($mode === MauticClient::MODE_CODE) {
            $html .= '<div class="alert alert-warning mb-2">' . Text::_('LIB_MAUTICCONNECT_STATUS_NOT_CONNECTED') . '</div>';
        } else {
            $html .= '<div class="alert alert-info mb-2">' . Text::_('LIB_MAUTICCONNECT_STATUS_CC_READY') . '</div>';
        }

        if ($mode === MauticClient::MODE_CODE) {
            $html .= '<p class="mb-1">' . Text::_('LIB_MAUTICCONNECT_REDIRECT_URI') . '</p>'
                . '<input type="text" class="form-control mb-3" readonly onclick="this.select()" value="'
                . htmlspecialchars(self::callbackUrl(), ENT_QUOTES) . '">';
        }

        $html .= '<p class="small text-muted">' . Text::_('LIB_MAUTICCONNECT_SAVE_FIRST') . '</p><div class="d-flex flex-wrap gap-2">';

        if ($client->isConfigured() && $mode === MauticClient::MODE_CODE) {
            $html .= '<a class="btn btn-primary" href="' . $base . 'authorize">' . Text::_('LIB_MAUTICCONNECT_BTN_CONNECT') . '</a>';
        }

        if ($client->isConfigured()) {
            $html .= '<a class="btn btn-secondary" href="' . $base . 'test">' . Text::_('LIB_MAUTICCONNECT_BTN_TEST') . '</a>';
            $html .= '<a class="btn btn-secondary" href="' . $base . 'clearcache">' . Text::_('LIB_MAUTICCONNECT_BTN_CLEARCACHE') . '</a>';
        }

        if ($token['connected'] ?? false) {
            $html .= '<a class="btn btn-outline-danger" href="' . $base . 'disconnect">' . Text::_('LIB_MAUTICCONNECT_BTN_DISCONNECT') . '</a>';
        }

        $html .= '</div></div></div>';

        return $html;
    }
}
