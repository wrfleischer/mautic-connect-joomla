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

class MauticException extends \RuntimeException
{
    /** @var array<mixed> */
    private array $response = [];

    public static function fromResponse(int $status, array $body, string $context = ''): self
    {
        $message = '';

        if (isset($body['errors']) && \is_array($body['errors'])) {
            $parts = [];

            foreach ($body['errors'] as $error) {
                if (\is_array($error)) {
                    $parts[] = trim(($error['message'] ?? '') . (isset($error['details']) ? ' ' . json_encode($error['details']) : ''));
                } else {
                    $parts[] = (string) $error;
                }
            }

            $message = implode('; ', array_filter($parts));
        } elseif (isset($body['error_description'])) {
            $message = (string) $body['error_description'];
        } elseif (isset($body['error'])) {
            $message = \is_string($body['error']) ? $body['error'] : json_encode($body['error']);
        }

        if ($message === '') {
            $message = 'HTTP ' . $status;
        }

        $e           = new self(trim($context . ' ' . $message), $status);
        $e->response = $body;

        return $e;
    }

    public function getResponse(): array
    {
        return $this->response;
    }
}
