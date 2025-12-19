<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Plugin\rest\resource;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\rest\Plugin\ResourceBase;
use Drupal\rest\ResourceResponse;
use Drupal\user\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides a REST resource for current user details.
 *
 * @RestResource(
 *   id = "user_details",
 *   label = @Translation("Current User Details"),
 *   uri_paths = {
 *     "canonical" = "/api/user/me"
 *   }
 * )
 */
class UserDetailsResource extends ResourceBase {

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected AccountProxyInterface $currentUser;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * Constructs a new UserDetailsResource object.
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
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user service.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager service.
   */
  public function __construct(
    array $configuration,
    string $plugin_id,
    array $plugin_definition,
    array $serializer_formats,
    LoggerInterface $logger,
    AccountProxyInterface $current_user,
    EntityTypeManagerInterface $entity_type_manager,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition, $serializer_formats, $logger);
    $this->currentUser = $current_user;
    $this->entityTypeManager = $entity_type_manager;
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
      $container->get('current_user'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * Responds to GET requests.
   *
   * @return \Drupal\rest\ResourceResponse
   *   The response containing user details.
   */
  public function get(): ResourceResponse {
    if ($this->currentUser->isAnonymous()) {
      throw new AccessDeniedHttpException('User not authenticated.');
    }

    /** @var \Drupal\user\Entity\User|null $user */
    $user = $this->entityTypeManager
      ->getStorage('user')
      ->load($this->currentUser->id());

    if (!$user instanceof User) {
      throw new NotFoundHttpException('User not found.');
    }

    $phone = $user->hasField('field_phone_number') && !$user->get('field_phone_number')->isEmpty()
      ? (string) $user->get('field_phone_number')->value
      : '';

    $address = $user->hasField('field_address') && !$user->get('field_address')->isEmpty()
      ? (string) $user->get('field_address')->value
      : '';

    $roles = $user->getRoles(TRUE);

    $data = [
      'uid' => (int) $user->id(),
      'username' => $user->getAccountName(),
      'email' => $user->getEmail(),
      'phone' => $phone,
      'address' => $address,
      'roles' => $roles,
      'created' => (int) $user->getCreatedTime(),
      'last_login' => (int) $user->getLastLoginTime(),
    ];

    return new ResourceResponse([
      'success' => TRUE,
      'data' => $data,
    ], 200);
  }

}
