<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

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
            'form'                     => self::form((int) ($attrs['id'] ?? 0), $attrs['mode'] ?? '', (int) ($attrs['height'] ?? 0), self::e((string) ($attrs['thanks'] ?? ''))),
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
     * @param string $mode   js | iframe | html | joomla
     * @param string $thanks HTML shown instead of the form after it was sent (empty = default text)
     */
    public static function form(int $id, string $mode = '', int $height = 0, string $thanks = ''): string
    {
        if ($id <= 0) {
            return '<!-- Mautic Connect: form id missing -->';
        }

        // Sent through Joomla with spam protection, put into the page at the very end (see FormProxy)
        if ($mode === FormProxy::MODE || ($mode === '' && Config::system()->get('form_mode', 'js') === FormProxy::MODE)) {
            return FormProxy::placeholder($id, $thanks);
        }

        $state = self::formState($id);

        // Mautic sent the visitor back to this page: show the thank-you text in place of the form
        if ($state === 'done') {
            return self::formThanks($id, $thanks);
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
                    // Mautic adds "#alias" when it returns the visitor because of a wrong entry
                    $anchor = strtolower((string) ($form['alias'] ?? ''));

                    return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '" id="mauticconnect-form-' . $id . '">'
                        . ($anchor !== '' ? '<span id="' . self::e($anchor) . '"></span>' : '')
                        . ($state === 'error' ? '<div class="alert alert-danger" role="alert">' . self::e(self::text('LIB_MAUTICCONNECT_FORM_ERROR')) . '</div>' : '')
                        . self::withReturnUrl($html, $id) . self::fieldStyle() . '</div>';
                }
            } catch (\Throwable $e) {
                Log::warning('Form ' . $id . ' could not be loaded via API, falling back to JavaScript embed: ' . $e->getMessage());
            }
        }

        return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '">'
            . '<script src="' . self::e($base . '/form/generate.js?id=' . $id) . '"></script></div>';
    }

    /**
     * Mautic gives the fields a white background but no text colour. Templates that switch between
     * light and dark would then show white text on white fields, so both are set together.
     *
     * scroll-margin-top keeps the thank-you text and messages below a fixed page header.
     */
    public static function fieldStyle(): string
    {
        return '<style>'
            . '.mauticconnect-form .mauticform-innerform .mauticform-input,.mauticconnect-form .mauticform-innerform .mauticform-textarea,'
            . '.mauticconnect-form .mauticform-innerform .mauticform-selectbox{color:#212529;caret-color:#212529;-webkit-text-fill-color:#212529;background-color:#fff;color-scheme:light}'
            . '.mauticconnect-form .mauticform-innerform .mauticform-input::placeholder,.mauticconnect-form .mauticform-innerform .mauticform-textarea::placeholder'
            . '{color:#5f676e;-webkit-text-fill-color:#5f676e;opacity:1}'
            . '.mauticconnect-form[id]{scroll-margin-top:30vh}'
            . '.mauticconnect-done-box{max-width:600px;margin:2rem auto;padding:2rem 1.5rem;border:2px solid currentColor;border-radius:8px;text-align:center}'
            . '.mauticconnect-done-box .mauticconnect-thanks{font-size:1.35em;line-height:1.5}'
            . '.mauticconnect-done-box .mauticconnect-again{margin:1.25rem 0 0}'
            . '.mauticconnect-done-box .mauticconnect-again a{color:inherit;text-decoration:underline}'
            . '</style>';
    }

    /**
     * Reads from the address whether the visitor just came back from Mautic: 'done', 'error' or ''.
     * The texts Mautic adds to the address are never shown, because anyone could put their own text there.
     */
    private static function formState(int $id): string
    {
        $input = Factory::getApplication()->getInput();

        if ($input->get->getInt('mautic_form', 0) !== $id) {
            return '';
        }

        if ($input->get->getString('mauticError', '') !== '') {
            return 'error';
        }

        return $input->get->getInt('mautic_done', 0) === 1 || $input->get->getString('mauticMessage', '') !== '' ? 'done' : '';
    }

    private static function formThanks(int $id, string $thanks): string
    {
        $thanks = trim($thanks) !== '' ? $thanks : '<p>' . self::e(self::text('LIB_MAUTICCONNECT_FORM_THANKS')) . '</p>';

        return '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . ' mauticconnect-form-done" id="mauticconnect-form-' . $id . '">'
            . '<div class="mauticconnect-done-box"><div class="mauticconnect-thanks" role="status">' . $thanks . '</div>'
            . '<p class="mauticconnect-again"><a href="' . self::e(self::cleanUrl()->toString(['path', 'query'])) . '">'
            . self::e(self::text('LIB_MAUTICCONNECT_FORM_AGAIN')) . '</a></p></div>' . self::fieldStyle() . '</div>';
    }

    /**
     * Tells Mautic to which page the visitor should return.
     */
    private static function withReturnUrl(string $html, int $id): string
    {
        $uri = self::cleanUrl();
        $uri->setVar('mautic_form', $id);
        $return = self::e($uri->toString(['scheme', 'host', 'port', 'path', 'query']));

        return preg_replace_callback(
            '#(<input\b[^>]*\bname="mauticform\[return\]"[^>]*\bvalue=")[^"]*(")#i',
            static fn (array $m) => $m[1] . $return . $m[2],
            $html
        ) ?? $html;
    }

    private static function cleanUrl(): Uri
    {
        $uri = clone Uri::getInstance();
        $uri->setFragment('');

        foreach (['mautic_form', 'mautic_done', 'mauticMessage', 'mauticError'] as $name) {
            $uri->delVar($name);
        }

        return $uri;
    }

    private static function text(string $key): string
    {
        Factory::getApplication()->getLanguage()->load('lib_mauticconnect', JPATH_SITE);

        return Text::_($key);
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
