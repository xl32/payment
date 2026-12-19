<?php

declare(strict_types=1);

namespace CodeIT\Payment\Gateway\PayPal;

use CodeIT\Payment\Gateway\Exception\NotConfigured;
use PayPal\Auth\OAuthTokenCredential;
use PayPal\Rest\ApiContext;

/**
 * PayPal REST credentials (needs paypal/rest-api-sdk-php).
 *
 * Config: ['clientId' => ..., 'clientSecret' => ..., 'mode' => 'sandbox'|'live',
 * 'logFile' => optional SDK log path].
 */
class Auth
{
    protected array $config = [];
    private ?ApiContext $apiContext = null;

    public function setConfig(array $config): static
    {
        $this->config = $config;
        $this->apiContext = null;

        return $this;
    }

    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @throws NotConfigured
     */
    public function getApiContext(): ApiContext
    {
        if (empty($this->config['clientId']) || empty($this->config['clientSecret'])) {
            throw new NotConfigured('No PayPal API details configured');
        }

        if (!$this->apiContext) {
            $this->apiContext = new ApiContext(
                new OAuthTokenCredential($this->config['clientId'], $this->config['clientSecret'])
            );
            $logFile = $this->config['logFile'] ?? null;
            $this->apiContext->setConfig([
                'mode' => $this->config['mode'] ?? 'sandbox',
                'log.LogEnabled' => \is_string($logFile),
                'log.FileName' => $logFile ?? '',
                'log.LogLevel' => 'INFO',
                'validation.level' => 'log',
                'cache.enabled' => false,
            ]);
        }

        return $this->apiContext;
    }
}
