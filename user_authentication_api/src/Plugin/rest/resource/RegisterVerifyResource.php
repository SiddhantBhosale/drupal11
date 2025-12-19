<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\Msg91OtpService;
use Drupal\user_authentication_api\Services\RateLimitService;
use Drupal\user_authentication_api\Services\TokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for registration OTP verification.
 *
 * @RestResource(
 *   id = "register_verify_resource",
 *   label = @Translation("Register Verify (OTP Verify)"),
 *   uri_paths = {
 *     "create" = "/api/register/verify"
 *   }
 * )
 */
class RegisterVerifyResource extends ResourceBase {

  /**
   * Maximum OTP verification attempts.
   */
  const MAX_VERIFY_ATTEMPTS = 5;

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
   * The token service.
   *
   * @var \Drupal\user_authentication_api\Services\TokenService
   */
  protected TokenService $tokenService;

  /**
   * Constructs a RegisterVerifyResource object.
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
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $key_value_factory
   *   The key-value factory.
   * @param \Drupal\user_authentication_api\Services\Msg91OtpService $msg91_otp_service
   *   The MSG91 OTP service.
   * @param \Drupal\user_authentication_api\Services\RateLimitService $rate_limit_service
   *   The rate limit service.
   * @param \Drupal\user_authentication_api\Services\TokenService $token_service
   *   The token service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
    KeyValueFactoryInterface $key_value_factory,
    Msg91OtpService $msg91_otp_service,
    RateLimitService $rate_limit_service,
    TokenService $token_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->keyValueFactory = $key_value_factory;
    $this->msg91OtpService = $msg91_otp_service;
    $this->rateLimitService = $rate_limit_service;
    $this->tokenService = $token_service;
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
      $container->get('user_authentication_api.msg91_otp'),
      $container->get('user_authentication_api.rate_limit'),
      $container->get('user_authentication_api.token'),
    );
  }

  /**
   * Responds to POST requests to verify OTP and create user.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response.
   */
  public function post(Request $request): ResourceResponse {
    $data = Json::decode($request->getContent());
    $ip = $request->getClientIp();

    $phone = trim($data['phone'] ?? '');
    $otp = trim($data['otp'] ?? '');

    // 1. Validate input.
    if (empty($phone)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'phone_required',
        'message' => 'Phone number is required.',
      ], 400);
    }

    if (empty($otp)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'otp_required',
        'message' => 'OTP is required.',
      ], 400);
    }

    // 2. Rate limiting for verification attempts.
    $verify_limit = $this->rateLimitService->checkAndRecord(
      'verify:phone:' . $phone,
      5, // max 5 attempts
      300 // within 5 minutes
    );

    if (!$verify_limit['allowed']) {
      $this->logger->warning('OTP verification rate limit exceeded for phone @phone', ['@phone' => $phone]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'rate_limit_exceeded',
        'message' => 'Too many verification attempts. Please try again in ' . $verify_limit['reset_time'] . ' seconds.',
        'reset_in_seconds' => $verify_limit['reset_time'],
      ], 429);
    }

    // 3. Get pending registration data.
    $kv = $this->keyValueFactory->get('user_registration_pending');
    $registration_data = $kv->get($phone);

    if (!$registration_data) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'session_not_found',
        'message' => 'Registration session not found or expired. Please start registration again.',
      ], 400);
    }

    // 4. Check expiration.
    if (time() > $registration_data['expires']) {
      $kv->delete($phone);
      $this->logger->info('Expired registration session for phone @phone', ['@phone' => $phone]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'session_expired',
        'message' => 'Registration session has expired. Please start registration again.',
      ], 400);
    }

    // 5. Check max verification attempts.
    if ($registration_data['verify_attempts'] >= self::MAX_VERIFY_ATTEMPTS) {
      $kv->delete($phone);
      $this->logger->warning('Maximum OTP verification attempts exceeded for phone @phone', ['@phone' => $phone]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'max_attempts_exceeded',
        'message' => 'Maximum verification attempts exceeded. Please start registration again.',
      ], 400);
    }

    // 6. Verify OTP with MSG91.
    // COMMENTED FOR TESTING - USING DUMMY OTP 123456
    // Uncomment below when MSG91 is configured
    // $verify_result = $this->msg91OtpService->verifyOtp($phone, $otp);

    // if (!$verify_result['success']) {
    //   // Increment verification attempts.
    //   $registration_data['verify_attempts']++;
    //   $kv->set($phone, $registration_data);

    //   $remaining_attempts = self::MAX_VERIFY_ATTEMPTS - $registration_data['verify_attempts'];

    //   $this->logger->warning('Invalid OTP for phone @phone. Attempts: @attempts/@max', [
    //     '@phone' => $phone,
    //     '@attempts' => $registration_data['verify_attempts'],
    //     '@max' => self::MAX_VERIFY_ATTEMPTS,
    //   ]);

    //   return new ResourceResponse([
    //     'success' => FALSE,
    //     'error' => 'invalid_otp',
    //     'message' => $verify_result['error'] ?? 'Invalid OTP. Please try again.',
    //     'remaining_attempts' => $remaining_attempts,
    //   ], 400);
    // }

    // DUMMY OTP VERIFY - For testing only
    // Always accept OTP: 123456
    if ($otp !== '123456') {
      // Increment verification attempts.
      $registration_data['verify_attempts']++;
      $kv->set($phone, $registration_data);

      $remaining_attempts = self::MAX_VERIFY_ATTEMPTS - $registration_data['verify_attempts'];

      $this->logger->warning('Invalid OTP for phone @phone. Attempts: @attempts/@max (TESTING MODE)', [
        '@phone' => $phone,
        '@attempts' => $registration_data['verify_attempts'],
        '@max' => self::MAX_VERIFY_ATTEMPTS,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'invalid_otp',
        'message' => 'Invalid OTP. Please try again. (TESTING MODE - Use OTP: 123456)',
        'remaining_attempts' => $remaining_attempts,
        'testing_mode' => TRUE,
        'testing_otp' => '123456',
      ], 400);
    }

    $this->logger->info('TESTING MODE: OTP verified successfully (123456) for phone @phone', ['@phone' => $phone]);

    // 7. OTP verified - Create the user account.
    try {
      // Generate unique username from phone.
      $username = $phone;

      // Check if user already exists (double-check).
      $existing_users = $this->entityTypeManager
        ->getStorage('user')
        ->loadByProperties(['name' => $username]);

      if (!empty($existing_users)) {
        $kv->delete($phone);
        $this->logger->warning('User already exists for phone @phone during verification', ['@phone' => $phone]);

        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'user_already_exists',
          'message' => 'An account with this phone number already exists. Please login instead.',
        ], 400);
      }

      // Create user account with Patient role.
      $user = $this->entityTypeManager->getStorage('user')->create([
        'name' => $username,
        'mail' => !empty($registration_data['email']) ? $registration_data['email'] : NULL,
        'status' => 1, // Active user
        'init' => !empty($registration_data['email']) ? $registration_data['email'] : $phone,
        'roles' => ['patient'], // Assign Patient role automatically
      ]);

      // Generate a secure random password.
      $password = bin2hex(random_bytes(32));
      $user->setPassword($password);

      // Set custom user fields if they exist.
      if ($user->hasField('field_first_name') && !empty($registration_data['first_name'])) {
        $user->set('field_first_name', $registration_data['first_name']);
      }

      if ($user->hasField('field_last_name') && !empty($registration_data['last_name'])) {
        $user->set('field_last_name', $registration_data['last_name']);
      }

      if ($user->hasField('field_phone') && !empty($registration_data['phone'])) {
        $user->set('field_phone', $registration_data['phone']);
      }

      if ($user->hasField('field_dob') && !empty($registration_data['dob'])) {
        $user->set('field_dob', $registration_data['dob']);
      }

      if ($user->hasField('field_gender') && !empty($registration_data['gender'])) {
        $user->set('field_gender', $registration_data['gender']);
      }

      // Save the user.
      $user->save();

      // Clear registration data.
      $kv->delete($phone);

      // Clear rate limits for this phone.
      $this->rateLimitService->clearRateLimit('registration:phone:' . $phone);
      $this->rateLimitService->clearRateLimit('verify:phone:' . $phone);

      $this->logger->info('User @uid created successfully for phone @phone', [
        '@uid' => $user->id(),
        '@phone' => $phone,
      ]);

      // Generate OAuth tokens using password grant.
      $tokens = $this->tokenService->issueTokenForUser($user);

      $response_data = [
        'success' => TRUE,
        'message' => 'Registration completed successfully.',
        'user' => [
          'uid' => $user->id(),
          'username' => $username,
          'phone' => $registration_data['phone'],
          'email' => $registration_data['email'] ?? NULL,
          'first_name' => $registration_data['first_name'],
          'last_name' => $registration_data['last_name'] ?? NULL,
        ],
      ];

      // Add tokens if generation was successful.
      if ($tokens) {
        $response_data['tokens'] = $tokens;
        $this->logger->info('OAuth tokens generated for user @uid', ['@uid' => $user->id()]);
      } else {
        $this->logger->warning('Failed to generate OAuth tokens for user @uid', ['@uid' => $user->id()]);
      }

      return new ResourceResponse($response_data, 201);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed to create user for phone @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'user_creation_failed',
        'message' => 'Failed to create user account. Please contact support or try again.',
      ], 500);
    }
  }

}
