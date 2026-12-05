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
        private bool $testMode = false
    ) {
    }

    public function handle(string $method, string $requestUri, string $rawBody, string $contentType, string $signature): CallbackResult
    {
        if (!CallbackVerifier::verify($method, $requestUri, $rawBody, $signature, $this->publicKeyPem, $this->trustedOrigin)) {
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
}
