<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Services;

use Drupal\Core\Config\ConfigFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Service for Cloudflare Turnstile verification.
 */
class TurnstileService {

  /**
   * Turnstile API URL.
   */
  const API_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

  /**
   * Get Turnstile secret key from environment or config.
   *
   * @return string|null
   *   The secret key or NULL if not found.
   */
  protected function getSecretKey(): ?string {
    // Check environment variable first (production best practice).
    $secret = getenv('TURNSTILE_SECRET_KEY');
    if ($secret !== FALSE && !empty($secret)) {
      return $secret;
    }

    // Fallback to database config.
    $config = $this->configFactory->get('user_authentication_api.settings');
    return $config->get('turnstile_secret_key');
  }

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected ConfigFactoryInterface $configFactory;

  /**
   * The HTTP client.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected ClientInterface $httpClient;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * Constructs a TurnstileService object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \GuzzleHttp\ClientInterface $http_client
   *   The HTTP client.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    ClientInterface $http_client,
    LoggerInterface $logger,
  ) {
    $this->configFactory = $config_factory;
    $this->httpClient = $http_client;
    $this->logger = $logger;
  }

  /**
   * Verify Turnstile token.
   *
   * @param string $token
   *   The Turnstile response token.
   * @param string $ip
   *   The client IP address.
   *
   * @return array
   *   Response array with 'success' boolean and optional 'message'.
   */
  public function verify(string $token, string $ip): array {
    $secret = $this->getSecretKey();

    if (empty($secret)) {
      $this->logger->error('Turnstile secret key not configured. Set TURNSTILE_SECRET_KEY environment variable or configure at /admin/config/services/user-authentication-api');
      return [
        'success' => FALSE,
        'error' => 'Server configuration error. Please contact administrator.',
      ];
    }

    if (empty($token)) {
      return [
        'success' => FALSE,
        'error' => 'Turnstile token is required.',
      ];
    }

    try {
      $response = $this->httpClient->request('POST', self::API_URL, [
        'form_params' => [
          'secret' => $secret,
          'response' => $token,
          'remoteip' => $ip,
        ],
        'timeout' => 10,
      ]);

      $body = json_decode($response->getBody()->getContents(), TRUE);

      if (!empty($body['success'])) {
        $this->logger->info('Turnstile verification successful for IP @ip', ['@ip' => $ip]);
        return [
          'success' => TRUE,
          'challenge_ts' => $body['challenge_ts'] ?? NULL,
          'hostname' => $body['hostname'] ?? NULL,
        ];
      }

      $error_codes = $body['error-codes'] ?? ['unknown-error'];
      $this->logger->warning('Turnstile verification failed for IP @ip. Errors: @errors', [
        '@ip' => $ip,
        '@errors' => implode(', ', $error_codes),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Turnstile verification failed. Please try again.',
        'error_codes' => $error_codes,
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('Turnstile API connection error: @error', [
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to verify Turnstile. Please try again.',
      ];
    }
    catch (\Exception $e) {
      $this->logger->error('Unexpected Turnstile verification error: @error', [
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'An unexpected error occurred. Please try again.',
      ];
    }
  }

}
