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
 * Replaces Mautic shortcodes in a text.
 *
 * Compatible with the old Joomla 3 plugin:
 *   {mauticform 3}  {mauticform id=3}
 *   {mautic type="form" id=3}
 *   {mautic type="content" slot="name"}Default{/mautic}
 *   {mautic type="video" gate-time=15 form-id=1 src="https://youtube.com/watch?v=..."}
 *   {mautic type="tags" values="tag1,-tag2"}
 *   {mautic type="focus" id=1}
 * New:
 *   {mautic type="form" id=3 mode="iframe" height=600}   mode: js (default) | iframe | html
 *   {mautic type="asset" id=5 text="Download"}
 *   {mautic type="page" id=2 text="Zur Landingpage"}
 */
final class Shortcodes
{
    public static function hasShortcode(string $text): bool
    {
        return stripos($text, '{mautic') !== false;
    }

    public static function process(string $text): string
    {
        if (!self::hasShortcode($text)) {
            return $text;
        }

        // Paired tags first: {mautic type="content" ...}default{/mautic} (only dynamic content has a closing tag)
        $text = preg_replace_callback(
            '#\{mautic\s+([^}]*\btype\s*=\s*(?:&quot;|["\'])?(?:content|dwc|slot)\b[^}]*)\}((?:(?!\{mautic\s)(?!\{/mautic\}).)*)\{/mautic\}#is',
            static fn (array $m) => self::renderSafe(self::parseAttributes($m[1]), $m[2]),
            $text
        ) ?? $text;

        // {mauticform 3} / {mauticform id=3 mode=iframe}
        $text = preg_replace_callback(
            '#\{mauticform\s*([^}]*)\}#i',
            static function (array $m) {
                $attrs         = self::parseAttributes($m[1]);
                $attrs['type'] = 'form';

                return self::renderSafe($attrs);
            },
            $text
        ) ?? $text;

        // Single tags {mautic type="..." ...}
        $text = preg_replace_callback(
            '#\{mautic\s+([^}]*)\}#i',
            static fn (array $m) => self::renderSafe(self::parseAttributes($m[1])),
            $text
        ) ?? $text;

        return $text;
    }

    /**
     * Parses key=value, key="value", key='value' and a bare first value (used as id).
     */
    public static function parseAttributes(string $raw): array
    {
        // Editors turn quotes into entities and may add non-breaking spaces.
        $raw   = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $raw   = str_replace(["\u{00A0}", '“', '”', '„', '‘', '’'], [' ', '"', '"', '"', "'", "'"], $raw);
        $attrs = [];

        if (preg_match_all('/([a-zA-Z0-9_-]+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $raw, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $value                        = $m[2] !== '' ? $m[2] : ($m[3] !== '' ? $m[3] : ($m[4] ?? ''));
                $attrs[strtolower($m[1])]     = trim($value);
            }
        }

        // Bare value like {mauticform 3}
        $rest = trim(preg_replace('/([a-zA-Z0-9_-]+)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\']+)/', '', $raw) ?? '');

        if ($rest !== '' && !isset($attrs['id']) && preg_match('/^\d+$/', $rest)) {
            $attrs['id'] = $rest;
        }

        return $attrs;
    }

    private static function renderSafe(array $attrs, string $content = ''): string
    {
        try {
            return Renderer::render($attrs, $content);
        } catch (\Throwable $e) {
            Log::error('Shortcode failed: ' . $e->getMessage());

            // Show the default content of a dynamic content slot, nothing else.
            return ($attrs['type'] ?? '') === 'content' ? $content : '<!-- Mautic Connect: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . ' -->';
        }
    }
}
