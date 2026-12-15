<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_content_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Plugin\Content\MauticConnect\Extension;

use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\SubscriberInterface;
use RalfFleischer\Library\MauticConnect\Shortcodes;
use RalfFleischer\Library\MauticConnect\Tracking;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Replaces {mautic ...} / {mauticform ...} shortcodes in articles, custom modules, categories etc.
 */
final class MauticConnect extends CMSPlugin implements SubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return ['onContentPrepare' => 'onContentPrepare'];
    }

    public function onContentPrepare(ContentPrepareEvent $event): void
    {
        $context = $event->getContext();

        // Never in the search indexer or outside the site.
        if ($context === 'com_finder.indexer' || !$this->getApplication()->isClient('site')) {
            return;
        }

        $item = $event->getItem();

        if ($context === 'com_content.article' && (int) $this->params->get('joomla_tags', 0) === 1) {
            $this->collectArticleTags($item);
        }

        if ($context === 'com_content.article' && ($field = trim((string) $this->params->get('category_field', ''))) !== '' && !empty($item->category_title)) {
            Tracking::setField($field, (string) $item->category_title);
        }

        foreach (['text', 'introtext', 'fulltext'] as $prop) {
            if (isset($item->$prop) && \is_string($item->$prop) && Shortcodes::hasShortcode($item->$prop)) {
                $item->$prop = Shortcodes::process($item->$prop);
            }
        }
    }

    private function collectArticleTags(object $item): void
    {
        $prefix = (string) $this->params->get('tag_prefix', '');
        $tags   = [];

        if (isset($item->tags) && \is_object($item->tags) && !empty($item->tags->itemTags)) {
            foreach ($item->tags->itemTags as $tag) {
                if (!empty($tag->title)) {
                    $tags[] = $prefix . $tag->title;
                }
            }
        }

        // Commas would split a tag in Mautic.
        Tracking::addTags(array_map(static fn ($t) => str_replace(',', ' ', $t), $tags));
    }
}
