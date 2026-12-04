<?php

declare(strict_types=1);

namespace NITSAN\NsT3AL\Service;

use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use Psr\Log\LoggerAwareTrait;
use TYPO3\CMS\Extbase\Utility\LocalizationUtility;

/**
 * Shared failure handling of the AI translation providers: every error is logged and returned as
 * the provider status array, so callers never see an exception (timeouts, 4xx/5xx, TypeErrors).
 */
trait ProviderErrorTrait
{
    use LoggerAwareTrait;

    /** @var array<string, string> Extension setting => host of its rejected API URL, until logged */
    private array $rejectedApiUrlHosts = [];

    /**
     * "retryLater" marks outages (network error, rate limit, 5xx) after which further batches would fail the same way.
     *
     * @return array{status: string, message: string, retryLater: bool}
     */
    protected function providerFailure(\Throwable $exception): array
    {
        $statusCode = $exception instanceof BadResponseException ? $exception->getResponse()->getStatusCode() : null;
        $this->logger?->error('Translation provider request failed', [
            'provider' => static::class,
            'status' => $statusCode,
            'exception' => $exception::class . ': ' . $exception->getMessage(),
        ]);

        $message = match (true) {
            $exception instanceof ConnectException => $this->translateProviderLabel('translation.provider.unreachable'),
            $statusCode !== null => $this->httpStatusMessage($statusCode),
            default => '',
        };
        return [
            'status' => 'false',
            'message' => $message !== '' ? $message : $this->getProviderErrorMessage(),
            'retryLater' => $exception instanceof ConnectException || $this->isRetryLaterStatus($statusCode),
        ];
    }

    /**
     * Same result as providerFailure() for providers that read error responses themselves (http_errors off).
     *
     * @return array{status: string, message: string, retryLater: bool}
     */
    protected function providerHttpFailure(int $statusCode, string $detail): array
    {
        $this->logger?->error('Translation provider request failed', [
            'provider' => static::class,
            'status' => $statusCode,
            'detail' => $detail,
        ]);
        $message = $this->httpStatusMessage($statusCode);
        return [
            'status' => 'false',
            'message' => $message !== '' ? $message : $this->getProviderErrorMessage(),
            'retryLater' => $this->isRetryLaterStatus($statusCode),
        ];
    }

    /**
     * Rate limit and server errors: the next batch, sent right away, would fail the same way.
     */
    protected function isRetryLaterStatus(?int $statusCode): bool
    {
        return $statusCode === 429 || ($statusCode ?? 0) >= 500;
    }

    private function httpStatusMessage(int $statusCode): string
    {
        $label = $statusCode >= 500 ? 'translation.provider.server_error' : 'translation.provider.rejected';
        return sprintf($this->translateProviderLabel($label), $statusCode);
    }

    protected function getProviderErrorMessage(): string
    {
        return $this->translateProviderLabel('translation.generation.error') ?: 'Translation request failed.';
    }

    protected function translateProviderLabel(string $id): string
    {
        return (string)(LocalizationUtility::translate($id, 'ns_t3al') ?? '');
    }

    /**
     * Empty or disallowed outbound URLs fall back to the provider default (SSRF hardening).
     * A disallowed URL is remembered and logged by logRejectedApiUrls() once the logger is available.
     *
     * @param list<string> $allowedHostPatterns Exact host or "*.example.com"
     */
    protected function resolveAllowedHttpsUrl(string $url, string $default, array $allowedHostPatterns, string $setting): string
    {
        $url = trim($url);
        if ($url === '') {
            return $default;
        }
        if (self::isAllowedHttpsUrl($url, $allowedHostPatterns)) {
            return $url;
        }
        $this->rememberRejectedApiUrl($setting, $url);
        return $default;
    }

    protected function rememberRejectedApiUrl(string $setting, string $url): void
    {
        $this->rejectedApiUrlHosts[$setting] = (string)parse_url($url, PHP_URL_HOST);
    }

    /**
     * Logs the setting name and host only, never the full URL (it may carry credentials).
     */
    protected function logRejectedApiUrls(): void
    {
        foreach ($this->rejectedApiUrlHosts as $setting => $host) {
            $this->logger?->warning('Configured API URL is not allowed, using the default endpoint', [
                'setting' => $setting,
                'host' => $host,
            ]);
        }
        $this->rejectedApiUrlHosts = [];
    }

    /**
     * @param list<string> $allowedHostPatterns
     */
    protected static function isAllowedHttpsUrl(string $url, array $allowedHostPatterns): bool
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            return false;
        }
        if (($parts['scheme'] ?? '') !== 'https') {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && (int)$parts['port'] !== 443) {
            return false;
        }

        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }

        foreach ($allowedHostPatterns as $pattern) {
            $pattern = strtolower($pattern);
            if (str_starts_with($pattern, '*.')) {
                $suffix = substr($pattern, 1);
                if ($suffix !== '' && str_ends_with($host, $suffix) && $host !== ltrim($suffix, '.')) {
                    return true;
                }
                continue;
            }
            if ($host === $pattern) {
                return true;
            }
        }

        return false;
    }
}
