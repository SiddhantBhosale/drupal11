<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\Msg91OtpService;
use Drupal\user_authentication_api\Services\RateLimitService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for OTP resend.
 *
 * @RestResource(
 *   id = "otp_resend",
 *   label = @Translation("OTP Resend"),
 *   uri_paths = {
 *     "create" = "/api/register/resend"
 *   }
 * )
 */
class OtpResendResource extends ResourceBase {

  /**
   * Maximum OTP resend attempts.
   */
  const MAX_RESEND_ATTEMPTS = 3;

  /**
   * Minimum time between resend requests (seconds).
   */
  const RESEND_COOLDOWN = 60;

  /**
   * The key-value factory.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected KeyValueFactoryInterface $keyValueFactory;

  /**
   * The MSG91 OTP service.
   *
   * @var \Drupal\user_authentication_api\Services\Msg91OtpService
   */
  protected Msg91OtpService $msg91OtpService;

  /**
   * The rate limit service.
   *
   * @var \Drupal\user_authentication_api\Services\RateLimitService
   */
  protected RateLimitService $rateLimitService;

  /**
   * Constructs an OtpResendResource object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param array $plugin_definition
   *   The plugin implementation definition.
   * @param array $serializer_formats
   *   The available serialization formats.
   * @param \Psr\Log\LoggerInterface $logger
   *   A logger instance.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $key_value_factory
   *   The key-value factory.
   * @param \Drupal\user_authentication_api\Services\Msg91OtpService $msg91_otp_service
   *   The MSG91 OTP service.
   * @param \Drupal\user_authentication_api\Services\RateLimitService $rate_limit_service
   *   The rate limit service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    KeyValueFactoryInterface $key_value_factory,
    Msg91OtpService $msg91_otp_service,
    RateLimitService $rate_limit_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->keyValueFactory = $key_value_factory;
    $this->msg91OtpService = $msg91_otp_service;
    $this->rateLimitService = $rate_limit_service;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->getParameter('serializer.formats'),
      $container->get('logger.factory')->get('user_authentication_api'),
      $container->get('keyvalue'),
      $container->get('user_authentication_api.msg91_otp'),
      $container->get('user_authentication_api.rate_limit'),
    );
  }

  /**
   * Responds to POST requests to resend OTP.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response.
   */
  public function post(Request $request): ResourceResponse {
    $data = Json::decode($request->getContent());

    $phone = trim($data['phone'] ?? '');
    $type = trim($data['type'] ?? 'text'); // 'text' or 'voice'

    // 1. Validate input.
    if (empty($phone)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'phone_required',
        'message' => 'Phone number is required.',
      ], 400);
    }

    // 2. Get registration data from key-value store.
    $kv = $this->keyValueFactory->get('user_registration_otp');
    $registration_data = $kv->get($phone);

    if (!$registration_data) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'session_not_found',
        'message' => 'No active registration found. Please start registration again.',
      ], 400);
    }

    // 3. Check expiration.
    if (time() > $registration_data['expires']) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'session_expired',
        'message' => 'Registration session expired. Please start registration again.',
      ], 400);
    }

    // 4. Check resend cooldown.
    $time_since_last_otp = time() - $registration_data['otp_sent_at'];
    if ($time_since_last_otp < self::RESEND_COOLDOWN) {
      $wait_time = self::RESEND_COOLDOWN - $time_since_last_otp;
      
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'resend_cooldown',
        'message' => "Please wait {$wait_time} seconds before requesting another OTP.",
        'wait_time' => $wait_time,
      ], 429);
    }

    // 5. Check max resend attempts.
    if ($registration_data['resend_count'] >= self::MAX_RESEND_ATTEMPTS) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'max_resend_exceeded',
        'message' => 'Maximum OTP resend attempts exceeded. Please start registration again.',
      ], 400);
    }

    // 6. Rate limiting - prevent abuse.
    $rate_limit = $this->rateLimitService->checkAndRecord(
      'resend:' . $phone,
      5, // max 5 resend requests
      3600 // within 1 hour
    );

    if (!$rate_limit['allowed']) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many resend requests. Please try again later.',
        'reset_time' => $rate_limit['reset_time'],
      ], 429);
    }

    // 7. Resend OTP via MSG91.
    $resend_result = $this->msg91OtpService->resendOtp($phone, $type);

    if (!$resend_result['success']) {
      $this->logger->error('Failed to resend OTP to @phone via @type: @error', [
        '@phone' => $phone,
        '@type' => $type,
        '@error' => $resend_result['error'] ?? 'Unknown error',
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'resend_failed',
        'message' => $resend_result['error'] ?? 'Failed to resend OTP. Please try again.',
      ], 500);
    }

    // 8. Update registration data.
    $registration_data['resend_count']++;
    $registration_data['otp_sent_at'] = time();
    $kv->set($phone, $registration_data);

    $remaining_resends = self::MAX_RESEND_ATTEMPTS - $registration_data['resend_count'];

    $this->logger->info('OTP resent to @phone via @type. Resend count: @count/@max', [
      '@phone' => $phone,
      '@type' => $type,
      '@count' => $registration_data['resend_count'],
      '@max' => self::MAX_RESEND_ATTEMPTS,
    ]);

    return new ResourceResponse([
      'success' => TRUE,
      'message' => 'OTP resent successfully.',
      'type' => $type,
      'remaining_resends' => $remaining_resends,
      'expires_in' => $registration_data['expires'] - time(),
    ], 200);
  }

}
