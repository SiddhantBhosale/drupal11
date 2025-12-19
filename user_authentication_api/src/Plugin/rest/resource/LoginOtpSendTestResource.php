<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\RateLimitService;
use Drupal\user_authentication_api\Services\TurnstileService;
use Drupal\user_authentication_api\Services\ValidationService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for login OTP send - Test mode.
 *
 * This test resource DOES NOT call external SMS providers. It stores a fixed
 * test OTP ("123456") in the key-value session to be used by the test verify
 * endpoint.
 *
 * @RestResource(
 *   id = "login_otp_send_test",
 *   label = @Translation("Login OTP Send (Test)"),
 *   uri_paths = {
 *     "create" = "/api/login/start-test"
 *   }
 * )
 */
class LoginOtpSendTestResource extends ResourceBase {

  /**
   * OTP session expiration time in seconds (10 minutes).
   */
  const OTP_EXPIRATION = 600;

  /**
   * Maximum OTP send attempts.
   */
  const MAX_SEND_ATTEMPTS = 5;

  /**
   * Minimum time between OTP requests (seconds) - handles resend cooldown.
   */
  const SEND_COOLDOWN = 60;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The key-value factory.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueFactoryInterface
   */
  protected KeyValueFactoryInterface $keyValueFactory;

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
   * The validation service.
   *
   * @var \Drupal\user_authentication_api\Services\ValidationService
   */
  protected ValidationService $validationService;

  /**
   * Constructs a LoginOtpSendTestResource object.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
    KeyValueFactoryInterface $key_value_factory,
    RateLimitService $rate_limit_service,
    TurnstileService $turnstile_service,
    ValidationService $validation_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->keyValueFactory = $key_value_factory;
    $this->rateLimitService = $rate_limit_service;
    $this->turnstileService = $turnstile_service;
    $this->validationService = $validation_service;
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
      $container->get('entity_type.manager'),
      $container->get('keyvalue'),
      $container->get('user_authentication_api.rate_limit'),
      $container->get('user_authentication_api.turnstile'),
      $container->get('user_authentication_api.validation')
    );
  }

  /**
   * Responds to POST requests to send login OTP (test mode).
   *
   * This endpoint simulates sending by storing a fixed OTP "123456" in the
   * key-value session. Do NOT enable in production.
   */
  public function post(Request $request): ResourceResponse {
    $data = Json::decode($request->getContent());

    // Get real client IP.
    $ip = $request->headers->get('X-Forwarded-For')
      ?? $request->headers->get('X-Real-IP')
      ?? $request->getClientIp();

    if (str_contains((string) $ip, ',')) {
      $ip = trim(explode(',', (string) $ip)[0]);
    }

    $phone = $this->validationService->sanitizePhone($data['phone'] ?? '');
    // $turnstile_token = trim($data['turnstile_token'] ?? '');

    // 1. Validate input.
    if (empty($phone)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'phone_required',
        'message' => 'Phone number is required.',
      ], 400);
    }

    // 2. Validate Turnstile token.
    // if (empty($turnstile_token)) {
    //   $this->logger->warning('Login attempt without Turnstile token from IP @ip', ['@ip' => $ip]);
    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'missing_turnstile_token',
    //     'message' => 'Security verification is required.',
    //   ], 400);
    // }

    // $turnstile_result = $this->turnstileService->verify($turnstile_token, $ip);
    // if (!$turnstile_result['success']) {
    //   $this->logger->warning('Failed Turnstile verification for login from IP @ip', ['@ip' => $ip]);
    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'turnstile_verification_failed',
    //     'message' => $turnstile_result['error'] ?? 'Security verification failed. Please try again.',
    //   ], 403);
    // }

    // 3. Validate phone format.
    // $validation_errors = $this->validationService->validateRegistration(['phone' => $phone]);
    // if (!empty($validation_errors['phone'])) {
    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'invalid_phone',
    //     'message' => $validation_errors['phone'],
    //   ], 400);
    // }

    // 4. Check if user exists.
    $users = $this->entityTypeManager
      ->getStorage('user')
      ->loadByProperties(['name' => $phone]);

    if (empty($users)) {
      $this->logger->info('Login attempt for non-existent phone @phone', ['@phone' => $phone]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'user_not_found',
        'message' => 'No account found with this phone number. Please register first.',
      ], 404);
    }

    $user = reset($users);

    // Check if user is blocked.
    if (!$user->isActive()) {
      $this->logger->warning('Blocked user attempted login: @uid', ['@uid' => $user->id()]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'user_blocked',
        'message' => 'Your account has been blocked. Please contact support.',
      ], 403);
    }

    // 5. Rate limiting.
    $phone_limit = $this->rateLimitService->checkAndRecord(
      'login:phone:' . $phone,
      self::MAX_SEND_ATTEMPTS,
      300 // 5 minutes
    );

    if (!$phone_limit['allowed']) {
      $this->logger->warning('Rate limit exceeded for login phone @phone', ['@phone' => $phone]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many login attempts. Please try again in ' . $phone_limit['reset_time'] . ' seconds.',
        'reset_in_seconds' => $phone_limit['reset_time'],
      ], 429);
    }

    $ip_limit = $this->rateLimitService->checkAndRecord(
      'login:ip:' . $ip,
      10,
      3600 // 1 hour
    );

    if (!$ip_limit['allowed']) {
      $this->logger->warning('Rate limit exceeded for login IP @ip', ['@ip' => $ip]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many login attempts from your network. Please try again later.',
        'reset_in_seconds' => $ip_limit['reset_time'],
      ], 429);
    }

    // 6. Check send cooldown (handles resend).
    $kv = $this->keyValueFactory->get('user_login_otp');
    $login_data = $kv->get($phone);

    if ($login_data && !empty($login_data['otp_sent_at'])) {
      $time_since_last = time() - $login_data['otp_sent_at'];
      if ($time_since_last < self::SEND_COOLDOWN) {
        $wait_time = self::SEND_COOLDOWN - $time_since_last;
        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'send_cooldown',
          'message' => "Please wait {$wait_time} seconds before requesting another OTP.",
          'wait_time' => $wait_time,
        ], 429);
      }
    }

    // 7. Simulate sending OTP (TEST MODE) - fixed OTP "123456".
    $test_otp = '123456';

    // 8. Store login session data in key-value store.
    $send_count = ($login_data['send_count'] ?? 0) + 1;

    $kv->set($phone, [
      'phone' => $phone,
      'otp' => $test_otp,
      'otp_sent_at' => time(),
      'verify_attempts' => 0,
      'send_count' => $send_count,
      'expires' => time() + self::OTP_EXPIRATION,
      'ip' => $ip,
      'uid' => $user->id(),
    ]);

    $this->logger->info('Login OTP (test) stored for phone @phone for user @uid (send count: @count)', [
      '@phone' => $phone,
      '@uid' => $user->id(),
      '@count' => $send_count,
    ]);

    return new ResourceResponse([
      'success' => TRUE,
      'message' => $send_count > 1 ? 'Test OTP resent successfully.' : 'Test OTP stored successfully.',
      'phone' => $phone,
      'expires_in_seconds' => self::OTP_EXPIRATION,
      'is_resend' => $send_count > 1,
      // For test convenience, return the test OTP in the response. Remove in real usage.
      'test_otp' => $test_otp,
    ], 200);
  }

}
