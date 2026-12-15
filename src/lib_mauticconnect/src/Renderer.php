<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Produces the HTML for Mautic elements (used by the content plugin and the module).
 */
final class Renderer
{
    public static function render(array $attrs, string $content = ''): string
    {
        $type = strtolower($attrs['type'] ?? 'form');

        return match ($type) {
            'form'                     => self::form((int) ($attrs['id'] ?? 0), $attrs['mode'] ?? '', (int) ($attrs['height'] ?? 0)),
            'content', 'dwc', 'slot'   => self::dynamicContent((string) ($attrs['slot'] ?? $attrs['name'] ?? ''), $content),
            'focus'                    => self::focus((int) ($attrs['id'] ?? 0)),
            'video'                    => self::video($attrs),
            'tags', 'tag'              => self::tags((string) ($attrs['values'] ?? $attrs['value'] ?? $attrs['tags'] ?? '')),
            'asset', 'download'        => self::asset((int) ($attrs['id'] ?? 0), (string) ($attrs['text'] ?? ''), (string) ($attrs['class'] ?? '')),
            'page', 'landingpage'      => self::page((int) ($attrs['id'] ?? 0), (string) ($attrs['text'] ?? ''), (string) ($attrs['class'] ?? '')),
            default                    => '<!-- Mautic Connect: unknown type ' . self::e($type) . ' -->',
        };
    }

    /**
     * @param string $mode js | iframe | html
     */
    public static function form(int $id, string $mode = '', int $height = 0): string
    {
        if ($id <= 0) {
            return '<!-- Mautic Connect: form id missing -->';
        }

        $base = Config::baseUrl();
        $mode = $mode !== '' ? strtolower($mode) : (string) Config::system()->get('form_mode', 'js');

        if ($base === '') {
            return '<!-- Mautic Connect: Mautic URL not configured -->';
        }

        if ($mode === 'iframe') {
            $height = $height > 0 ? $height : 600;

            return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '">'
                . '<iframe src="' . self::e($base . '/form/' . $id) . '" width="100%" height="' . $height
                . '" style="border:0;width:100%" loading="lazy" title="Mautic form ' . $id . '"></iframe></div>';
        }

        if ($mode === 'html') {
            try {
                $form = MauticClient::getInstance()->getEntity('forms', $id);
                $html = (string) ($form['cachedHtml'] ?? '');

                if ($html !== '') {
                    return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '">' . $html . '</div>';
                }
            } catch (\Throwable $e) {
                Log::warning('Form ' . $id . ' could not be loaded via API, falling back to JavaScript embed: ' . $e->getMessage());
            }
        }

        return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '">'
            . '<script src="' . self::e($base . '/form/generate.js?id=' . $id) . '"></script></div>';
    }

    public static function dynamicContent(string $slot, string $default = ''): string
    {
        $slot = trim($slot);

        if ($slot === '') {
            return $default;
        }

        Tracking::require();

        return '<div class="mauticconnect mauticconnect-dwc" data-slot="dwc" data-param-slot-name="' . self::e($slot) . '">'
            . $default . '</div>';
    }

    public static function focus(int $id): string
    {
        $base = Config::baseUrl();

        if ($id <= 0 || $base === '') {
            return '';
        }

        return '<script src="' . self::e($base . '/focus/' . $id . '.js') . '" charset="utf-8" async></script>';
    }

    public static function video(array $attrs): string
    {
        $src = trim((string) ($attrs['src'] ?? $attrs['url'] ?? ''));

        if ($src === '') {
            return '';
        }

        Tracking::require();

        $type = 'video/mp4';

        if (preg_match('#youtu\.?be#i', $src)) {
            $type = 'video/youtube';
        } elseif (stripos($src, 'vimeo') !== false) {
            $type = 'video/vimeo';
        } elseif (preg_match('#\.webm($|\?)#i', $src)) {
            $type = 'video/webm';
        }

        $width  = (int) ($attrs['width'] ?? 640);
        $height = (int) ($attrs['height'] ?? 360);
        $data   = ' data-mautic-video="true"';

        if (!empty($attrs['form-id'])) {
            $data .= ' data-form-id="' . (int) $attrs['form-id'] . '"';
        }

        if (!empty($attrs['gate-time'])) {
            $data .= ' data-gate-time="' . (int) $attrs['gate-time'] . '"';
        }

        return '<video class="mauticconnect mauticconnect-video" width="' . $width . '" height="' . $height . '"' . $data . ' controls>'
            . '<source type="' . $type . '" src="' . self::e($src) . '"></video>';
    }

    public static function tags(string $values): string
    {
        Tracking::addTags($values);

        return '';
    }

    public static function asset(int $id, string $text = '', string $class = ''): string
    {
        $base = Config::baseUrl();

        if ($id <= 0 || $base === '') {
            return '';
        }

        $slug  = (string) $id;
        $title = $text;

        try {
            $asset = MauticClient::getInstance()->getEntity('assets', $id);

            if (!empty($asset['alias'])) {
                $slug = $id . ':' . $asset['alias'];
            }

            if ($title === '') {
                $title = (string) ($asset['title'] ?? '');
            }
        } catch (\Throwable $e) {
            Log::warning('Asset ' . $id . ' could not be loaded: ' . $e->getMessage());
        }

        if ($title === '') {
            $title = 'Download';
        }

        return '<a class="mauticconnect-asset ' . self::e($class) . '" href="' . self::e($base . '/asset/' . $slug) . '">'
            . self::e($title) . '</a>';
    }

    public static function page(int $id, string $text = '', string $class = ''): string
    {
        $base = Config::baseUrl();

        if ($id <= 0 || $base === '') {
            return '';
        }

        try {
            $page = MauticClient::getInstance()->getEntity('pages', $id);
        } catch (\Throwable $e) {
            Log::warning('Landing page ' . $id . ' could not be loaded: ' . $e->getMessage());

            return '';
        }

        if (empty($page['alias'])) {
            return '';
        }

        $title = $text !== '' ? $text : (string) ($page['title'] ?? $page['alias']);

        return '<a class="mauticconnect-page ' . self::e($class) . '" href="' . self::e($base . '/' . $page['alias']) . '">'
            . self::e($title) . '</a>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
