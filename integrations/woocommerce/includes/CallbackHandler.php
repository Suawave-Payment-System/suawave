<?php

declare(strict_types=1);

namespace Suawave;

if (!defined('ABSPATH')) {
    exit;
}

final class CallbackHandler
{
    public function __construct(
        private string $publicKeyPem,
        private string $trustedOrigin,
        private CallbackProcessor $processor,
        private bool $testMode = false,
        private ?CallbackKeys $keys = null,
        private ?\Closure $originsFor = null
    ) {
    }

    public function handle(string $method, string $requestUri, string $rawBody, string $contentType, string $signature): CallbackResult
    {
        if (!$this->verified($method, $requestUri, $rawBody, $signature)) {
            return CallbackResult::rejected(401, 'invalid signature');
        }
        $query = CallbackParser::parseQuery($requestUri);
        $fields = $method === 'GET' ? $query : CallbackParser::parseBody($contentType, $rawBody);
        if ($query === null || $fields === null) {
            return CallbackResult::rejected(400, 'unreadable callback');
        }
        $testCallback = ($fields['livemode'] ?? null) === '0';
        if ($testCallback !== $this->testMode) {
            return CallbackResult::rejected(403, $this->testMode ? 'live callback refused in test mode' : 'test callback refused in live mode');
        }
        return $this->processor->process($query, $fields);
    }

    private function verified(string $method, string $requestUri, string $rawBody, string $signature): bool
    {
        $origins = $this->origins($method, $requestUri);
        if (self::verifiesWithAny($method, $requestUri, $rawBody, $signature, $this->publicKeyPem, $origins)) {
            return true;
        }
        if ($this->keys === null || $signature === '') {
            return false;
        }
        $candidate = $this->keys->candidate();
        if ($candidate === '' || !self::verifiesWithAny($method, $requestUri, $rawBody, $signature, $candidate, $origins)) {
            return false;
        }
        $this->keys->pin($candidate);
        return true;
    }

    private function origins(string $method, string $requestUri): array
    {
        $origins = [];
        if ($method === 'GET' && $this->originsFor !== null) {
            $query = CallbackParser::parseQuery($requestUri);
            if ($query !== null) {
                $origins = ($this->originsFor)($query);
            }
        }
        $origins[] = $this->trustedOrigin;
        $clean = [];
        foreach ($origins as $origin) {
            $origin = is_string($origin) ? rtrim($origin, '/') : '';
            if ($origin !== '' && !in_array($origin, $clean, true)) {
                $clean[] = $origin;
            }
        }
        return $clean === [] ? [''] : $clean;
    }

    private static function verifiesWithAny(string $method, string $requestUri, string $rawBody, string $signature, string $pem, array $origins): bool
    {
        foreach ($origins as $origin) {
            if (CallbackVerifier::verify($method, $requestUri, $rawBody, $signature, $pem, $origin)) {
                return true;
            }
        }
        return false;
    }
}
