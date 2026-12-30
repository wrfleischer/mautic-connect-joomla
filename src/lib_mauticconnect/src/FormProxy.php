<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Factory;
use Joomla\CMS\Http\HttpFactory;
use Joomla\CMS\Uri\Uri;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Mautic forms that are sent through Joomla (form_mode "joomla").
 *
 * The browser only talks to this website. Joomla checks the message (see Guard) and hands it on to Mautic.
 * Captcha fields with an answer in Mautic are not shown: Joomla fills in the answer, so that messages
 * which are sent to Mautic directly fail as long as the answer is a secret.
 *
 * The form is put into the finished page (onAfterRender), so cached articles and modules never contain old questions.
 */
final class FormProxy
{
    public const MODE = 'joomla';

    private const SESSION = 'mauticconnect.form.';
    private const URL_VARS = ['mautic_form', 'mautic_done', 'mautic_error', 'mauticMessage', 'mauticError'];

    /** Field types that need Mautic's own JavaScript */
    private const UNSUPPORTED = ['file', 'pagebreak', 'companyLookup', 'plugin.loginSocial'];

    private static bool $rendered = false;

    /* ---------------------------------------------------------------------
     * Output
     * ------------------------------------------------------------------- */

    /**
     * Placeholder for the form. It is signed, so nobody can add one with own HTML.
     */
    public static function placeholder(int $id, string $thanks): string
    {
        $thanks = base64_encode($thanks);

        return '<div data-mautic-proxy="' . $id . '" data-thanks="' . $thanks . '" data-sign="' . Guard::sign('p', $id, $thanks) . '"></div>';
    }

    public static function hasPlaceholder(string $body): bool
    {
        return str_contains($body, 'data-mautic-proxy="');
    }

    public static function process(string $body): string
    {
        return preg_replace_callback(
            '#<div data-mautic-proxy="(\d+)" data-thanks="([A-Za-z0-9+/=]*)" data-sign="([a-f0-9]{64})">\s*</div>#',
            static function (array $m): string {
                if (!hash_equals(Guard::sign('p', (int) $m[1], $m[2]), $m[3])) {
                    return '';
                }

                self::$rendered = true;

                try {
                    return self::render((int) $m[1], (string) base64_decode($m[2]));
                } catch (\Throwable $e) {
                    Log::error('Form ' . $m[1] . ' could not be shown: ' . $e->getMessage());

                    return '<div class="alert alert-warning">' . self::e(Lang::text('LIB_MAUTICCONNECT_FORM_UNAVAILABLE')) . '</div>';
                }
            },
            $body
        ) ?? $body;
    }

    /**
     * Sends the form in the background and replaces only the form, so the page stays where it is.
     * It uses the same addresses as without JavaScript: the answer is the finished page, of which only this form is taken.
     */
    public static function script(): string
    {
        return <<<'HTML'
<script data-mauticconnect="form">
(function(){
  if(!window.fetch||!window.DOMParser||!window.URLSearchParams){return;}
  function swap(box,html){
    var fresh=new DOMParser().parseFromString(html,'text/html').getElementById(box.id);
    if(!fresh){return false;}
    box.innerHTML=fresh.innerHTML;
    box.removeAttribute('aria-busy');
    var hit=box.querySelector('.mauticconnect-done-box,.mauticconnect-error')||box;
    var r=hit.getBoundingClientRect(), h=window.innerHeight;
    if(r.top<h*0.2||r.bottom>h*0.9){hit.scrollIntoView({block:'center'});}
    hit.setAttribute('tabindex','-1');
    hit.style.outline='none';
    hit.focus({preventScroll:true});
    return true;
  }
  document.addEventListener('submit',function(e){
    var form=e.target, box=form.closest&&form.closest('.mauticconnect-form[id]');
    if(e.defaultPrevented||!box||!form.querySelector('[name="mc_token"]')){return;}
    e.preventDefault();
    if(box.getAttribute('aria-busy')==='true'){return;}
    var button=form.querySelector('[type="submit"]'), data=new URLSearchParams(new FormData(form));
    box.setAttribute('aria-busy','true');
    if(button){button.disabled=true;button.style.opacity='.6';}
    function plain(){if(button){button.disabled=false;}HTMLFormElement.prototype.submit.call(form);}
    fetch(form.action,{method:'POST',body:data,credentials:'same-origin'}).then(function(r){return r.text();}).then(function(t){if(!swap(box,t)){plain();}}).catch(plain);
  });
  document.addEventListener('click',function(e){
    var link=e.target.closest&&e.target.closest('.mauticconnect-again a'), box=link&&link.closest('.mauticconnect-form[id]');
    if(!box||e.ctrlKey||e.metaKey||e.shiftKey||e.button){return;}
    e.preventDefault();
    var go=function(){window.location.href=link.href;};
    fetch(link.href,{credentials:'same-origin'}).then(function(r){return r.text();}).then(function(t){if(!swap(box,t)){go();}}).catch(go);
  });
})();
</script>
HTML;
    }

    /**
     * True if this page contains a form with a question and must not be stored in the page cache.
     */
    public static function wasRendered(): bool
    {
        return self::$rendered;
    }

    public static function isSupported(array $form): bool
    {
        foreach ((array) ($form['fields'] ?? []) as $field) {
            if (\in_array($field['type'] ?? '', self::UNSUPPORTED, true) || !empty($field['parent'])) {
                return false;
            }
        }

        return !empty($form['fields']) && trim((string) ($form['cachedHtml'] ?? '')) !== '';
    }

    private static function render(int $id, string $thanks): string
    {
        $app   = Factory::getApplication();
        $input = $app->getInput()->get;
        $form  = self::load($id);

        // File uploads, several pages and dependent fields need Mautic's own script
        if (!self::isSupported($form)) {
            return Renderer::form($id, 'js', 0, $thanks);
        }

        $open  = '<div class="mauticconnect mauticconnect-form mauticconnect-form-' . $id . '" id="mauticconnect-form-' . $id . '">';
        $mine  = $input->getInt('mautic_form', 0) === $id;

        if ($mine && $input->getInt('mautic_done', 0) === 1) {
            return $open . self::thanks($form, $thanks) . Renderer::fieldStyle() . '</div>';
        }

        $flash = [];

        if ($mine && $input->getInt('mautic_error', 0) === 1) {
            $flash = (array) $app->getSession()->get(self::SESSION . $id, []);
            $app->getSession()->remove(self::SESSION . $id);
            $flash += ['messages' => [Lang::text('LIB_MAUTICCONNECT_FORM_ERROR')], 'values' => [], 'retry' => false];
        }

        return $open . self::messages($flash['messages'] ?? []) . self::formHtml($id, $form, $flash['values'] ?? [], !empty($flash['retry'])) . Renderer::fieldStyle() . '</div>';
    }

    private static function thanks(array $form, string $thanks): string
    {
        if (trim($thanks) === '') {
            // Text from Mautic, if the form shows a message after sending
            $text   = ($form['postAction'] ?? '') === 'redirect' ? '' : trim(strip_tags((string) ($form['postActionProperty'] ?? '')));
            $thanks = '<p>' . self::e($text !== '' ? $text : Lang::text('LIB_MAUTICCONNECT_FORM_THANKS')) . '</p>';
        }

        return '<div class="mauticconnect-done-box"><div class="mauticconnect-thanks" role="status">' . $thanks . '</div><p class="mauticconnect-again"><a href="'
            . self::e(self::pageUrl()->toString(['path', 'query'])) . '">' . self::e(Lang::text('LIB_MAUTICCONNECT_FORM_AGAIN')) . '</a></p></div>';
    }

    private static function messages(array $messages): string
    {
        $items = array_map(self::e(...), array_filter(array_map('strval', $messages)));

        return $items ? '<div class="alert alert-danger mauticconnect-error" role="alert">' . implode('<br>', $items) . '</div>' : '';
    }

    /**
     * Takes the form HTML from Mautic and changes what is needed to send it through Joomla.
     */
    private static function formHtml(int $id, array $form, array $values, bool $retry): string
    {
        $dom  = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="mc-root">' . $form['cachedHtml'] . '</div>', LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $xpath = new \DOMXPath($dom);
        $node  = $xpath->query('//form')->item(0);

        if (!$node instanceof \DOMElement) {
            throw new \RuntimeException('no form in the HTML from Mautic');
        }

        // No scripts from Mautic
        foreach (iterator_to_array($xpath->query('//script')) as $script) {
            $script->parentNode->removeChild($script);
        }

        $node->setAttribute('action', self::pageUrl()->toString(['path', 'query']) . '#mauticconnect-form-' . $id);
        $node->setAttribute('enctype', 'application/x-www-form-urlencoded');
        $node->removeAttribute('data-mautic-form');

        $question = Guard::question($id, $retry ? 1 : 3);
        $row      = self::questionRow($dom, $id, $question['text']);
        $placed   = false;

        foreach (self::secrets($form) as $alias => $answer) {
            $old = self::rowOf($xpath, $alias);

            if (!$old) {
                continue;
            }

            if (!$placed) {
                $old->parentNode->insertBefore($row, $old);
                $placed = true;
            }

            $old->parentNode->removeChild($old);
        }

        if (!$placed) {
            $button = $xpath->query('.//button[@type="submit"]|.//input[@type="submit"]', $node)->item(0);
            $before = $button ? (self::climb($button) ?? $button) : null;
            $before ? $before->parentNode->insertBefore($row, $before) : $node->appendChild($row);
        }

        foreach (['mc_form' => (string) $id, 'mc_token' => $question['token']] as $name => $value) {
            $hidden = $dom->createElement('input');
            $hidden->setAttribute('type', 'hidden');
            $hidden->setAttribute('name', $name);
            $hidden->setAttribute('value', $value);
            $node->appendChild($hidden);
        }

        self::fill($xpath, $values);

        $html = '';

        foreach ($dom->getElementById('mc-root')->childNodes as $child) {
            $html .= $dom->saveHTML($child);
        }

        return $html;
    }

    private static function questionRow(\DOMDocument $dom, int $id, string $text): \DOMElement
    {
        $row   = $dom->createElement('div');
        $label = $dom->createElement('label');
        $input = $dom->createElement('input');

        $row->setAttribute('class', 'mauticform-row mauticform-text mauticform-100 mauticform-required mauticconnect-question');
        $label->setAttribute('class', 'mauticform-label');
        $label->setAttribute('for', 'mauticconnect-answer-' . $id);
        $label->appendChild($dom->createTextNode($text));

        foreach (
            [
                'type' => 'text', 'name' => 'mc_answer', 'id' => 'mauticconnect-answer-' . $id, 'class' => 'mauticform-input', 'required' => 'required',
                'inputmode' => 'numeric', 'pattern' => '[0-9 ]+', 'maxlength' => '4', 'autocomplete' => 'off', 'title' => Lang::text('LIB_MAUTICCONNECT_FORM_QUESTION_HINT'),
            ] as $name => $value
        ) {
            $input->setAttribute($name, $value);
        }

        $row->appendChild($label);
        $row->appendChild($input);

        return $row;
    }

    /**
     * Puts the visitor's own entries back into the form after an error.
     */
    private static function fill(\DOMXPath $xpath, array $values): void
    {
        if (!$values) {
            return;
        }

        foreach ($xpath->query('//*[starts-with(@name, "mauticform[")]') as $el) {
            if (!preg_match('/^mauticform\[([a-z0-9_]+)\](\[\])?$/i', $el->getAttribute('name'), $m) || !\array_key_exists($m[1], $values)) {
                continue;
            }

            $value = $values[$m[1]];
            $list  = array_map('strval', (array) $value);

            if ($el->nodeName === 'textarea') {
                $el->textContent = (string) reset($list);
            } elseif ($el->nodeName === 'select') {
                foreach ($xpath->query('.//option', $el) as $option) {
                    $option->removeAttribute('selected');

                    if (\in_array($option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent, $list, true)) {
                        $option->setAttribute('selected', 'selected');
                    }
                }
            } elseif ($el->nodeName === 'input') {
                $type = strtolower($el->getAttribute('type'));

                if ($type === 'checkbox' || $type === 'radio') {
                    $el->removeAttribute('checked');

                    if (\in_array($el->getAttribute('value'), $list, true)) {
                        $el->setAttribute('checked', 'checked');
                    }
                } elseif (!\in_array($type, ['hidden', 'submit', 'button', 'password'], true)) {
                    $el->setAttribute('value', (string) reset($list));
                }
            }
        }
    }

    private static function rowOf(\DOMXPath $xpath, string $alias): ?\DOMElement
    {
        $el = $xpath->query('//*[@name="mauticform[' . preg_replace('/[^a-z0-9_]/i', '', $alias) . ']"]')->item(0);

        return $el instanceof \DOMElement ? self::climb($el) : null;
    }

    private static function climb(\DOMElement $el): ?\DOMElement
    {
        for ($node = $el; $node instanceof \DOMElement; $node = $node->parentNode) {
            if (\in_array('mauticform-row', explode(' ', $node->getAttribute('class')), true)) {
                return $node;
            }
        }

        return null;
    }

    /* ---------------------------------------------------------------------
     * Sending
     * ------------------------------------------------------------------- */

    /**
     * Handles a sent form and returns the address the visitor is sent to, or null if there is nothing to do.
     */
    public static function submit(): ?string
    {
        $app  = Factory::getApplication();
        $post = $app->getInput()->post;
        $id   = $post->getInt('mc_form', 0);

        if ($app->getInput()->getMethod() !== 'POST' || $id <= 0) {
            return null;
        }

        $form   = self::load($id);
        $raw    = $post->get('mauticform', [], 'raw');
        $values = self::values($form, \is_array($raw) ? $raw : []);

        // Trap for bots: fields without an answer are invisible and must stay empty
        foreach ((array) ($form['fields'] ?? []) as $field) {
            if (($field['type'] ?? '') === 'captcha' && self::answer($field) === '' && trim((string) ($values[$field['alias']] ?? '')) !== '') {
                Guard::countFail();
                unset($values[$field['alias']]);

                return self::back($id, $values, [Lang::text('LIB_MAUTICCONNECT_FORM_ERROR')]);
            }
        }

        $problem = Guard::check($id, self::plain($post->get('mc_token', '', 'raw')), self::plain($post->get('mc_answer', '', 'raw')));

        if ($problem !== '') {
            return self::back($id, $values, [Lang::text($problem)]);
        }

        $messages = self::send($id, $form, $values);

        if ($messages) {
            return self::back($id, $values, $messages);
        }

        Guard::countSent();

        $url = self::pageUrl();
        $url->setVar('mautic_form', $id);
        $url->setVar('mautic_done', 1);

        return $url->toString(['path', 'query']) . '#mauticconnect-form-' . $id;
    }

    /**
     * Hands the message on to Mautic. Returns the problems to show, empty if everything worked.
     */
    private static function send(int $id, array $form, array $values, bool $again = false): array
    {
        $return = self::pageUrl()->toString(['scheme', 'host', 'port', 'path']);
        $data   = $values;

        foreach (self::secrets($form) as $alias => $answer) {
            $data[$alias] = $answer;
        }

        foreach ((array) $form['fields'] as $field) {
            if (($field['type'] ?? '') === 'captcha') {
                $data[$field['alias']] ??= '';
            }
        }

        $data['formId'] = $id;
        $data['return'] = $return;

        if (preg_match('/name="mauticform\[formName\]"[^>]*\bvalue="([^"]*)"/', (string) $form['cachedHtml'], $m)) {
            $data['formName'] = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
        }

        try {
            $response = HttpFactory::getHttp(['follow_location' => false])->post(
                Config::baseUrl() . '/form/submit?formId=' . $id . '&ajax=1',
                http_build_query(['mauticform' => $data]),
                [
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'Accept'       => 'application/json',
                    'Referer'      => $return,
                    'User-Agent'   => 'Mozilla/5.0 (compatible; MauticConnect for Joomla)',
                ],
                max(5, (int) Config::system()->get('timeout', 10))
            );
            $code = $response->getStatusCode();
            $json = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            Log::error('Form ' . $id . ' could not be sent to Mautic: ' . $e->getMessage());

            return [Lang::text('LIB_MAUTICCONNECT_FORM_ERROR_DOWN')];
        }

        if ($code === 200 && \is_array($json) && !empty($json['success'])) {
            return [];
        }

        $errors = \is_array($json['validationErrors'] ?? null) ? $json['validationErrors'] : [];
        $hidden = array_intersect_key($errors, self::secrets($form));

        // The secret answer was changed in Mautic: load the form again and try once more
        if ($hidden && !$again) {
            Store::delete('cache.item.forms.' . $id);

            return self::send($id, self::load($id), $values, true);
        }

        $visible = array_diff_key($errors, $hidden);

        if ($visible) {
            return array_values(array_map(static fn ($text) => trim(strip_tags(str_replace('<br />', ' ', \is_array($text) ? implode(' ', $text) : (string) $text))), $visible));
        }

        Log::error('Form ' . $id . ' was not accepted by Mautic: HTTP ' . $code . ' ' . mb_substr(strip_tags((string) ($json['errorMessage'] ?? json_encode($errors))), 0, 300));

        return [Lang::text('LIB_MAUTICCONNECT_FORM_ERROR_DOWN')];
    }

    /**
     * Only fields that exist in the form, only text, limited length.
     */
    private static function values(array $form, array $raw): array
    {
        $values = [];

        foreach ((array) ($form['fields'] ?? []) as $field) {
            $alias = (string) ($field['alias'] ?? '');

            if ($alias === '' || !\array_key_exists($alias, $raw) || \in_array($field['type'] ?? '', ['button', 'freetext', 'freehtml'], true)) {
                continue;
            }

            $clean = static fn ($v): string => mb_substr(preg_replace('/[^\P{C}\r\n\t]+/u', '', (string) $v) ?? '', 0, 10000);
            $value = $raw[$alias];

            $values[$alias] = \is_array($value)
                ? array_values(array_map($clean, \array_slice(array_filter($value, 'is_scalar'), 0, 100)))
                : $clean($value);
        }

        return $values;
    }

    private static function back(int $id, array $values, array $messages): string
    {
        Factory::getApplication()->getSession()->set(self::SESSION . $id, ['values' => $values, 'messages' => $messages, 'retry' => true]);

        $url = self::pageUrl();
        $url->setVar('mautic_form', $id);
        $url->setVar('mautic_error', 1);

        return $url->toString(['path', 'query']) . '#mauticconnect-form-' . $id;
    }

    /* ---------------------------------------------------------------------
     * Helpers
     * ------------------------------------------------------------------- */

    /**
     * Form from Mautic. A copy is kept, so the page still shows the form if Mautic is down for a moment.
     */
    public static function load(int $id): array
    {
        $copy = 'form.copy.' . $id;

        try {
            $form = MauticClient::getInstance()->getEntity('forms', $id);

            if ($form) {
                $hash = md5((string) json_encode($form));

                if (Store::get($copy . '.hash') !== $hash) {
                    Store::setJson($copy, $form);
                    Store::set($copy . '.hash', $hash);
                }

                return $form;
            }
        } catch (\Throwable $e) {
            Log::warning('Form ' . $id . ' could not be loaded: ' . $e->getMessage());
        }

        return Store::getJson($copy) ?? throw new \RuntimeException('Form ' . $id . ' is not available');
    }

    /**
     * Captcha fields that have an answer in Mautic: alias => answer
     */
    private static function secrets(array $form): array
    {
        $secrets = [];

        foreach ((array) ($form['fields'] ?? []) as $field) {
            if (($field['type'] ?? '') === 'captcha' && self::answer($field) !== '') {
                $secrets[(string) $field['alias']] = self::answer($field);
            }
        }

        return $secrets;
    }

    private static function plain(mixed $value): string
    {
        return \is_scalar($value) ? mb_substr((string) $value, 0, 200) : '';
    }

    private static function answer(array $field): string
    {
        return trim((string) ($field['properties']['captcha'] ?? ''));
    }

    private static function pageUrl(): Uri
    {
        $uri = clone Uri::getInstance();
        $uri->setFragment('');

        foreach (self::URL_VARS as $name) {
            $uri->delVar($name);
        }

        return $uri;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
