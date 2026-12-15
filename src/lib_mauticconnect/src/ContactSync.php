<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\Component\Fields\Administrator\Helper\FieldsHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Synchronises Joomla users with Mautic contacts (used by the user plugin and the scheduler task).
 */
final class ContactSync
{
    public const PROFILE_KEY = 'mauticconnect.contact_id';

    private Registry $params;

    private MauticClient $client;

    public function __construct(?Registry $params = null, ?MauticClient $client = null)
    {
        $this->params = $params ?? Config::plugin('user', 'mauticconnect');
        $this->client = $client ?? MauticClient::getInstance();
    }

    /**
     * @param array      $user          Joomla user data (id, name, username, email, block, groups ...)
     * @param array|null $customFields  Custom field values by field name (null = read from database)
     *
     * @return int|null  Mautic contact ID, null when skipped
     */
    public function syncUser(array $user, ?array $customFields = null): ?int
    {
        $userId = (int) ($user['id'] ?? 0);
        $email  = trim((string) ($user['email'] ?? ''));

        if ($userId <= 0 || $email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        if ((int) $this->params->get('only_active', 1) === 1 && (int) ($user['block'] ?? 0) === 1) {
            return null;
        }

        if ($this->isExcluded($user)) {
            return null;
        }

        $customFields ??= $this->loadCustomFields($userId);
        $linkedId       = self::getStoredContactId($userId);
        $hasConsent     = $this->hasConsent($customFields);

        if (!$hasConsent) {
            // Consent withdrawn: take the contact out of the configured segments, keep the contact.
            if ($linkedId) {
                foreach ($this->ids('segments') as $segmentId) {
                    $this->safe(fn () => $this->client->removeFromSegment($segmentId, $linkedId));
                }

                $revokeTag = trim((string) $this->params->get('consent_revoked_tag', ''));

                if ($revokeTag !== '') {
                    $this->safe(fn () => $this->client->addTags($linkedId, [$revokeTag]));
                }
            }

            return null;
        }

        $fields = $this->buildFields($user, $customFields);
        $tags   = $this->csv((string) $this->params->get('tags', ''));

        foreach ($this->groupRules($user) as $rule) {
            if ($rule['member'] && $rule['tag'] !== '') {
                $tags[] = $rule['tag'];
            }
        }

        if ($tags) {
            $fields['tags'] = array_values(array_unique($tags));
        }

        $contact   = $this->client->upsertContact($fields, (bool) $this->params->get('overwrite_blank', 0));
        $contactId = (int) ($contact['id'] ?? 0);

        if ($contactId <= 0) {
            throw new MauticException('Mautic did not return a contact ID for ' . $email);
        }

        $firstLink = $linkedId !== $contactId;

        if ($firstLink) {
            self::storeContactId($userId, $contactId);
            $this->onFirstLink($contactId);
        }

        $this->applyGroupSegments($user, $contactId);

        Log::debug('User ' . $userId . ' synced to Mautic contact ' . $contactId);

        return $contactId;
    }

    /**
     * Builds the Mautic field values for a user.
     */
    public function buildFields(array $user, array $customFields = []): array
    {
        $fields = ['email' => trim((string) $user['email'])];
        $name   = trim((string) ($user['name'] ?? ''));

        if ($name !== '') {
            if ($this->params->get('name_mode', 'split') === 'split') {
                $parts = preg_split('/\s+/u', $name) ?: [$name];

                if (\count($parts) > 1) {
                    $fields['lastname']  = (string) array_pop($parts);
                    $fields['firstname'] = implode(' ', $parts);
                } else {
                    $fields['firstname'] = $name;
                }
            } else {
                $fields['firstname'] = $name;
            }
        }

        foreach ((array) $this->params->get('field_map', []) as $row) {
            $row     = (array) $row;
            $source  = trim((string) ($row['joomla'] ?? ''));
            $target  = trim((string) ($row['mautic'] ?? ''));

            if ($source === '' || $target === '') {
                continue;
            }

            $value = match (true) {
                \array_key_exists($source, $customFields)                                => $customFields[$source],
                \in_array($source, ['username', 'name', 'id', 'registerDate', 'lastvisitDate'], true) => $user[$source] ?? null,
                default                                                                  => null,
            };

            if (\is_array($value)) {
                $value = implode('|', array_map('strval', $value));
            }

            if ($value !== null && $value !== '') {
                $fields[$target] = (string) $value;
            }
        }

        return $fields;
    }

    public function deleteUser(array $user): void
    {
        $userId    = (int) ($user['id'] ?? 0);
        $mode      = (string) $this->params->get('on_delete', 'tag');
        $contactId = self::getStoredContactId($userId);

        if (!$contactId && !empty($user['email'])) {
            $contactId = $this->client->findContactIdByEmail((string) $user['email']);
        }

        self::removeStoredContactId($userId);

        if (!$contactId || $mode === 'none') {
            return;
        }

        switch ($mode) {
            case 'delete':
                $this->client->deleteContact($contactId);
                break;

            case 'dnc':
                $this->client->addDoNotContact($contactId, 'Joomla account deleted');
                // no break – also tag
            case 'tag':
            default:
                $tag = trim((string) $this->params->get('delete_tag', 'joomla-geloescht'));

                if ($tag !== '') {
                    $this->client->addTags($contactId, [$tag]);
                }

                foreach ($this->ids('segments') as $segmentId) {
                    $this->safe(fn () => $this->client->removeFromSegment($segmentId, $contactId));
                }
        }
    }

    /* ------------------------------------------------------------------ */

    private function onFirstLink(int $contactId): void
    {
        foreach ($this->ids('segments') as $segmentId) {
            $this->safe(fn () => $this->client->addToSegment($segmentId, $contactId));
        }

        foreach ($this->ids('campaigns') as $campaignId) {
            $this->safe(fn () => $this->client->addToCampaign($campaignId, $contactId));
        }

        $stage = (int) $this->params->get('stage', 0);

        if ($stage > 0) {
            $this->safe(fn () => $this->client->setStage($contactId, $stage));
        }

        $points = (int) $this->params->get('points', 0);

        if ($points !== 0) {
            $this->safe(fn () => $this->client->changePoints($contactId, $points, 'Joomla registration'));
        }

        $email = (int) $this->params->get('welcome_email', 0);

        if ($email > 0) {
            $this->safe(fn () => $this->client->sendEmailToContact($email, $contactId));
        }
    }

    private function applyGroupSegments(array $user, int $contactId): void
    {
        $removeOthers = (int) $this->params->get('group_remove', 1) === 1;
        $current      = null;

        foreach ($this->groupRules($user) as $rule) {
            if ($rule['segment'] <= 0) {
                continue;
            }

            if ($rule['member']) {
                $this->safe(fn () => $this->client->addToSegment($rule['segment'], $contactId));
            } elseif ($removeOthers) {
                $current ??= $this->client->getContactSegments($contactId);

                if (\in_array($rule['segment'], $current, true)) {
                    $this->safe(fn () => $this->client->removeFromSegment($rule['segment'], $contactId));
                }
            }
        }
    }

    /**
     * @return array<int, array{segment:int, tag:string, member:bool}>
     */
    private function groupRules(array $user): array
    {
        $groups = array_map('intval', array_values((array) ($user['groups'] ?? [])));
        $rules  = [];

        foreach ((array) $this->params->get('group_map', []) as $row) {
            $row   = (array) $row;
            $group = (int) ($row['group'] ?? 0);

            if ($group <= 0) {
                continue;
            }

            $rules[] = [
                'segment' => (int) ($row['segment'] ?? 0),
                'tag'     => trim((string) ($row['tag'] ?? '')),
                'member'  => \in_array($group, $groups, true),
            ];
        }

        return $rules;
    }

    private function isExcluded(array $user): bool
    {
        $excluded = array_map('intval', (array) $this->params->get('exclude_groups', []));

        if (!$excluded) {
            return false;
        }

        $groups = array_map('intval', array_values((array) ($user['groups'] ?? [])));

        return (bool) array_intersect($excluded, $groups);
    }

    private function hasConsent(array $customFields): bool
    {
        $field = trim((string) $this->params->get('consent_field', ''));

        if ($field === '') {
            return true;
        }

        $value = $customFields[$field] ?? null;

        if (\is_array($value)) {
            $value = implode('', $value);
        }

        return !\in_array(strtolower(trim((string) $value)), ['', '0', 'no', 'nein', 'false', 'off'], true);
    }

    /**
     * Custom user field values by field name.
     */
    private function loadCustomFields(int $userId): array
    {
        $values = [];

        try {
            $fields = FieldsHelper::getFields('com_users.user', (object) ['id' => $userId], false);

            foreach ($fields as $field) {
                $values[$field->name] = $field->rawvalue ?? $field->value ?? '';
            }
        } catch (\Throwable $e) {
            Log::warning('Custom fields could not be read: ' . $e->getMessage());
        }

        return $values;
    }

    /**
     * @return int[]
     */
    private function ids(string $param): array
    {
        $value = $this->params->get($param, []);

        if (!\is_array($value)) {
            $value = $value === '' || $value === null ? [] : explode(',', (string) $value);
        }

        return array_values(array_filter(array_map('intval', $value)));
    }

    private function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            Log::error($e->getMessage());
        }
    }

    /* ---------------------------------------------------------------------
     * Link Joomla user <-> Mautic contact (#__user_profiles)
     * ------------------------------------------------------------------- */

    public static function getStoredContactId(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $key   = self::PROFILE_KEY;
        $query = $db->createQuery()
            ->select($db->quoteName('profile_value'))
            ->from($db->quoteName('#__user_profiles'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->where($db->quoteName('profile_key') . ' = :key')
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':key', $key);

        $value = (int) $db->setQuery($query)->loadResult();

        return $value > 0 ? $value : null;
    }

    public static function storeContactId(int $userId, int $contactId): void
    {
        self::removeStoredContactId($userId);

        $db       = Factory::getContainer()->get(DatabaseInterface::class);
        $key      = self::PROFILE_KEY;
        $value    = (string) $contactId;
        $ordering = 0;
        $query    = $db->createQuery()
            ->insert($db->quoteName('#__user_profiles'))
            ->columns($db->quoteName(['user_id', 'profile_key', 'profile_value', 'ordering']))
            ->values(':uid, :key, :value, :ordering')
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':key', $key)
            ->bind(':value', $value)
            ->bind(':ordering', $ordering, ParameterType::INTEGER);

        $db->setQuery($query)->execute();
    }

    public static function removeStoredContactId(int $userId): void
    {
        $db    = Factory::getContainer()->get(DatabaseInterface::class);
        $key   = self::PROFILE_KEY;
        $query = $db->createQuery()
            ->delete($db->quoteName('#__user_profiles'))
            ->where($db->quoteName('user_id') . ' = :uid')
            ->where($db->quoteName('profile_key') . ' = :key')
            ->bind(':uid', $userId, ParameterType::INTEGER)
            ->bind(':key', $key);

        $db->setQuery($query)->execute();
    }
}
