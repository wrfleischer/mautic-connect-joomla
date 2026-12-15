<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_editors-xtd_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Plugin\EditorsXtd\MauticConnect\Extension;

use Joomla\CMS\Editor\Button\Button;
use Joomla\CMS\Event\Editor\EditorButtonsSetupEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Editor button "Mautic": pick forms, focus items, assets, landing pages, dynamic content.
 */
final class MauticConnect extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return ['onEditorButtonsSetup' => 'onEditorButtonsSetup'];
    }

    public function onEditorButtonsSetup(EditorButtonsSetupEvent $event): void
    {
        if (\in_array($this->_name, $event->getDisabledButtons(), true) || !PluginHelper::isEnabled('system', 'mauticconnect')) {
            return;
        }

        $user = $this->getApplication()->getIdentity();

        if (!$user || $user->guest) {
            return;
        }

        $event->getButtonsRegistry()->add(new Button(
            $this->_name,
            [
                'action'  => 'modal',
                'link'    => 'index.php?option=com_ajax&plugin=mauticconnect&group=system&format=raw&task=picker',
                'text'    => Text::_('PLG_EDITORS-XTD_MAUTICCONNECT_BUTTON'),
                'icon'    => 'envelope',
                'iconSVG' => '<svg viewBox="0 0 24 24" width="24" height="24"><path fill="currentColor" d="M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm1 2.3V17h16V7.3l-8 5.4-8-5.4zM5.6 7l6.4 4.3L18.4 7H5.6z"/></svg>',
                'name'    => $this->_type . '_' . $this->_name,
            ],
            [
                'popupType'  => 'iframe',
                'textHeader' => Text::_('PLG_EDITORS-XTD_MAUTICCONNECT_BUTTON'),
                'iconHeader' => 'icon-envelope',
            ]
        ));
    }
}
