<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Installer\InstallerAdapter;
use Joomla\CMS\Installer\InstallerScriptInterface;
use Joomla\Database\DatabaseInterface;

return new class () implements InstallerScriptInterface {
    private string $minimumJoomla = '5.2.0';

    private string $minimumPhp = '8.1.0';

    public function install(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function update(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function uninstall(InstallerAdapter $adapter): bool
    {
        return true;
    }

    public function preflight(string $type, InstallerAdapter $adapter): bool
    {
        if (version_compare(PHP_VERSION, $this->minimumPhp, '<')) {
            Factory::getApplication()->enqueueMessage('Mautic Connect needs PHP ' . $this->minimumPhp . ' or newer.', 'error');

            return false;
        }

        if (version_compare(JVERSION, $this->minimumJoomla, '<')) {
            Factory::getApplication()->enqueueMessage('Mautic Connect needs Joomla ' . $this->minimumJoomla . ' or newer.', 'error');

            return false;
        }

        return true;
    }

    public function postflight(string $type, InstallerAdapter $adapter): bool
    {
        if ($type !== 'install') {
            return true;
        }

        // Enable the plugins that do nothing until configured. The user plugin stays off
        // so no data goes to Mautic before the settings are checked.
        $db = Factory::getContainer()->get(DatabaseInterface::class);

        foreach (['system', 'content', 'editors-xtd', 'task'] as $group) {
            $query = $db->createQuery()
                ->update($db->quoteName('#__extensions'))
                ->set($db->quoteName('enabled') . ' = 1')
                ->where($db->quoteName('type') . ' = ' . $db->quote('plugin'))
                ->where($db->quoteName('element') . ' = ' . $db->quote('mauticconnect'))
                ->where($db->quoteName('folder') . ' = ' . $db->quote($group));
            $db->setQuery($query)->execute();
        }

        Factory::getApplication()->enqueueMessage(
            'Mautic Connect installed. Next: System → Plugins → "System - Mautic Connect" – enter the Mautic URL and API credentials.',
            'message'
        );

        return true;
    }
};
