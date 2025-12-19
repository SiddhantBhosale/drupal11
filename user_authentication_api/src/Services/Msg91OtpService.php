<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Services;

use Drupal\Core\Config\ConfigFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;

/**
 * Service for MSG91 OTP operations.
 */
class Msg91OtpService {

  /**
   * MSG91 OTP API base URL.
   */
  const API_BASE_URL = 'https://control.msg91.com/api/v5';

  /**
   * Get MSG91 auth key from environment or config.
   *
   * @return string|null
   *   The auth key or NULL if not found.
   */
  protected function getAuthKey(): ?string {
    // Check environment variable first (production best practice).
    $auth_key = getenv('MSG91_AUTH_KEY');
    if ($auth_key !== FALSE && !empty($auth_key)) {
      return $auth_key;
    }

    // Fallback to database config.
    $config = $this->configFactory->get('user_authentication_api.settings');
    return $config->get('msg91_auth_key');
  }

  /**
   * Get MSG91 template ID from environment or config.
   *
   * @return string|null
   *   The template ID or NULL if not found.
   */
  protected function getTemplateId(): ?string {
    // Check environment variable first.
    $template_id = getenv('MSG91_TEMPLATE_ID');
    if ($template_id !== FALSE && !empty($template_id)) {
      return $template_id;
    }

    // Fallback to database config.
    $config = $this->configFactory->get('user_authentication_api.settings');
    return $config->get('msg91_template_id');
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
   * Constructs a Msg91OtpService object.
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

    // Validate configuration - check env vars first, then config.
    $auth_key = $this->getAuthKey();
    if (empty($auth_key)) {
      throw new \RuntimeException('MSG91 auth_key is not configured. Set MSG91_AUTH_KEY environment variable or configure it at /admin/config/services/user-authentication-api');
    }
  }

  /**
   * Send OTP via MSG91.
   *
   * @param string $phone
   *   The phone number (with +91 prefix).
   * @param string|null $template_id
   *   Optional template ID. If not provided, uses default from config.
   *
   * @return array
   *   Response array with 'success' boolean and 'message' or 'error'.
   */
  public function sendOtp(string $phone, ?string $template_id = NULL): array {
    $auth_key = $this->getAuthKey();
    
    if (!$template_id) {
      $template_id = $this->getTemplateId();
    }

    // Remove +91 prefix for MSG91 API.
    $mobile = str_replace('+91', '', $phone);

    try {
      $url = self::API_BASE_URL . '/otp';
      
      $params = [
        'mobile' => $mobile,
      ];

      // Add template_id if configured.
      if ($template_id) {
        $params['template_id'] = $template_id;
      }

      $response = $this->httpClient->request('POST', $url, [
        'query' => $params,
        'headers' => [
          'authkey' => $auth_key,
          'Content-Type' => 'application/json',
        ],
        'timeout' => 10,
      ]);

      $status_code = $response->getStatusCode();
      $body = json_decode($response->getBody()->getContents(), TRUE);

      if ($status_code === 200 && $body['type'] === 'success') {
        $this->logger->info('MSG91 OTP sent successfully to @phone', ['@phone' => $phone]);
        
        return [
          'success' => TRUE,
          'message' => 'OTP sent successfully',
          'request_id' => $body['request_id'] ?? NULL,
        ];
      }

      $this->logger->error('MSG91 OTP send failed for @phone: @error', [
        '@phone' => $phone,
        '@error' => $body['message'] ?? 'Unknown error',
      ]);

      return [
        'success' => FALSE,
        'error' => $body['message'] ?? 'Failed to send OTP',
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('MSG91 OTP API error for @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to connect to OTP service. Please try again.',
      ];
    }
    catch (\Exception $e) {
      $this->logger->error('Unexpected error sending OTP to @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'An unexpected error occurred. Please try again.',
      ];
    }
  }

  /**
   * Verify OTP via MSG91.
   *
   * @param string $phone
   *   The phone number (with +91 prefix).
   * @param string $otp
   *   The OTP code to verify.
   *
   * @return array
   *   Response array with 'success' boolean and 'message' or 'error'.
   */
  public function verifyOtp(string $phone, string $otp): array {
    $auth_key = $this->getAuthKey();

    // Remove +91 prefix for MSG91 API.
    $mobile = str_replace('+91', '', $phone);

    try {
      // MSG91 OTP verify endpoint: GET with query params
      $url = self::API_BASE_URL . '/otp/verify';
      
      $response = $this->httpClient->request('GET', $url, [
        'query' => [
          'otp' => $otp,
          'mobile' => $mobile,
        ],
        'headers' => [
          'authkey' => $auth_key,
        ],
        'timeout' => 10,
      ]);

      $status_code = $response->getStatusCode();
      $body = json_decode($response->getBody()->getContents(), TRUE);

      if ($status_code === 200 && $body['type'] === 'success') {
        $this->logger->info('MSG91 OTP verified successfully for @phone', ['@phone' => $phone]);
        
        return [
          'success' => TRUE,
          'message' => 'OTP verified successfully',
        ];
      }

      $this->logger->warning('MSG91 OTP verification failed for @phone: @error', [
        '@phone' => $phone,
        '@error' => $body['message'] ?? 'Invalid OTP',
      ]);

      return [
        'success' => FALSE,
        'error' => $body['message'] ?? 'Invalid OTP',
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('MSG91 OTP verify API error for @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to connect to OTP service. Please try again.',
      ];
    }
    catch (\Exception $e) {
      $this->logger->error('Unexpected error verifying OTP for @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'An unexpected error occurred. Please try again.',
      ];
    }
  }

  /**
   * Resend OTP via MSG91.
   *
   * @param string $phone
   *   The phone number (with +91 prefix).
   * @param string $type
   *   Resend type: 'voice' or 'text'. Default is 'text'.
   *
   * @return array
   *   Response array with 'success' boolean and 'message' or 'error'.
   */
  public function resendOtp(string $phone, string $type = 'text'): array {
    $auth_key = $this->getAuthKey();

    // Remove +91 prefix for MSG91 API.
    $mobile = str_replace('+91', '', $phone);

    try {
      // MSG91 OTP retry endpoint: GET with query params
      $url = self::API_BASE_URL . '/otp/retry';
      
      $response = $this->httpClient->request('GET', $url, [
        'query' => [
          'authkey' => $auth_key,
          'retrytype' => $type,
          'mobile' => $mobile,
        ],
        'timeout' => 10,
      ]);

      $status_code = $response->getStatusCode();
      $body = json_decode($response->getBody()->getContents(), TRUE);

      if ($status_code === 200 && $body['type'] === 'success') {
        $this->logger->info('MSG91 OTP resent successfully to @phone via @type', [
          '@phone' => $phone,
          '@type' => $type,
        ]);
        
        return [
          'success' => TRUE,
          'message' => 'OTP resent successfully',
        ];
      }

      $this->logger->error('MSG91 OTP resend failed for @phone: @error', [
        '@phone' => $phone,
        '@error' => $body['message'] ?? 'Unknown error',
      ]);

      return [
        'success' => FALSE,
        'error' => $body['message'] ?? 'Failed to resend OTP',
      ];
    }
    catch (GuzzleException $e) {
      $this->logger->error('MSG91 OTP resend API error for @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'Failed to connect to OTP service. Please try again.',
      ];
    }
    catch (\Exception $e) {
      $this->logger->error('Unexpected error resending OTP to @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return [
        'success' => FALSE,
        'error' => 'An unexpected error occurred. Please try again.',
      ];
    }
  }

}
