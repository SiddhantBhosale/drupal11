<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\Msg91OtpService;
use Drupal\user_authentication_api\Services\TokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for OTP verification (login flow).
 *
 * @RestResource(
 *   id = "otp_verify",
 *   label = @Translation("OTP Verification for Login"),
 *   uri_paths = {
 *     "create" = "/api/login/verify"
 *   }
 * )
 */
class LoginOtpVerifyResource extends ResourceBase {

  /**
   * Maximum OTP verification attempts.
   */
  const MAX_VERIFY_ATTEMPTS = 3;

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
   * The token service.
   *
   * @var \Drupal\user_authentication_api\Services\TokenService
   */
  protected TokenService $tokenService;

  /**
   * Constructs an OtpVerifyResource object.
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
    TokenService $token_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->keyValueFactory = $key_value_factory;
    $this->msg91OtpService = $msg91_otp_service;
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
      $container->get('user_authentication_api.token'),
    );
  }

  /**
   * Responds to POST requests to verify OTP for login.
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

    // 2. Get login OTP data from key-value store.
    $kv = $this->keyValueFactory->get('user_login_otp');
    $login_data = $kv->get($phone);

    if (!$login_data) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'session_not_found',
        'message' => 'Login session not found or expired. Please request OTP again.',
      ], 400);
    }

    // 3. Check expiration (10 minutes).
    if (time() > $login_data['expires']) {
      $kv->delete($phone);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'otp_expired',
        'message' => 'OTP has expired. Please request a new one.',
      ], 400);
    }

    // 4. Check max verification attempts.
    if ($login_data['verify_attempts'] >= self::MAX_VERIFY_ATTEMPTS) {
      $kv->delete($phone);

      $this->logger->warning('Maximum OTP verification attempts exceeded for phone @phone', [
        '@phone' => $phone,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'max_attempts_exceeded',
        'message' => 'Maximum verification attempts exceeded. Please request a new OTP.',
      ], 400);
    }

    // 5. Verify OTP with MSG91.
    $verify_result = $this->msg91OtpService->verifyOtp($phone, $otp);

    if (!$verify_result['success']) {
      // Increment attempts.
      $login_data['verify_attempts']++;
      $kv->set($phone, $login_data);

      $remaining_attempts = self::MAX_VERIFY_ATTEMPTS - $login_data['verify_attempts'];

      $this->logger->warning('Invalid OTP for login attempt. Phone: @phone, Attempts: @attempts/@max', [
        '@phone' => $phone,
        '@attempts' => $login_data['verify_attempts'],
        '@max' => self::MAX_VERIFY_ATTEMPTS,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'invalid_otp',
        'message' => $verify_result['error'] ?? 'Invalid OTP. Please try again.',
        'remaining_attempts' => $remaining_attempts,
      ], 400);
    }

    // 6. OTP verified successfully - Load user by phone.
    try {
      // Load user by phone (stored as username).
      $users = $this->entityTypeManager
        ->getStorage('user')
        ->loadByProperties(['name' => $phone]);

      if (empty($users)) {
        $this->logger->error('User not found for phone @phone during login', [
          '@phone' => $phone,
        ]);

        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'user_not_found',
          'message' => 'User account not found. Please register first.',
        ], 404);
      }

      $user = reset($users);

      // Check if user is active.
      if (!$user->isActive()) {
        $this->logger->warning('Blocked user attempted login: @uid', [
          '@uid' => $user->id(),
        ]);

        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'user_blocked',
          'message' => 'Your account has been blocked. Please contact support.',
        ], 403);
      }

      $this->logger->info('Successful OTP login for user @uid (phone: @phone)', [
        '@uid' => $user->id(),
        '@phone' => $phone,
      ]);

      // 7. Generate temporary password for OAuth token generation.
      // Use the user's current password or generate a temporary one.
      // For OTP flow, we use a special token-only access.
      $temp_password = bin2hex(random_bytes(16));

      // 8. Generate OAuth tokens.
      $tokens = $this->tokenService->generateTokens($user, $temp_password);

      // 8. Clean up key-value data.
      $kv->delete($phone);

      if (!$tokens) {
        $this->logger->error('Token generation failed for user @uid during login', [
          '@uid' => $user->id(),
        ]);

        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'token_generation_failed',
          'message' => 'Login successful but failed to generate tokens. Please try again.',
        ], 500);
      }

      return new ResourceResponse([
        'success' => TRUE,
        'message' => 'Login successful.',
        'user' => [
          'uid' => $user->id(),
          'username' => $user->getAccountName(),
          'phone' => $phone,
          'email' => $user->getEmail(),
          'first_name' => $user->hasField('field_first_name') ? $user->get('field_first_name')->value : NULL,
          'last_name' => $user->hasField('field_last_name') ? $user->get('field_last_name')->value : NULL,
        ],
        'tokens' => $tokens,
      ], 200);
    }
    catch (\Exception $e) {
      $this->logger->error('Error during login for phone @phone: @error', [
        '@phone' => $phone,
        '@error' => $e->getMessage(),
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'login_failed',
        'message' => 'Login failed. Please try again.',
      ], 500);
    }
  }

}
