<?php declare(strict_types=1);

namespace Wexo\AltaPay\Service;

use GuzzleHttp\Client;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Builds the AltaPay API client from the plugin configuration of a sales channel.
 */
class AltaPayClientFactory
{
    public function __construct(
        private readonly SystemConfigService $systemConfigService
    ) {
    }

    public function create(?string $salesChannelId): Client
    {
        $paymentEnvironment = (string) $this->systemConfigService->get('WexoAltaPay.config.paymentEnvironment', $salesChannelId);
        $shopName = (string) $this->systemConfigService->get('WexoAltaPay.config.shopName', $salesChannelId);
        $gatewayUrl = (string) $this->systemConfigService->get('WexoAltaPay.config.gatewayUrl', $salesChannelId);
        $username = $this->systemConfigService->get('WexoAltaPay.config.username', $salesChannelId);
        $password = $this->systemConfigService->get('WexoAltaPay.config.password', $salesChannelId);

        // Default behavior: expand $PLACEHOLDER$ with shopName.
        // Override behavior: if a Gateway URL is configured, it overrides the shopName.
        // The merchant/API/ path is appended automatically.
        if (!empty($gatewayUrl)) {
            $gatewayUrl = trim($gatewayUrl);
            if (preg_match('#^http://#i', $gatewayUrl)) {
                $gatewayUrl = 'https://' . substr($gatewayUrl, 7);
            } elseif (!preg_match('#^https://#i', $gatewayUrl)) {
                $gatewayUrl = 'https://' . ltrim($gatewayUrl, '/');
            }
            $baseUri = rtrim($gatewayUrl, '/') . '/merchant/API/';
        } else {
            $baseUri = str_replace('$PLACEHOLDER$', $shopName, $paymentEnvironment);
        }

        return new Client([
            'base_uri' => $baseUri,
            'auth' => [
                $username,
                $password
            ]
        ]);
    }
}
