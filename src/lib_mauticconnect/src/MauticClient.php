<?php

/**
 * @package     MauticConnect
 * @copyright   (C) 2026 Ralf Fleischer
 * @license     GNU General Public License version 2 or later
 */

namespace RalfFleischer\Library\MauticConnect;

use Joomla\CMS\Http\Http;
use Joomla\CMS\Http\HttpFactory;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * REST client for Mautic (API v1 under /api/, Mautic 7 also v2 under /api/v2/).
 *
 * Supported authentication:
 *  - oauth2_cc    OAuth2 Client Credentials (server to server, recommended, Mautic 4.4+)
 *  - oauth2_code  OAuth2 Authorization Code with refresh token ("Connect with Mautic" button)
 *  - basic        HTTP Basic Auth (fallback)
 */
final class MauticClient
{
    public const MODE_CC    = 'oauth2_cc';
    public const MODE_CODE  = 'oauth2_code';
    public const MODE_BASIC = 'basic';

    private const TOKEN_KEY = 'oauth.token';

    private const DOWN_KEY = 'state.unreachable';

    /**
     * Response keys of the list endpoints and the property that holds a readable name.
     * entity => [endpoint, response key, label property, id property]
     */
    public const ENTITIES = [
        'forms'           => ['forms', 'forms', 'name', 'id'],
        'segments'        => ['segments', 'lists', 'name', 'id'],
        'campaigns'       => ['campaigns', 'campaigns', 'name', 'id'],
        'assets'          => ['assets', 'assets', 'title', 'id'],
        'focus'           => ['focus', 'focus', 'name', 'id'],
        'dynamiccontents' => ['dynamiccontents', 'dynamicContents', 'name', 'id'],
        'tags'            => ['tags', 'tags', 'tag', 'tag'],
        'emails'          => ['emails', 'emails', 'name', 'id'],
        'stages'          => ['stages', 'stages', 'name', 'id'],
        'pages'           => ['pages', 'pages', 'title', 'id'],
        'companies'       => ['companies', 'companies', 'companyname', 'id'],
        'fields'          => ['fields/contact', 'fields', 'label', 'alias'],
        'users'           => ['users', 'users', 'username', 'id'],
    ];

    private static ?self $instance = null;

    private Registry $cfg;

    private ?Http $http = null;

    public function __construct(?Registry $cfg = null)
    {
        $this->cfg = $cfg ?? Config::system();
    }

    public static function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
        Config::reset();
    }

    public function getMode(): string
    {
        return (string) $this->cfg->get('auth_mode', self::MODE_CC);
    }

    public function getBaseUrl(): string
    {
        return Config::baseUrl();
    }

    public function isConfigured(): bool
    {
        if ($this->getBaseUrl() === '') {
            return false;
        }

        if ($this->getMode() === self::MODE_BASIC) {
            return $this->cfg->get('basic_user', '') !== '' && $this->cfg->get('basic_password', '') !== '';
        }

        return $this->cfg->get('client_id', '') !== '' && $this->cfg->get('client_secret', '') !== '';
    }

    /* ---------------------------------------------------------------------
     * OAuth2
     * ------------------------------------------------------------------- */

    public function getAuthorizeUrl(string $redirectUri, string $state): string
    {
        return $this->getBaseUrl() . '/oauth/v2/authorize?' . http_build_query([
            'client_id'     => $this->cfg->get('client_id'),
            'grant_type'    => 'authorization_code',
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'state'         => $state,
        ]);
    }

    public function exchangeCode(string $code, string $redirectUri): void
    {
        $json = $this->tokenRequest([
            'grant_type'    => 'authorization_code',
            'client_id'     => $this->cfg->get('client_id'),
            'client_secret' => $this->cfg->get('client_secret'),
            'redirect_uri'  => $redirectUri,
            'code'          => $code,
        ]);

        $this->saveToken($json, null);
    }

    public function disconnect(): void
    {
        Store::delete(self::TOKEN_KEY);
    }

    /**
     * Token state for the status display (no secrets).
     */
    public function getTokenInfo(): array
    {
        $token = $this->loadToken();

        if (!$token) {
            return ['connected' => false];
        }

        return [
            'connected'          => true,
            'expires_at'         => (int) ($token['expires_at'] ?? 0),
            'has_refresh'        => !empty($token['refresh_token']),
            'refreshed_at'       => (int) ($token['created_at'] ?? 0),
            'refresh_expires_at' => (int) ($token['refresh_expires_at'] ?? 0),
        ];
    }

    /**
     * Forces a new access token (used by the scheduler task to keep the refresh token alive).
     */
    public function refreshToken(): void
    {
        if ($this->getMode() === self::MODE_BASIC) {
            return;
        }

        $this->obtainToken($this->loadToken(), true);
    }

    private function getAccessToken(bool $force = false): string
    {
        $token = $this->loadToken();

        if (!$force && $token && !empty($token['access_token']) && (int) $token['expires_at'] - 60 > time()) {
            return (string) $token['access_token'];
        }

        return $this->obtainToken($token, $force);
    }

    private function obtainToken(?array $token, bool $force = false): string
    {
        if (!$this->isConfigured()) {
            throw new MauticException('Mautic Connect is not configured (URL, Client ID or Client Secret missing).', 500);
        }

        if ($this->getMode() === self::MODE_CC) {
            $json = $this->tokenRequest([
                'grant_type'    => 'client_credentials',
                'client_id'     => $this->cfg->get('client_id'),
                'client_secret' => $this->cfg->get('client_secret'),
            ]);

            return $this->saveToken($json, $token);
        }

        // Authorization code: refresh
        if (empty($token['refresh_token'])) {
            throw new MauticException('Not connected to Mautic. Open the Mautic Connect system plugin and click "Connect with Mautic".', 401);
        }

        try {
            $json = $this->tokenRequest([
                'grant_type'    => 'refresh_token',
                'client_id'     => $this->cfg->get('client_id'),
                'client_secret' => $this->cfg->get('client_secret'),
                'refresh_token' => $token['refresh_token'],
            ]);
        } catch (MauticException $e) {
            // A parallel request may have refreshed the token already (refresh tokens are single-use).
            $fresh = $this->loadToken();

            if (!$force && $fresh && ($fresh['refresh_token'] ?? '') !== $token['refresh_token']
                && (int) $fresh['expires_at'] - 60 > time()) {
                return (string) $fresh['access_token'];
            }

            Log::error('Token refresh failed: ' . $e->getMessage());

            throw new MauticException(
                'The Mautic authorisation has expired. Please click "Connect with Mautic" in the system plugin again. (' . $e->getMessage() . ')',
                401,
                $e
            );
        }

        return $this->saveToken($json, $token);
    }

    private function tokenRequest(array $params): array
    {
        $url = $this->getBaseUrl() . '/oauth/v2/token';

        try {
            $response = $this->http()->post(
                $url,
                $params,
                ['Accept' => 'application/json', 'Content-Type' => 'application/x-www-form-urlencoded'],
                $this->timeout()
            );
        } catch (\Throwable $e) {
            $this->markDown();

            throw new MauticException('Mautic not reachable: ' . $e->getMessage(), 503, $e);
        }

        $status = $response->getStatusCode();
        $json   = json_decode((string) $response->getBody(), true);
        $json   = \is_array($json) ? $json : [];

        Log::debug('Token request ' . $params['grant_type'] . ' -> HTTP ' . $status);

        if ($status >= 400 || empty($json['access_token'])) {
            throw MauticException::fromResponse($status ?: 500, $json, 'OAuth2 token request failed:');
        }

        return $json;
    }

    private function saveToken(array $json, ?array $previous): string
    {
        $now   = time();
        $token = [
            'access_token'       => (string) $json['access_token'],
            'refresh_token'      => (string) ($json['refresh_token'] ?? ($previous['refresh_token'] ?? '')),
            'expires_at'         => $now + (int) ($json['expires_in'] ?? 3600),
            'created_at'         => $now,
            // Mautic's default refresh token lifetime is 14 days.
            'refresh_expires_at' => !empty($json['refresh_token']) ? $now + 14 * 86400 : (int) ($previous['refresh_expires_at'] ?? 0),
            'client'             => $this->clientFingerprint(),
            'mode'               => $this->getMode(),
        ];

        Store::setJson(self::TOKEN_KEY, $token);

        return $token['access_token'];
    }

    private function loadToken(): ?array
    {
        $token = Store::getJson(self::TOKEN_KEY);

        if (!$token) {
            return null;
        }

        // Settings changed (other client, other Mautic, other mode) -> token is worthless.
        if (($token['client'] ?? '') !== $this->clientFingerprint() || ($token['mode'] ?? '') !== $this->getMode()) {
            return null;
        }

        return $token;
    }

    private function clientFingerprint(): string
    {
        return hash('sha256', $this->getBaseUrl() . '|' . $this->cfg->get('client_id', ''));
    }

    /* ---------------------------------------------------------------------
     * Generic REST
     * ------------------------------------------------------------------- */

    public function get(string $path, array $query = []): array
    {
        return $this->request('GET', $path, null, $query);
    }

    public function post(string $path, array $data = []): array
    {
        return $this->request('POST', $path, $data === [] ? null : $data);
    }

    public function patch(string $path, array $data = []): array
    {
        return $this->request('PATCH', $path, $data);
    }

    public function put(string $path, array $data = []): array
    {
        return $this->request('PUT', $path, $data);
    }

    public function delete(string $path): array
    {
        return $this->request('DELETE', $path);
    }

    /**
     * Calls any Mautic API endpoint. $path is relative to /api/, e.g. "contacts/5" or "v2/contacts".
     */
    public function request(string $method, string $path, ?array $data = null, array $query = [], bool $retry = true): array
    {
        if (!$this->isConfigured()) {
            throw new MauticException('Mautic Connect is not configured.', 500);
        }

        // Circuit breaker: if Mautic was unreachable a moment ago, do not slow down every page view.
        if ($this->isFrontend() && Store::get(self::DOWN_KEY) !== null) {
            throw new MauticException('Mautic is temporarily unreachable (retry in a minute).', 503);
        }

        $url = $this->getBaseUrl() . '/api/' . ltrim($path, '/');

        if ($query) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }

        $headers = [
            'Accept'        => 'application/json',
            'Authorization' => $this->authorizationHeader(),
        ];

        $body = null;

        if ($data !== null) {
            $headers['Content-Type'] = 'application/json';
            $body                    = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $http    = $this->http();
        $timeout = $this->timeout();
        $method  = strtoupper($method);

        try {
            $response = match ($method) {
                'GET'    => $http->get($url, $headers, $timeout),
                'POST'   => $http->post($url, $body ?? '', $headers, $timeout),
                'PUT'    => $http->put($url, $body ?? '', $headers, $timeout),
                'PATCH'  => $http->patch($url, $body ?? '', $headers, $timeout),
                'DELETE' => $http->delete($url, $headers, $timeout, $body),
                default  => throw new \InvalidArgumentException('Unsupported HTTP method ' . $method),
            };
        } catch (\InvalidArgumentException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->markDown();

            throw new MauticException('Mautic not reachable: ' . $e->getMessage(), 503, $e);
        }

        $status = $response->getStatusCode();
        $raw    = (string) $response->getBody();
        $json   = json_decode($raw, true);
        $json   = \is_array($json) ? $json : [];

        Log::debug($method . ' ' . $path . ' -> HTTP ' . $status);

        if ($status === 401 && $retry && $this->getMode() !== self::MODE_BASIC) {
            $this->getAccessToken(true);

            return $this->request($method, $path, $data, $query, false);
        }

        if ($status >= 400 || (!empty($json['errors']) && \is_array($json['errors']))) {
            $e = MauticException::fromResponse($status ?: 500, $json, $method . ' ' . $path . ':');
            Log::error($e->getMessage());

            throw $e;
        }

        if ($json === [] && $raw !== '' && $status !== 204) {
            throw new MauticException('Mautic returned no JSON for ' . $path . ' (HTTP ' . $status . '). Is the API enabled?', $status ?: 500);
        }

        return $json;
    }

    private function markDown(): void
    {
        try {
            Store::set(self::DOWN_KEY, '1', 60);
        } catch (\Throwable) {
            // ignore
        }
    }

    private function isFrontend(): bool
    {
        try {
            return \Joomla\CMS\Factory::getApplication()->isClient('site');
        } catch (\Throwable) {
            return false;
        }
    }

    private function authorizationHeader(): string
    {
        if ($this->getMode() === self::MODE_BASIC) {
            return 'Basic ' . base64_encode($this->cfg->get('basic_user', '') . ':' . $this->cfg->get('basic_password', ''));
        }

        return 'Bearer ' . $this->getAccessToken();
    }

    private function http(): Http
    {
        return $this->http ??= HttpFactory::getHttp(['follow_location' => false]);
    }

    private function timeout(): int
    {
        return max(2, (int) $this->cfg->get('timeout', 10));
    }

    /* ---------------------------------------------------------------------
     * Lists (cached)
     * ------------------------------------------------------------------- */

    /**
     * Returns [id => label] for an entity type (see ENTITIES), cached for the configured time.
     */
    public function listEntities(string $entity, bool $publishedOnly = false): array
    {
        if (!isset(self::ENTITIES[$entity])) {
            throw new \InvalidArgumentException('Unknown Mautic entity ' . $entity);
        }

        [$endpoint, $key, $label, $idProp] = self::ENTITIES[$entity];

        $ttl = (int) $this->cfg->get('cache_ttl', 300);

        $items = Store::remember('list.' . $entity, $ttl, function () use ($endpoint, $key) {
            $query = ['limit' => 1000, 'start' => 0];

            if ($endpoint !== 'fields/contact') {
                $query['minimal'] = 'true';
            }

            $json = $this->get($endpoint, $query);
            $raw  = $json[$key] ?? [];

            return \is_array($raw) ? array_values($raw) : [];
        });

        $result = [];

        foreach ($items as $item) {
            if (!\is_array($item) || !isset($item[$idProp])) {
                continue;
            }

            if ($publishedOnly && isset($item['isPublished']) && !$item['isPublished']) {
                continue;
            }

            $result[(string) $item[$idProp]] = (string) ($item[$label] ?? $item['name'] ?? $item[$idProp]);
        }

        natcasesort($result);

        return $result;
    }

    /**
     * Single entity, e.g. getEntity('forms', 3) – cached.
     */
    public function getEntity(string $entity, int $id): array
    {
        [$endpoint] = self::ENTITIES[$entity] ?? [$entity];
        $ttl        = (int) $this->cfg->get('cache_ttl', 300);

        return Store::remember('item.' . $entity . '.' . $id, $ttl, function () use ($endpoint, $id) {
            $json = $this->get($endpoint . '/' . $id);

            // The single object is the first array in the response (e.g. "form", "asset", "list").
            foreach ($json as $value) {
                if (\is_array($value)) {
                    return $value;
                }
            }

            return [];
        });
    }

    /* ---------------------------------------------------------------------
     * Contacts
     * ------------------------------------------------------------------- */

    public function findContactIdByEmail(string $email): ?int
    {
        $json = $this->get('contacts', [
            'where'   => [['col' => 'email', 'expr' => 'eq', 'val' => $email]],
            'limit'   => 1,
            'minimal' => 'true',
        ]);

        foreach ((array) ($json['contacts'] ?? []) as $contact) {
            if (isset($contact['id'])) {
                return (int) $contact['id'];
            }
        }

        return null;
    }

    public function getContact(int $id): array
    {
        return (array) ($this->get('contacts/' . $id)['contact'] ?? []);
    }

    /**
     * Creates a contact or updates the existing one with the same unique identifier (email).
     * $fields may contain "tags" (array, "-tag" removes), "ipAddress", "owner", "stage" etc.
     */
    public function upsertContact(array $fields, bool $overwriteWithBlank = false): array
    {
        if ($overwriteWithBlank) {
            $fields['overwriteWithBlank'] = true;
        }

        return (array) ($this->post('contacts/new', $this->withSite($fields))['contact'] ?? []);
    }

    public function updateContact(int $id, array $fields): array
    {
        return (array) ($this->patch('contacts/' . $id . '/edit', $this->withSite($fields))['contact'] ?? []);
    }

    /**
     * Batch create/update (max. 200 per call by default in Mautic).
     */
    public function upsertContacts(array $contacts): array
    {
        return $this->post('contacts/batch/new', array_map($this->withSite(...), array_values($contacts)));
    }

    /**
     * Adds the tag of this website, unless the caller removes it on purpose.
     */
    private function withSite(array $fields): array
    {
        $tag  = Config::siteTag();
        $tags = $fields['tags'] ?? [];
        $tags = \is_array($tags) ? array_values($tags) : array_filter(array_map('trim', explode(',', (string) $tags)));

        if ($tag !== '' && !\in_array($tag, $tags, true) && !\in_array('-' . $tag, $tags, true)) {
            $fields['tags'] = [...$tags, $tag];
        }

        return $fields;
    }

    public function deleteContact(int $id): void
    {
        $this->delete('contacts/' . $id . '/delete');
    }

    public function addTags(int $contactId, array $tags): void
    {
        $tags = array_values(array_filter(array_map('trim', $tags)));

        if ($tags) {
            $this->updateContact($contactId, ['tags' => $tags]);
        }
    }

    public function removeTags(int $contactId, array $tags): void
    {
        $tags = array_values(array_filter(array_map('trim', $tags)));

        if ($tags) {
            $this->updateContact($contactId, ['tags' => array_map(static fn ($t) => '-' . ltrim($t, '-'), $tags)]);
        }
    }

    public function addToSegment(int $segmentId, int $contactId): void
    {
        $this->post('segments/' . $segmentId . '/contact/' . $contactId . '/add');
    }

    public function removeFromSegment(int $segmentId, int $contactId): void
    {
        $this->post('segments/' . $segmentId . '/contact/' . $contactId . '/remove');
    }

    public function getContactSegments(int $contactId): array
    {
        return array_map('intval', array_keys((array) ($this->get('contacts/' . $contactId . '/segments')['lists'] ?? [])));
    }

    public function addToCampaign(int $campaignId, int $contactId): void
    {
        $this->post('campaigns/' . $campaignId . '/contact/' . $contactId . '/add');
    }

    public function removeFromCampaign(int $campaignId, int $contactId): void
    {
        $this->post('campaigns/' . $campaignId . '/contact/' . $contactId . '/remove');
    }

    public function changePoints(int $contactId, int $delta, string $reason = ''): void
    {
        if ($delta === 0) {
            return;
        }

        $op = $delta > 0 ? 'plus' : 'minus';
        $this->post('contacts/' . $contactId . '/points/' . $op . '/' . abs($delta), $reason !== '' ? ['eventName' => $reason, 'actionName' => $reason] : []);
    }

    public function setStage(int $contactId, int $stageId): void
    {
        $this->post('stages/' . $stageId . '/contact/' . $contactId . '/add');
    }

    public function addDoNotContact(int $contactId, string $reason = 'Joomla', string $channel = 'email'): void
    {
        $this->post('contacts/' . $contactId . '/dnc/' . $channel . '/add', ['reason' => 3, 'comments' => $reason]);
    }

    public function removeDoNotContact(int $contactId, string $channel = 'email'): void
    {
        $this->post('contacts/' . $contactId . '/dnc/' . $channel . '/remove');
    }

    public function addNote(int $contactId, string $text, string $type = 'general'): void
    {
        $this->post('notes/new', ['lead' => $contactId, 'text' => $text, 'type' => $type]);
    }

    /**
     * Sends a Mautic email (template or segment email of type "template") to one contact.
     */
    public function sendEmailToContact(int $emailId, int $contactId, array $tokens = []): void
    {
        $this->post('emails/' . $emailId . '/contact/' . $contactId . '/send', $tokens ? ['tokens' => $tokens] : []);
    }

    /**
     * Connection test: returns number of contacts.
     */
    public function test(): array
    {
        $json = $this->get('contacts', ['limit' => 1, 'minimal' => 'true']);

        return ['ok' => true, 'contacts' => (int) ($json['total'] ?? 0)];
    }
}
