<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_task_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Plugin\Task\MauticConnect\Extension;

use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Component\Scheduler\Administrator\Event\ExecuteTaskEvent;
use Joomla\Component\Scheduler\Administrator\Task\Status as TaskStatus;
use Joomla\Component\Scheduler\Administrator\Traits\TaskPluginTrait;
use Joomla\Database\DatabaseAwareTrait;
use Joomla\Database\ParameterType;
use Joomla\Event\SubscriberInterface;
use RalfFleischer\Library\MauticConnect\Config;
use RalfFleischer\Library\MauticConnect\ContactSync;
use RalfFleischer\Library\MauticConnect\MauticClient;
use RalfFleischer\Library\MauticConnect\Store;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Scheduler tasks: bulk user sync and keeping the OAuth2 connection alive.
 */
final class MauticConnect extends CMSPlugin implements SubscriberInterface
{
    use DatabaseAwareTrait;
    use TaskPluginTrait;

    protected const TASKS_MAP = [
        'mauticconnect.usersync' => [
            'langConstPrefix' => 'PLG_TASK_MAUTICCONNECT_USERSYNC',
            'form'            => 'usersync',
            'method'          => 'userSync',
        ],
        'mauticconnect.keepalive' => [
            'langConstPrefix' => 'PLG_TASK_MAUTICCONNECT_KEEPALIVE',
            'method'          => 'keepAlive',
        ],
    ];

    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onTaskOptionsList'    => 'advertiseRoutines',
            'onExecuteTask'        => 'standardRoutineHandler',
            'onContentPrepareForm' => 'enhanceTaskItemForm',
        ];
    }

    protected function userSync(ExecuteTaskEvent $event): int
    {
        $client = MauticClient::getInstance();

        if (!$client->isConfigured()) {
            $this->logTask('Mautic Connect is not configured.', 'warning');

            return TaskStatus::KNOCKOUT;
        }

        $params    = $event->getArgument('params');
        $batch     = max(1, min(500, (int) ($params->batch_size ?? 50)));
        $unlinked  = (int) ($params->only_unlinked ?? 1) === 1;
        $offsetKey = 'task.usersync.offset';
        $lastId    = (int) (Store::get($offsetKey) ?? 0);

        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName(['u.id', 'u.name', 'u.username', 'u.email', 'u.block', 'u.registerDate', 'u.lastvisitDate']))
            ->from($db->quoteName('#__users', 'u'))
            ->where($db->quoteName('u.id') . ' > :lastid')
            ->order($db->quoteName('u.id') . ' ASC')
            ->bind(':lastid', $lastId, ParameterType::INTEGER);

        if ($unlinked) {
            $key = ContactSync::PROFILE_KEY;
            $sub = $db->createQuery()
                ->select($db->quoteName('p.user_id'))
                ->from($db->quoteName('#__user_profiles', 'p'))
                ->where($db->quoteName('p.profile_key') . ' = :pkey');
            $query->where($db->quoteName('u.id') . ' NOT IN (' . $sub . ')')
                ->bind(':pkey', $key);
        }

        $users = $db->setQuery($query, 0, $batch)->loadAssocList();
        $sync  = new ContactSync(Config::plugin('user', 'mauticconnect'), $client);
        $ok    = 0;
        $fail  = 0;

        foreach ($users as $user) {
            $user['groups'] = $this->getGroups((int) $user['id']);

            try {
                $sync->syncUser($user) !== null ? $ok++ : null;
            } catch (\Throwable $e) {
                $fail++;
                $this->logTask('User ' . $user['id'] . ': ' . $e->getMessage(), 'warning');
            }

            $lastId = (int) $user['id'];
        }

        if (\count($users) < $batch) {
            Store::delete($offsetKey);
            $this->logTask(\sprintf('User sync finished: %d synced, %d failed. Next run starts from the beginning.', $ok, $fail));
        } else {
            Store::set($offsetKey, (string) $lastId);
            $this->logTask(\sprintf('User sync batch: %d synced, %d failed, continuing after user ID %d.', $ok, $fail, $lastId));
        }

        return $fail > 0 && $ok === 0 ? TaskStatus::INVALID_EXIT : TaskStatus::OK;
    }

    protected function keepAlive(ExecuteTaskEvent $event): int
    {
        $client = MauticClient::getInstance();

        if (!$client->isConfigured()) {
            return TaskStatus::KNOCKOUT;
        }

        try {
            $client->refreshToken();
            $result = $client->test();
            $this->logTask('Mautic connection OK, ' . $result['contacts'] . ' contacts.');
        } catch (\Throwable $e) {
            $this->logTask('Mautic connection failed: ' . $e->getMessage(), 'error');

            return TaskStatus::INVALID_EXIT;
        }

        // Remove expired cache entries.
        $db    = $this->getDatabase();
        $now   = time();
        $query = $db->createQuery()
            ->delete($db->quoteName(Store::TABLE))
            ->where($db->quoteName('expires') . ' > 0')
            ->where($db->quoteName('expires') . ' < :now')
            ->bind(':now', $now, ParameterType::INTEGER);
        $db->setQuery($query)->execute();

        return TaskStatus::OK;
    }

    private function getGroups(int $userId): array
    {
        $db    = $this->getDatabase();
        $query = $db->createQuery()
            ->select($db->quoteName('group_id'))
            ->from($db->quoteName('#__user_usergroup_map'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->bind(':uid', $userId, ParameterType::INTEGER);

        return array_map('intval', $db->setQuery($query)->loadColumn());
    }
}
