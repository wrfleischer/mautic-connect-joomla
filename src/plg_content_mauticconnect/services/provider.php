<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_content_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use RalfFleischer\Plugin\Content\MauticConnect\Extension\MauticConnect;

return new class () implements ServiceProviderInterface {
    public function register(Container $container): void
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $plugin = new MauticConnect((array) PluginHelper::getPlugin('content', 'mauticconnect'));
                $plugin->setApplication(Factory::getApplication());

                return $plugin;
            }
        );
    }
};
