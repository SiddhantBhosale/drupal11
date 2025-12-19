<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\OAuth;

use Drupal\simple_oauth\Repositories\UserRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;

/**
 * Repository for OTP-based user authentication.
 */
class OtpUserRepository extends UserRepository {

  /**
   * Trust OTP authentication — do NOT check password.
   */
  public function getUserEntityByUserCredentials(
    $username,
    $password,
    $grantType,
    ClientEntityInterface $clientEntity,
  ): ?UserEntityInterface {

    $user = user_load_by_name($username);

    if (!$user || !$user->isActive()) {
      return NULL;
    }

    return $this->getUserEntity($user);
  }

}
