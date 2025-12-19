<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\ValidationService;
use Drupal\user_authentication_api\Services\Msg91OtpService;
use Drupal\user_authentication_api\Services\RateLimitService;
use Drupal\user_authentication_api\Services\TurnstileService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for user registration (Send OTP).
 *
 * @RestResource(
 *   id = "user_registration",
 *   label = @Translation("User Registration"),
 *   uri_paths = {
 *     "create" = "/api/register/start"
 *   }
 * )
 */
class UserRegistrationResource extends ResourceBase {

  /**
   * OTP expiration time in seconds (10 minutes).
   */
  const OTP_EXPIRATION = 600;

  /**
   * Maximum resend attempts.
   */
  const MAX_RESEND_ATTEMPTS = 3;

  /**
   * The key-value factory.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected KeyValueFactoryInterface $keyValueFactory;

  /**
   * The validation service.
   *
   * @var \Drupal\user_authentication_api\Services\ValidationService
   */
  protected ValidationService $validationService;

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
   * The Turnstile service.
   *
   * @var \Drupal\user_authentication_api\Services\TurnstileService
   */
  protected TurnstileService $turnstileService;

  /**
   * Constructs a UserRegistrationResource object.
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
   * @param \Drupal\user_authentication_api\Services\ValidationService $validation_service
   *   The validation service.
   * @param \Drupal\user_authentication_api\Services\Msg91OtpService $msg91_otp_service
   *   The MSG91 OTP service.
   * @param \Drupal\user_authentication_api\Services\RateLimitService $rate_limit_service
   *   The rate limit service.
   * @param \Drupal\user_authentication_api\Services\TurnstileService $turnstile_service
   *   The Turnstile service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    KeyValueFactoryInterface $key_value_factory,
    ValidationService $validation_service,
    Msg91OtpService $msg91_otp_service,
    RateLimitService $rate_limit_service,
    TurnstileService $turnstile_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->keyValueFactory = $key_value_factory;
    $this->validationService = $validation_service;
    $this->msg91OtpService = $msg91_otp_service;
    $this->rateLimitService = $rate_limit_service;
    $this->turnstileService = $turnstile_service;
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
      $container->get('user_authentication_api.validation'),
      $container->get('user_authentication_api.msg91_otp'),
      $container->get('user_authentication_api.rate_limit'),
      $container->get('user_authentication_api.turnstile'),
    );
  }

  /**
   * Responds to POST requests to initiate registration.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response.
   */
  public function post(Request $request): ResourceResponse {
    $data = Json::decode($request->getContent());
    // Get real client IP, considering proxy headers from Next.js.
    $ip = $request->headers->get('X-Forwarded-For')
      ?? $request->headers->get('X-Real-IP')
      ?? $request->getClientIp();

    // If X-Forwarded-For contains multiple IPs, get the first one (client IP)
    if (str_contains($ip, ',')) {
      $ip = trim(explode(',', $ip)[0]);
    }

    // 1. Extract and sanitize fields.
    $first_name = trim($data['first_name'] ?? '');
    $last_name = trim($data['last_name'] ?? '');
    $email = trim($data['email'] ?? '');
    $phone = $this->validationService->sanitizePhone($data['phone'] ?? '');
    $dob = trim($data['dob'] ?? '');
    $gender = !empty($data['gender']) ? strtolower(trim($data['gender'])) : '';
    // $turnstile_token = trim($data['turnstile_token'] ?? '');

    // 2. Validate Turnstile token (CRITICAL for security).
    // if (empty($turnstile_token)) {
    //   $this->logger->warning('Registration attempt without Turnstile token from IP @ip', ['@ip' => $ip]);
    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'missing_turnstile_token',
    //     'message' => 'Security verification is required.',
    //   ], 400);
    // }

    // $turnstile_result = $this->turnstileService->verify($turnstile_token, $ip);
    // if (!$turnstile_result['success']) {
    //   $this->logger->warning('Failed Turnstile verification from IP @ip', ['@ip' => $ip]);
    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'turnstile_verification_failed',
    //     'message' => $turnstile_result['error'] ?? 'Security verification failed. Please try again.',
    //   ], 403);
    // }

    // 3. Rate limiting - check phone and IP (Defense against abuse).
    $phone_limit = $this->rateLimitService->checkAndRecord(
      'registration:phone:' . $phone,
      3, // max 3 attempts
      300 // within 5 minutes
    );

    if (!$phone_limit['allowed']) {
      $this->logger->warning('Rate limit exceeded for phone @phone', ['@phone' => $phone]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many registration attempts for this phone number. Please try again in ' . $phone_limit['reset_time'] . ' seconds.',
        'reset_in_seconds' => $phone_limit['reset_time'],
      ], 429);
    }

    $ip_limit = $this->rateLimitService->checkAndRecord(
      'registration:ip:' . $ip,
      10, // max 10 attempts
      3600 // within 1 hour
    );

    if (!$ip_limit['allowed']) {
      $this->logger->warning('Rate limit exceeded for IP @ip', ['@ip' => $ip]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many registration attempts from your network. Please try again later.',
        'reset_in_seconds' => $ip_limit['reset_time'],
      ], 429);
    }

    // 4. Validate registration data.
    $validation_errors = $this->validationService->validateRegistration([
      'first_name' => $first_name,
      'last_name' => $last_name,
      'phone' => $phone,
      'email' => $email,
      'dob' => $dob,
      'gender' => $gender,
    ]);

    if (!empty($validation_errors)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'validation_failed',
        'errors' => $validation_errors,
      ], 400);
    }

    // 5. Check if phone already exists (no duplicate registrations).
    if ($this->validationService->phoneExists($phone)) {
      $this->logger->info('Registration attempt with existing phone @phone', ['@phone' => $phone]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'phone_exists',
        'message' => 'This phone number is already registered. Please login instead.',
      ], 400);
    }

    // 6. Send OTP via MSG91.
    // COMMENTED FOR TESTING - USING DUMMY OTP 123456
    // Uncomment below when MSG91 is configured
    // $otp_result = $this->msg91OtpService->sendOtp($phone);

    // if (!$otp_result['success']) {
    //   $this->logger->error('Failed to send OTP to @phone: @error', [
    //     '@phone' => $phone,
    //     '@error' => $otp_result['error'] ?? 'Unknown error',
    //   ]);

    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'otp_send_failed',
    //     'message' => $otp_result['error'] ?? 'Failed to send OTP. Please try again.',
    //   ], 500);
    // }

    // DUMMY OTP SEND - For testing only
    // In production, the actual OTP will be sent via MSG91
    $otp_result = [
      'success' => TRUE,
      'request_id' => 'DUMMY_' . bin2hex(random_bytes(8)),
      'message' => 'OTP sent successfully (TESTING MODE - Use OTP: 123456)',
    ];
    $this->logger->info('TESTING MODE: Dummy OTP (123456) for phone @phone', ['@phone' => $phone]);

    // 7. Store registration data temporarily in key-value store.
    // No user creation until OTP is verified (security best practice).
    $kv = $this->keyValueFactory->get('user_registration_pending');
    $kv->set($phone, [
      'first_name' => $first_name,
      'last_name' => $last_name,
      'email' => $email,
      'phone' => $phone,
      'dob' => $dob,
      'gender' => $gender,
      'otp_sent_at' => time(),
      'verify_attempts' => 0,
      'resend_count' => 0,
      'expires' => time() + self::OTP_EXPIRATION,
      'ip' => $ip,
      'request_id' => $otp_result['request_id'] ?? NULL,
    ]);

    $this->logger->info('Registration OTP sent to phone @phone', ['@phone' => $phone]);

    return new ResourceResponse([
      'success' => TRUE,
      'message' => 'OTP sent successfully. Please verify to complete registration. (TESTING MODE - Use OTP: 123456)',
      'phone' => $phone,
      'expires_in_seconds' => self::OTP_EXPIRATION,
      'testing_mode' => TRUE,
      'testing_otp' => '123456',
    ], 200);
  }

}
