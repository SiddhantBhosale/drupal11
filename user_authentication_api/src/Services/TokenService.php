<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Services;

use Drupal\Core\Site\Settings;
use Drupal\user\UserInterface;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Response;
use League\OAuth2\Server\AuthorizationServer;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Service for issuing OAuth tokens for authenticated users.
 */
class TokenService {

  /**
   * The OAuth2 Authorization Server.
   *
   * @var \League\OAuth2\Server\AuthorizationServer
   */
  protected AuthorizationServer $authorizationServer;

  public function __construct(AuthorizationServer $authorization_server) {
    $this->authorizationServer = $authorization_server;
  }

  /**
   * Issue OAuth tokens for an already authenticated user (OTP verified).
   */
  public function issueTokenForUser(UserInterface $user): array {
    if (!$user->isActive()) {
      throw new AccessDeniedHttpException('User is blocked.');
    }

    $clientId = Settings::get('oauth_client_id');

    if (!$clientId) {
      throw new \RuntimeException('OAuth client_id not configured.');
    }

    // We internally simulate a password grant request
    // BUT authentication is already trusted (OTP).
    $request = (new ServerRequest([], [], '/oauth/token', 'POST'))
      ->withParsedBody([
        'grant_type' => 'password',
        'client_id' => $clientId,
        // Password is irrelevant — repository will bypass it.
        'username' => $user->getAccountName(),
        'password' => 'OTP_VERIFIED',
        'scope' => 'user.read user.write',
      ]);

    $response = new Response();

    $response = $this->authorizationServer
      ->respondToAccessTokenRequest($request, $response);

    $payload = json_decode((string) $response->getBody(), TRUE);

    if (!isset($payload['access_token'])) {
      throw new \RuntimeException('OAuth token generation failed.');
    }

    return [
      'token_type' => 'Bearer',
      'expires_in' => $payload['expires_in'],
      'access_token' => $payload['access_token'],
      'refresh_token' => $payload['refresh_token'] ?? NULL,
    ];
  }

}
