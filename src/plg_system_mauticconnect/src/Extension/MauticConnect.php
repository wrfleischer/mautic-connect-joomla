<?php

/**
 * @package     MauticConnect
 * @subpackage  plg_system_mauticconnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Plugin\System\MauticConnect\Extension;

use Joomla\CMS\Event\Contact\SubmitContactEvent;
use Joomla\CMS\Event\Plugin\AjaxEvent;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;
use Joomla\Event\Event;
use Joomla\Event\SubscriberInterface;
use RalfFleischer\Library\MauticConnect\Config;
use RalfFleischer\Library\MauticConnect\Field\MauticstatusField;
use RalfFleischer\Library\MauticConnect\FormProxy;
use RalfFleischer\Library\MauticConnect\Log;
use RalfFleischer\Library\MauticConnect\MauticClient;
use RalfFleischer\Library\MauticConnect\Shortcodes;
use RalfFleischer\Library\MauticConnect\Store;
use RalfFleischer\Library\MauticConnect\Tracking;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Mautic Connect – core plugin: settings, OAuth2 connection, tracking, Joomla contact form,
 * shortcodes outside of articles and the picker for the editor button.
 */
final class MauticConnect extends CMSPlugin implements SubscriberInterface
{
    protected $autoloadLanguage = true;

    public static function getSubscribedEvents(): array
    {
        return [
            'onBeforeCompileHead' => 'onBeforeCompileHead',
            'onAfterRender'       => 'onAfterRender',
            'onAjaxMauticconnect' => 'onAjax',
            'onSubmitContact'     => 'onSubmitContact',
            'onAfterRoute'        => 'onAfterRoute',
            // Pages with a form are never stored in the page cache
            'onPageCacheSetCaching' => 'onPageCacheSetCaching',
            'onPageCacheIsExcluded' => 'onPageCacheIsExcluded',
        ];
    }

    /* ---------------------------------------------------------------------
     * Tracking (mtc.js)
     * ------------------------------------------------------------------- */

    public function onBeforeCompileHead(Event $event): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || (int) $this->params->get('tracking', 0) !== 1) {
            return;
        }

        $doc = $app->getDocument();

        if (!$doc || $doc->getType() !== 'html' || Config::baseUrl() === '') {
            return;
        }

        $user = $app->getIdentity();

        if ($user && !$user->guest) {
            $excluded = array_map('intval', (array) $this->params->get('tracking_exclude_groups', []));

            if ($excluded && array_intersect($excluded, array_map('intval', $user->getAuthorisedGroups()))) {
                return;
            }
        }

        $data = [];

        if ((int) $this->params->get('tracking_identify', 0) === 1 && $user && !$user->guest) {
            $data['email'] = $user->email;
            $parts         = preg_split('/\s+/u', trim((string) $user->name)) ?: [];

            if (\count($parts) > 1) {
                $data['lastname']  = array_pop($parts);
                $data['firstname'] = implode(' ', $parts);
            } elseif ($parts) {
                $data['firstname'] = $parts[0];
            }
        }

        foreach (Tracking::getFields() as $alias => $value) {
            $data[$alias] = $value;
        }

        // Also visitors who fill in a Mautic form can be assigned to this website
        if ($siteTag = Config::siteTag()) {
            Tracking::addTags([$siteTag]);
        }

        if ($tags = Tracking::getTags()) {
            $data['tags'] = implode(',', $tags);
        }

        $config = [
            'src'    => Config::baseUrl() . '/mtc.js',
            'data'   => (object) $data,
            'mode'   => (string) $this->params->get('consent_mode', 'cookie'),
            'cookie' => (string) $this->params->get('consent_cookie', ''),
            'value'  => (string) $this->params->get('consent_value', ''),
            'dnt'    => (int) $this->params->get('respect_dnt', 1) === 1,
        ];

        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

        $script = <<<JS
(function(c){
  var loaded=false;
  function load(){
    if(loaded){return;} loaded=true;
    (function(w,d,t,u,n,a,m){w['MauticTrackingObject']=n;w[n]=w[n]||function(){(w[n].q=w[n].q||[]).push(arguments)},a=d.createElement(t),m=d.getElementsByTagName(t)[0];a.async=1;a.src=u;m.parentNode.insertBefore(a,m)})(window,document,'script',c.src,'mt');
    window.mt('send','pageview',c.data);
    document.dispatchEvent(new CustomEvent('mauticconnect:loaded'));
  }
  function cookieOk(){
    if(!c.cookie){return false;}
    var parts=document.cookie.split(';');
    for(var i=0;i<parts.length;i++){
      var p=parts[i].trim(), eq=p.indexOf('=');
      if(eq<0){continue;}
      if(p.substring(0,eq)===c.cookie){
        var v=decodeURIComponent(p.substring(eq+1));
        return c.value==='' ? (v!==''&&v!=='0'&&v!=='false') : v.indexOf(c.value)!==-1;
      }
    }
    return false;
  }
  window.MauticConnect=window.MauticConnect||{};
  window.MauticConnect.consent=load;
  if(c.dnt&&(navigator.doNotTrack==='1'||window.doNotTrack==='1'||navigator.globalPrivacyControl===true)){return;}
  document.addEventListener('mauticconnect:consent',load);
  if(c.mode==='always'){load();return;}
  if(c.mode==='cookie'){
    if(cookieOk()){load();return;}
    var n=0,t=setInterval(function(){n++; if(cookieOk()){clearInterval(t);load();} else if(n>900){clearInterval(t);}},1000);
  }
})({$json});
JS;

        $doc->getWebAssetManager()->addInlineScript($script, [], ['data-mauticconnect' => 'tracking']);
    }

    /* ---------------------------------------------------------------------
     * Shortcodes in modules / template output
     * ------------------------------------------------------------------- */

    public function onAfterRender(Event $event): void
    {
        $this->processShortcodes();

        $app = $this->getApplication();

        if ($app->isClient('site') && FormProxy::hasPlaceholder($body = (string) $app->getBody())) {
            $body = FormProxy::process($body);

            if (FormProxy::wasRendered() && ($end = strripos($body, '</body>')) !== false) {
                $body = substr_replace($body, FormProxy::script(), $end, 0);
            }

            $app->setBody($body);
        }
    }

    private function processShortcodes(): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || (int) $this->params->get('shortcodes_everywhere', 1) !== 1) {
            return;
        }

        if ($app->getDocument()?->getType() !== 'html') {
            return;
        }

        $input = $app->getInput();

        // Never touch edit forms (the shortcode must stay as text in the editor).
        if ($input->getCmd('layout') === 'edit' || $input->getCmd('view') === 'form' || str_contains($input->getCmd('task', ''), 'edit')) {
            return;
        }

        $body = $app->getBody();

        if (!Shortcodes::hasShortcode($body)) {
            return;
        }

        $pos = stripos($body, '<body');

        if ($pos === false) {
            return;
        }

        $head = substr($body, 0, $pos);
        $rest = substr($body, $pos);

        // Keep textarea/script/code contents unchanged.
        $parts = preg_split('#(<textarea\b.*?</textarea>|<script\b.*?</script>|<code\b.*?</code>|<pre\b.*?</pre>)#is', $rest, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($parts === false) {
            return;
        }

        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $parts[$i] = Shortcodes::process($part);
            }
        }

        $app->setBody($head . implode('', $parts));
    }

    /* ---------------------------------------------------------------------
     * Mautic forms that are sent through Joomla
     * ------------------------------------------------------------------- */

    public function onAfterRoute(Event $event): void
    {
        $app = $this->getApplication();

        if (!$app->isClient('site') || $app->getInput()->post->getInt('mc_form', 0) <= 0) {
            return;
        }

        try {
            $url = FormProxy::submit();
        } catch (\Throwable $e) {
            Log::error('Form could not be processed: ' . $e->getMessage());

            return;
        }

        if ($url !== null) {
            $app->redirect($url, 303);
        }
    }

    public function onPageCacheSetCaching(Event $event): void
    {
        if ($this->getApplication()->getInput()->get->getInt('mautic_form', 0) > 0) {
            $event->addResult(false);
        }
    }

    public function onPageCacheIsExcluded(Event $event): void
    {
        if (FormProxy::wasRendered()) {
            $event->addResult(true);
        }
    }

    /* ---------------------------------------------------------------------
     * Joomla contact form (com_contact) -> Mautic
     * ------------------------------------------------------------------- */

    public function onSubmitContact(SubmitContactEvent $event): void
    {
        if ((int) $this->params->get('contact_sync', 0) !== 1) {
            return;
        }

        $data  = $event->getData();
        $email = trim((string) ($data['contact_email'] ?? ''));

        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        try {
            $client = MauticClient::getInstance();
            $fields = ['email' => $email];
            $name   = trim((string) ($data['contact_name'] ?? ''));

            if ($name !== '') {
                $parts = preg_split('/\s+/u', $name) ?: [$name];

                if (\count($parts) > 1) {
                    $fields['lastname'] = (string) array_pop($parts);
                }

                $fields['firstname'] = implode(' ', $parts);
            }

            $tags = array_values(array_filter(array_map('trim', explode(',', (string) $this->params->get('contact_tags', 'kontaktformular')))));

            if ($tags) {
                $fields['tags'] = $tags;
            }

            $contact   = $client->upsertContact($fields);
            $contactId = (int) ($contact['id'] ?? 0);

            if ($contactId <= 0) {
                return;
            }

            foreach ((array) $this->params->get('contact_segments', []) as $segmentId) {
                if ((int) $segmentId > 0) {
                    $client->addToSegment((int) $segmentId, $contactId);
                }
            }

            if (($campaign = (int) $this->params->get('contact_campaign', 0)) > 0) {
                $client->addToCampaign($campaign, $contactId);
            }

            if (($points = (int) $this->params->get('contact_points', 0)) !== 0) {
                $client->changePoints($contactId, $points, 'Joomla contact form');
            }

            if ((int) $this->params->get('contact_note', 1) === 1) {
                $contact = $event->getContact();
                $note    = Text::sprintf(
                    'PLG_SYSTEM_MAUTICCONNECT_CONTACT_NOTE',
                    (string) ($contact->name ?? ''),
                    (string) ($data['contact_subject'] ?? ''),
                    (string) ($data['contact_message'] ?? '')
                );
                $client->addNote($contactId, nl2br(htmlspecialchars($note, ENT_QUOTES, 'UTF-8')));
            }

            if (($emailId = (int) $this->params->get('contact_email', 0)) > 0) {
                $client->sendEmailToContact($emailId, $contactId);
            }
        } catch (\Throwable $e) {
            // The contact form must keep working even if Mautic is down.
            Log::error('Contact form sync failed: ' . $e->getMessage());
        }
    }

    /* ---------------------------------------------------------------------
     * com_ajax: OAuth2, tests, picker
     * index.php?option=com_ajax&plugin=mauticconnect&group=system&format=raw&task=...
     * ------------------------------------------------------------------- */

    public function onAjax(AjaxEvent $event): void
    {
        $app  = $this->getApplication();
        $task = $app->getInput()->getCmd('task');

        if ($task === 'picker') {
            $event->addResult($this->picker());

            return;
        }

        // Everything else: administrator only, plugin managers only.
        $user = $app->getIdentity();

        if (!$app->isClient('administrator') || !$user || !$user->authorise('core.manage', 'com_plugins')) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        if ($task === 'callback') {
            $this->oauthCallback();

            return;
        }

        if (!Session::checkToken('get')) {
            throw new \RuntimeException(Text::_('JINVALID_TOKEN'), 403);
        }

        $client = MauticClient::getInstance();

        try {
            switch ($task) {
                case 'authorize':
                    $state = bin2hex(random_bytes(16));
                    $app->getSession()->set('mauticconnect.state', $state);
                    $app->getSession()->set('mauticconnect.return', $this->returnUrl());
                    $app->redirect($client->getAuthorizeUrl(MauticstatusField::callbackUrl(), $state));

                    return;

                case 'test':
                    $result = $client->test();
                    $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_MAUTICCONNECT_TEST_OK', $result['contacts']), 'success');
                    break;

                case 'disconnect':
                    $client->disconnect();
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_MAUTICCONNECT_DISCONNECTED'), 'info');
                    break;

                case 'clearcache':
                    Store::clearCache();
                    $app->enqueueMessage(Text::_('PLG_SYSTEM_MAUTICCONNECT_CACHE_CLEARED'), 'info');
                    break;

                default:
                    throw new \RuntimeException('Unknown task', 400);
            }
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_MAUTICCONNECT_ERROR', $e->getMessage()), 'error');
        }

        $app->redirect($this->returnUrl());
    }

    private function oauthCallback(): void
    {
        $app     = $this->getApplication();
        $input   = $app->getInput();
        $session = $app->getSession();
        $return  = (string) $session->get('mauticconnect.return', 'index.php?option=com_plugins&view=plugins&filter[folder]=system');
        $state   = (string) $session->get('mauticconnect.state', '');

        $session->remove('mauticconnect.state');

        if ($input->getString('error')) {
            $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_MAUTICCONNECT_ERROR', $input->getString('error_description', $input->getString('error'))), 'error');
            $app->redirect($return);
        }

        if ($state === '' || !hash_equals($state, $input->getString('state', ''))) {
            $app->enqueueMessage(Text::_('PLG_SYSTEM_MAUTICCONNECT_STATE_INVALID'), 'error');
            $app->redirect($return);
        }

        try {
            MauticClient::getInstance()->exchangeCode($input->getString('code', ''), MauticstatusField::callbackUrl());
            $app->enqueueMessage(Text::_('PLG_SYSTEM_MAUTICCONNECT_CONNECTED'), 'success');
        } catch (\Throwable $e) {
            $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_MAUTICCONNECT_ERROR', $e->getMessage()), 'error');
        }

        $app->redirect($return);
    }

    private function returnUrl(): string
    {
        $return = base64_decode($this->getApplication()->getInput()->getBase64('return', ''), true);

        if (!$return || !Uri::isInternal($return)) {
            return 'index.php?option=com_plugins&view=plugins&filter[folder]=system';
        }

        return $return;
    }

    /* ---------------------------------------------------------------------
     * Picker for the editor button (shown in a modal iframe)
     * ------------------------------------------------------------------- */

    private function picker(): string
    {
        $app  = $this->getApplication();
        $user = $app->getIdentity();

        if (!$user || $user->guest || !($user->authorise('core.create', 'com_content') || $user->authorise('core.edit', 'com_content')
            || $user->authorise('core.edit.own', 'com_content') || $user->authorise('core.manage', 'com_modules'))) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app->setHeader('Content-Type', 'text/html; charset=utf-8', true);

        $client   = MauticClient::getInstance();
        $sections = [
            'forms'  => [Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_FORMS'), static fn ($id) => [
                'JavaScript' => '{mautic type="form" id=' . $id . '}',
                'iFrame'     => '{mautic type="form" id=' . $id . ' mode="iframe" height=600}',
                'HTML'       => '{mautic type="form" id=' . $id . ' mode="html"}',
            ]],
            'focus'  => [Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_FOCUS'), static fn ($id) => ['+' => '{mautic type="focus" id=' . $id . '}']],
            'assets' => [Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_ASSETS'), static fn ($id) => ['+' => '{mautic type="asset" id=' . $id . '}']],
            'pages'  => [Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_PAGES'), static fn ($id) => ['+' => '{mautic type="page" id=' . $id . '}']],
        ];

        $e    = static fn (string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '';

        if (!$client->isConfigured()) {
            $html .= '<p class="err">' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_NOT_CONFIGURED')) . '</p>';
        } else {
            foreach ($sections as $entity => [$title, $snippets]) {
                $html .= '<h2>' . $e($title) . '</h2>';

                try {
                    $items = $client->listEntities($entity);

                    if (!$items) {
                        $html .= '<p class="muted">–</p>';
                    }

                    $html .= '<table>';

                    foreach ($items as $id => $label) {
                        $html .= '<tr><td>' . $e($label) . ' <span class="muted">#' . (int) $id . '</span></td><td class="btns">';

                        foreach ($snippets((int) $id) as $btn => $code) {
                            $html .= '<button type="button" data-code="' . $e($code) . '">' . $e($btn === '+' ? Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_INSERT') : $btn) . '</button>';
                        }

                        $html .= '</td></tr>';
                    }

                    $html .= '</table>';
                } catch (\Throwable $ex) {
                    $html .= '<p class="err">' . $e($ex->getMessage()) . '</p>';
                }
            }
        }

        // Elements without an API list
        $html .= '<h2>' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_MORE')) . '</h2><table>'
            . '<tr><td>' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_DWC')) . '</td><td class="btns"><button type="button" data-code="{mautic type=&quot;content&quot; slot=&quot;SLOTNAME&quot;}Standardinhalt{/mautic}">' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_INSERT')) . '</button></td></tr>'
            . '<tr><td>' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_TAGS')) . '</td><td class="btns"><button type="button" data-code="{mautic type=&quot;tags&quot; values=&quot;interesse-x,-alter-tag&quot;}">' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_INSERT')) . '</button></td></tr>'
            . '<tr><td>' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_VIDEO')) . '</td><td class="btns"><button type="button" data-code="{mautic type=&quot;video&quot; gate-time=15 form-id=1 src=&quot;https://www.youtube.com/watch?v=VIDEOID&quot;}">' . $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_INSERT')) . '</button></td></tr>'
            . '</table>';

        $lang  = $e($app->getLanguage()->getTag());
        $title = $e(Text::_('PLG_SYSTEM_MAUTICCONNECT_PICKER_TITLE'));

        return <<<HTML
<!DOCTYPE html>
<html lang="{$lang}"><head><meta charset="utf-8"><title>{$title}</title>
<style>
body{font:14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;margin:16px;color:#1c1c1c;background:#fff}
h2{font-size:15px;margin:20px 0 6px;border-bottom:1px solid #ddd;padding-bottom:4px}
table{width:100%;border-collapse:collapse}td{padding:5px 4px;border-bottom:1px solid #f0f0f0;vertical-align:middle}
td.btns{text-align:right;white-space:nowrap}
button{font:inherit;margin-left:4px;padding:3px 10px;border:1px solid #2a69b8;background:#2a69b8;color:#fff;border-radius:4px;cursor:pointer}
button:hover{background:#1f4f8a}.muted{color:#777}.err{color:#b00020}
</style></head><body>
{$html}
<script>
document.addEventListener('click',function(e){
  var b=e.target.closest('button[data-code]'); if(!b){return;}
  window.parent.postMessage({messageType:'joomla:content-select',html:b.getAttribute('data-code')},window.location.origin);
});
</script>
</body></html>
HTML;
    }
}
