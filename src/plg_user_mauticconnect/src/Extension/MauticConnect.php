<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_user_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Plugin\User\MauticConnect\Extension;

use Joomla\CMS\Event\User\AfterDeleteEvent;
use Joomla\CMS\Event\User\AfterSaveEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;
use RalfFleischer\Library\MauticConnect\ContactSync;
use RalfFleischer\Library\MauticConnect\Log;
use RalfFleischer\Library\MauticConnect\MauticClient;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Keeps Joomla users and Mautic contacts in sync.
 */
final class MauticConnect extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onUserAfterSave'   => 'onUserAfterSave',
            'onUserAfterDelete' => 'onUserAfterDelete',
        ];
    }

    public function onUserAfterSave(AfterSaveEvent $event): void
    {
        if (!$event->getSavingResult()) {
            return;
        }

        $isNew = $event->getIsNew();
        $user  = $event->getUser();
        $app   = $this->getApplication();

        if ($isNew && (int) $this->params->get('sync_new', 1) !== 1) {
            return;
        }

        if (!$isNew && (int) $this->params->get('sync_update', 1) !== 1) {
            return;
        }

        if ($app->isClient('administrator') && (int) $this->params->get('sync_backend', 1) !== 1) {
            return;
        }

        if (!MauticClient::getInstance()->isConfigured()) {
            return;
        }

        // Values of custom user fields as posted in the form (the fields plugin may save them after us).
        $custom = null;

        if (isset($user['com_fields']) && \is_array($user['com_fields'])) {
            $custom = $user['com_fields'];
        }

        try {
            (new ContactSync($this->params))->syncUser($user, $custom);
        } catch (\Throwable $e) {
            Log::error('User sync failed for user ' . ($user['id'] ?? '?') . ': ' . $e->getMessage());

            if ($app->isClient('administrator')) {
                $app->enqueueMessage(Text::sprintf('PLG_USER_MAUTICCONNECT_SYNC_ERROR', $e->getMessage()), 'warning');
            }
        }
    }

    public function onUserAfterDelete(AfterDeleteEvent $event): void
    {
        if (!$event->getDeletingResult() || $this->params->get('on_delete', 'tag') === 'none') {
            return;
        }

        if (!MauticClient::getInstance()->isConfigured()) {
            return;
        }

        try {
            (new ContactSync($this->params))->deleteUser($event->getUser());
        } catch (\Throwable $e) {
            Log::error('User delete sync failed: ' . $e->getMessage());
        }
    }
}
