<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect\Field;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use RalfFleischer\Library\MauticConnect\MauticClient;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Dropdown filled live from Mautic.
 *
 * <field name="form_id" type="Mauticlist" entity="forms" addfieldprefix="RalfFleischer\Library\MauticConnect\Field" />
 * entity: forms, segments, campaigns, assets, focus, dynamiccontents, tags, emails, stages, pages, fields, users
 */
class MauticlistField extends ListField
{
    protected $type = 'Mauticlist';

    protected function getOptions()
    {
        $options = parent::getOptions();
        $entity  = (string) ($this->element['entity'] ?? 'forms');
        $showId  = (string) ($this->element['showid'] ?? 'true') !== 'false';

        Factory::getApplication()->getLanguage()->load('lib_mauticconnect', JPATH_SITE);

        $client = MauticClient::getInstance();

        if (!$client->isConfigured()) {
            $options[] = HTMLHelper::_('select.option', '', Text::_('LIB_MAUTICCONNECT_NOT_CONFIGURED'), 'value', 'text', true);

            return $options;
        }

        try {
            foreach ($client->listEntities($entity) as $id => $label) {
                $text      = $showId && $entity !== 'tags' && $entity !== 'fields' ? $label . ' (ID ' . $id . ')' : $label;
                $text      = $entity === 'fields' ? $label . ' [' . $id . ']' : $text;
                $options[] = HTMLHelper::_('select.option', (string) $id, $text);
            }
        } catch (\Throwable $e) {
            $options[] = HTMLHelper::_(
                'select.option',
                '',
                Text::sprintf('LIB_MAUTICCONNECT_LOAD_ERROR', $e->getMessage()),
                'value',
                'text',
                true
            );

            // Keep already saved values selectable so nothing gets lost while Mautic is unreachable.
            foreach ((array) $this->value as $value) {
                if ($value !== '' && $value !== null) {
                    $options[] = HTMLHelper::_('select.option', (string) $value, 'ID ' . $value);
                }
            }
        }

        return $options;
    }
}
