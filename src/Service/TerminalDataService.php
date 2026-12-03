<?php declare(strict_types=1);

namespace Wexo\AltaPay\Service;

use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use SimpleXMLElement;
use Wexo\AltaPay\Service\Exception\AltaPayException;

/**
 * Terminal data synced from AltaPay (primary method, wallets, schemes) and kept in system config.
 */
class TerminalDataService
{
    public const GOOGLE_PAY_IDENTIFIER = 'GooglePay';

    /** Hidden system config key holding the synced terminal data. */
    private const CONFIG_KEY       = 'WexoAltaPay.terminalData';
    private const REFRESH_INTERVAL = 600;
    private const MAX_AGE          = 86400;

    /** @var array<string, array> */
    private array $terminalsCache = [];

    public function __construct(
        private readonly SystemConfigService $systemConfigService,
        private readonly LoggerInterface $logger,
        private readonly AltaPayClientFactory $clientFactory
    ) {
    }

    /**
     * Wallet config of a terminal from the synced AltaPay terminal data.
     *
     * @return array{environment: string, merchantId: string, merchantName: string, schemes: string[]}
     */
    public function getTerminalWalletConfig(string $salesChannelId, string $terminalName, string $identifier): array
    {
        $terminal = $this->loadTerminals($salesChannelId, $terminalName)[$terminalName] ?? null;
        if ($terminal === null) {
            throw new AltaPayException('Terminal not found at AltaPay: ' . $terminalName);
        }

        return ($terminal['wallets'][strtolower($identifier)] ?? ['environment' => '', 'merchantId' => '', 'merchantName' => ''])
            + ['schemes' => $terminal['schemes']];
    }

    /**
     * Whether the terminal's primary method at AltaPay is Google Pay.
     */
    public function isGooglePayTerminal(string $salesChannelId, string $terminalName): bool
    {
        $terminal = null;
        if ($terminalName !== '') {
            try {
                $terminal = $this->loadTerminals($salesChannelId, $terminalName)[$terminalName] ?? null;
            } catch (\Throwable $e) {
                $this->logger->warning('AltaPay getTerminals failed: ' . $e->getMessage());
            }
        }

        if ($terminal === null) {
            return false;
        }

        // Primary method decides; the wallet entry is only a fallback when none is reported.
        return $terminal['primary'] !== ''
            ? strcasecmp($terminal['primary'], self::GOOGLE_PAY_IDENTIFIER) === 0
            : isset($terminal['wallets'][strtolower(self::GOOGLE_PAY_IDENTIFIER)]);
    }

    /**
     * Terminal data keyed by title, read from the stored copy and refreshed when missing or old.
     *
     * @return array<string, array{primary: string, wallets: array, schemes: string[]}>
     */
    private function loadTerminals(string $salesChannelId, ?string $terminalName = null): array
    {
        $key = $salesChannelId;
        if (isset($this->terminalsCache[$key])) {
            return $this->terminalsCache[$key];
        }

        $stored    = $this->systemConfigService->get(self::CONFIG_KEY, $salesChannelId);
        $terminals = (($stored['v'] ?? 1) === 2 && is_array($stored['terminals'] ?? null)) ? $stored['terminals'] : null;
        $fetchedAt   = (int)($stored['fetchedAt'] ?? 0);
        $attemptedAt = (int)($stored['attemptedAt'] ?? $fetchedAt);

        // Refresh at most once per interval, so a failing gateway is not called on every request.
        $mayRetry = time() - $attemptedAt > self::REFRESH_INTERVAL;
        $stale    = $terminals === null
            || ($mayRetry && (
                ($terminalName !== null && !isset($terminals[$terminalName]))
                || time() - $fetchedAt > self::MAX_AGE
            ));

        if ($stale) {
            try {
                $terminals = $this->refreshTerminalData($salesChannelId);
            } catch (\Throwable $e) {
                // Keep the last known data and remember the attempt.
                $this->logger->warning('AltaPay getTerminals failed: ' . $e->getMessage());
                $terminals ??= [];
                $this->systemConfigService->set(
                    self::CONFIG_KEY,
                    ['v' => 2, 'fetchedAt' => $fetchedAt, 'attemptedAt' => time(), 'terminals' => $terminals],
                    $salesChannelId
                );
            }
        }

        return $this->terminalsCache[$key] = $terminals;
    }

    /**
     * First child with the given name, ignoring case.
     */
    private function xmlChild(SimpleXMLElement $node, string $name): ?SimpleXMLElement
    {
        foreach ($node->children() as $child) {
            if (strcasecmp($child->getName(), $name) === 0) {
                return $child;
            }
        }

        return null;
    }

    private function xmlText(SimpleXMLElement $node, string $name): string
    {
        $child = $this->xmlChild($node, $name);

        return $child === null ? '' : trim((string)$child);
    }

    /**
     * Fetch the terminals from AltaPay and store them in hidden system config.
     *
     * @return array<string, array{primary: string, wallets: array, schemes: string[]}>
     * @throws GuzzleException
     */
    public function refreshTerminalData(?string $salesChannelId = null): array
    {
        $response = $this->clientFactory->create($salesChannelId)->request('GET', 'getTerminals', ['timeout' => 5, 'connect_timeout' => 3]);
        $xml      = new SimpleXMLElement($response->getBody()->getContents());

        $terminals = [];
        foreach ($xml->Body->Terminals->Terminal ?? [] as $terminal) {
            $primary = $terminal->PrimaryMethod ?? null;
            $entry   = [
                'primary' => $primary ? $this->xmlText($primary, 'Identifier') : '',
                'wallets' => [],
                'schemes' => [],
            ];

            $configs = $this->xmlChild($terminal, 'MethodConfigurations');
            foreach ($configs ? $configs->children() : [] as $methodConfig) {
                $identifier = strtolower($this->xmlText($methodConfig, 'identifier'));
                if ($identifier !== '') {
                    $entry['wallets'][$identifier] = [
                        'environment'  => $this->xmlText($methodConfig, 'WalletEnvironment'),
                        'merchantId'   => $this->xmlText($methodConfig, 'MerchantId'),
                        'merchantName' => $this->xmlText($methodConfig, 'MerchantName'),
                    ];
                }
            }

            $schemes = $this->xmlChild($terminal, 'Schemes');
            foreach ($schemes ? $schemes->children() : [] as $scheme) {
                $code = (string)($scheme['code'] ?? '') ?: $this->xmlText($scheme, 'code');
                if ($code !== '') {
                    $entry['schemes'][] = $code;
                }
            }

            $terminals[$this->xmlText($terminal, 'Title')] = $entry;
        }

        $this->systemConfigService->set(
            self::CONFIG_KEY,
            ['v' => 2, 'fetchedAt' => time(), 'attemptedAt' => time(), 'terminals' => $terminals],
            $salesChannelId
        );
        $this->terminalsCache = [];

        return $terminals;
    }
}
