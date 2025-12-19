<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\Component\Serialization\Json;
use Drupal\user_authentication_api\Services\TokenService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for token refresh.
 *
 * @RestResource(
 *   id = "token_refresh_resource",
 *   label = @Translation("Token Refresh"),
 *   uri_paths = {
 *     "create" = "/api/token/refresh"
 *   }
 * )
 */
class TokenRefreshResource extends ResourceBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The token service.
   *
   * @var \Drupal\user_authentication_api\Services\TokenService
   */
  protected TokenService $tokenService;

  /**
   * Constructs a TokenRefreshResource object.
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
    TokenService $token_service,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->entityTypeManager = $entity_type_manager;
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
      $container->get('user_authentication_api.token'),
    );
  }

  /**
   * Responds to POST requests to refresh access token.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response.
   */
  public function post(Request $request): ResourceResponse {
    $data = Json::decode($request->getContent());

    $refresh_token = trim($data['refresh_token'] ?? '');

    // 1. Validate input.
    if (empty($refresh_token)) {
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'refresh_token_required',
        'message' => 'Refresh token is required.',
      ], 400);
    }

    // 2. Look up refresh token in database.
    $token_storage = $this->entityTypeManager->getStorage('oauth2_token');
    $tokens = $token_storage->loadByProperties([
      'value' => $refresh_token,
      'bundle' => 'refresh_token',
    ]);

    if (empty($tokens)) {
      $this->logger->warning('Invalid refresh token attempted');
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'invalid_refresh_token',
        'message' => 'Invalid refresh token. Please login again.',
      ], 401);
    }

    $refresh_token_entity = reset($tokens);

    // 3. Check if refresh token is expired.
    if ($refresh_token_entity->get('expire')->value < time()) {
      $this->logger->info('Expired refresh token for user @uid', [
        '@uid' => $refresh_token_entity->get('auth_user_id')->target_id,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'refresh_token_expired',
        'message' => 'Refresh token has expired. Please login again.',
      ], 401);
    }

    // 4. Check if refresh token is revoked.
    if (!$refresh_token_entity->get('status')->value) {
      $this->logger->warning('Revoked refresh token attempted for user @uid', [
        '@uid' => $refresh_token_entity->get('auth_user_id')->target_id,
      ]);

      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'refresh_token_revoked',
        'message' => 'Refresh token has been revoked. Please login again.',
      ], 401);
    }

    // 5. Load the user.
    $user_id = $refresh_token_entity->get('auth_user_id')->target_id;
    $user = $this->entityTypeManager->getStorage('user')->load($user_id);

    if (!$user || !$user->isActive()) {
      $this->logger->warning('Refresh token used for inactive user @uid', ['@uid' => $user_id]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'user_inactive',
        'message' => 'User account is not active.',
      ], 403);
    }

    // 6. Revoke old tokens (optional but recommended for security).
    // Get the old access token associated with this refresh token.
    $old_access_token_id = $refresh_token_entity->get('access_token_id')->target_id;
    if ($old_access_token_id) {
      $old_access_token = $token_storage->load($old_access_token_id);
      if ($old_access_token) {
        $old_access_token->set('status', FALSE);
        $old_access_token->save();
      }
    }

    // Revoke the old refresh token.
    $refresh_token_entity->set('status', FALSE);
    $refresh_token_entity->save();

    // 7. Generate new tokens using temporary password.
    $temp_password = bin2hex(random_bytes(16));
    $new_tokens = $this->tokenService->generateTokens($user, $temp_password);

    if (!$new_tokens) {
      $this->logger->error('Failed to generate new tokens for user @uid', ['@uid' => $user_id]);
      return new ResourceResponse([
        'success' => FALSE,
        'error' => 'token_generation_failed',
        'message' => 'Failed to generate new tokens. Please try again.',
      ], 500);
    }

    $this->logger->info('Tokens refreshed successfully for user @uid', ['@uid' => $user_id]);

    return new ResourceResponse([
      'success' => TRUE,
      'message' => 'Tokens refreshed successfully.',
      'tokens' => $new_tokens,
    ], 200);
  }

}
