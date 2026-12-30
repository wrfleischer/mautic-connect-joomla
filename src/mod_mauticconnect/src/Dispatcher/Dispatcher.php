<?php

/**
 * @package     MauticConnect
 * @subpackage  mod_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Module\MauticConnect\Site\Dispatcher;

use Joomla\CMS\Dispatcher\AbstractModuleDispatcher;
use Joomla\CMS\HTML\HTMLHelper;
use RalfFleischer\Library\MauticConnect\Renderer;
use RalfFleischer\Library\MauticConnect\Shortcodes;
use RalfFleischer\Library\MauticConnect\Tracking;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class Dispatcher extends AbstractModuleDispatcher
{
    protected function getLayoutData()
    {
        $data   = parent::getLayoutData();
        $params = $data['params'];

        $html = match ((string) $params->get('element', 'form')) {
            'form'      => Renderer::form((int) $params->get('form_id', 0), (string) $params->get('form_mode', ''), (int) $params->get('height', 600), (string) $params->get('thanks', '')),
            'dwc'       => Renderer::dynamicContent((string) $params->get('slot', ''), HTMLHelper::_('content.prepare', (string) $params->get('default_content', ''), '', 'mod_mauticconnect.content')),
            'focus'     => Renderer::focus((int) $params->get('focus_id', 0)),
            'asset'     => Renderer::asset((int) $params->get('asset_id', 0), (string) $params->get('link_text', ''), 'btn btn-primary'),
            'page'      => Renderer::page((int) $params->get('page_id', 0), (string) $params->get('link_text', ''), 'btn btn-primary'),
            'video'     => Renderer::video([
                'src'       => (string) $params->get('video_src', ''),
                'form-id'   => (int) $params->get('video_form', 0),
                'gate-time' => (int) $params->get('video_gate', 15),
                'width'     => (int) $params->get('video_width', 640),
                'height'    => (int) $params->get('video_height', 360),
            ]),
            'shortcode' => Shortcodes::process((string) $params->get('shortcode', '')),
            default     => '',
        };

        if (($tags = trim((string) $params->get('tags', ''))) !== '') {
            Tracking::addTags($tags);
        }

        $data['mauticHtml'] = $html;
        $data['introText']  = (string) $params->get('intro', '');

        return $data;
    }
}
