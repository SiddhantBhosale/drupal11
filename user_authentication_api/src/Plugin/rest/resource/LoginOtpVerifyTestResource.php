<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\TokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for OTP verification (login flow) - Test mode.
 *
 * This test resource uses a fixed OTP of "123456" and does NOT call external
 * OTP verification services.
 *
 * @RestResource(
 *   id = "otp_verify_test",
 *   label = @Translation("OTP Verification for Login (Test)"),
 *   uri_paths = {
 *     "create" = "/api/login/verify-test"
 *   }
 * )
 */
class LoginOtpVerifyTestResource extends ResourceBase {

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
   * The token service.
   *
   * @var \Drupal\user_authentication_api\Services\TokenService
   */
  protected TokenService $tokenService;

  /**
   * Constructs the test OTP verify resource.
   *
   * @param array $configuration
   * @param string $plugin_id
   * @param array $plugin_definition
   * @param array $serializer_formats
   * @param \Psr\Log\LoggerInterface $logger
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   * @param \Drupal\Core\KeyValueStore\KeyValueFactoryInterface $key_value_factory
   * @param \Drupal\user_authentication_api\Services\TokenService $token_service
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    EntityTypeManagerInterface $entity_type_manager,
    KeyValueFactoryInterface $key_value_factory,
    TokenService $token_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
    $this->keyValueFactory = $key_value_factory;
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
      $container->get('user_authentication_api.token')
    );
  }

  /**
   * Responds to POST requests to verify OTP for login (test OTP = 123456).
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

    // 5. Test OTP verification: fixed OTP value "123456".
    $expected_test_otp = '123456';
    if ($otp !== $expected_test_otp) {
      // Increment attempts.
      $login_data['verify_attempts']++;
      $kv->set($phone, $login_data);

      $remaining_attempts = self::MAX_VERIFY_ATTEMPTS - $login_data['verify_attempts'];

      $this->logger->warning('Invalid test OTP for login attempt. Phone: @phone, Attempts: @attempts/@max', [
        '@phone' => $phone,
        '@attempts' => $login_data['verify_attempts'],
        '@max' => self::MAX_VERIFY_ATTEMPTS,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'invalid_otp',
        'message' => 'Invalid OTP. Please try again.',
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
        $this->logger->error('User not found for phone @phone during login (test)', [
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
        $this->logger->warning('Blocked user attempted login (test): @uid', [
          '@uid' => $user->id(),
        ]);

        return new ResourceResponse([
          'success' => FALSE,
          'error' => 'user_blocked',
          'message' => 'Your account has been blocked. Please contact support.',
        ], 403);
      }

      $this->logger->info('Successful test OTP login for user @uid (phone: @phone)', [
        '@uid' => $user->id(),
        '@phone' => $phone,
      ]);

      // 7. Generate temporary password for OAuth token generation.
      $temp_password = bin2hex(random_bytes(16));
      
      // 8. Generate OAuth tokens.
      $tokens = $this->tokenService->generateTokens($user, $temp_password);

      // 8. Clean up key-value data.
      $kv->delete($phone);

      if (!$tokens) {
        $this->logger->error('Token generation failed for user @uid during test login', [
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
        'message' => 'Login successful (test).',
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
      $this->logger->error('Error during test login for phone @phone: @error', [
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
