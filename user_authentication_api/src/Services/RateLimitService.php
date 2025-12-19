<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Services;

use Drupal\Core\State\StateInterface;

/**
 * Service for API rate limiting.
 */
class RateLimitService {

  /**
   * The state service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected StateInterface $state;

  /**
   * Constructs a RateLimitService object.
   *
   * @param \Drupal\Core\State\StateInterface $state
   *   The state service.
   */
  public function __construct(StateInterface $state) {
    $this->state = $state;
  }

  /**
   * Check if rate limit is exceeded.
   *
   * @param string $identifier
   *   Unique identifier (e.g., 'phone:+919876543210' or 'ip:192.168.1.1').
   * @param int $max_attempts
   *   Maximum allowed attempts.
   * @param int $window_seconds
   *   Time window in seconds.
   *
   * @return bool
   *   TRUE if rate limit exceeded, FALSE otherwise.
   */
  public function isRateLimited(string $identifier, int $max_attempts, int $window_seconds): bool {
    $key = 'rate_limit:' . $identifier;
    $data = $this->state->get($key);

    if (!$data) {
      return FALSE;
    }

    $current_time = time();
    $window_start = $current_time - $window_seconds;

    // Filter attempts within the time window.
    $attempts = array_filter($data['attempts'] ?? [], function ($timestamp) use ($window_start) {
      return $timestamp > $window_start;
    });

    return count($attempts) >= $max_attempts;
  }

  /**
   * Record an attempt.
   *
   * @param string $identifier
   *   Unique identifier.
   * @param int $window_seconds
   *   Time window in seconds for cleanup.
   */
  public function recordAttempt(string $identifier, int $window_seconds): void {
    $key = 'rate_limit:' . $identifier;
    $data = $this->state->get($key, ['attempts' => []]);

    $current_time = time();
    $window_start = $current_time - $window_seconds;

    // Clean old attempts.
    $attempts = array_filter($data['attempts'] ?? [], function ($timestamp) use ($window_start) {
      return $timestamp > $window_start;
    });

    // Add new attempt.
    $attempts[] = $current_time;

    $this->state->set($key, ['attempts' => array_values($attempts)]);
  }

  /**
   * Get remaining attempts.
   *
   * @param string $identifier
   *   Unique identifier.
   * @param int $max_attempts
   *   Maximum allowed attempts.
   * @param int $window_seconds
   *   Time window in seconds.
   *
   * @return int
   *   Number of remaining attempts.
   */
  public function getRemainingAttempts(string $identifier, int $max_attempts, int $window_seconds): int {
    $key = 'rate_limit:' . $identifier;
    $data = $this->state->get($key);

    if (!$data) {
      return $max_attempts;
    }

    $current_time = time();
    $window_start = $current_time - $window_seconds;

    $attempts = array_filter($data['attempts'] ?? [], function ($timestamp) use ($window_start) {
      return $timestamp > $window_start;
    });

    return max(0, $max_attempts - count($attempts));
  }

  /**
   * Get time until rate limit reset.
   *
   * @param string $identifier
   *   Unique identifier.
   * @param int $window_seconds
   *   Time window in seconds.
   *
   * @return int
   *   Seconds until reset, or 0 if not rate limited.
   */
  public function getResetTime(string $identifier, int $window_seconds): int {
    $key = 'rate_limit:' . $identifier;
    $data = $this->state->get($key);

    if (!$data || empty($data['attempts'])) {
      return 0;
    }

    $current_time = time();
    $oldest_attempt = min($data['attempts']);
    $reset_time = $oldest_attempt + $window_seconds;

    return max(0, $reset_time - $current_time);
  }

  /**
   * Clear rate limit for an identifier.
   *
   * @param string $identifier
   *   Unique identifier.
   */
  public function clearRateLimit(string $identifier): void {
    $key = 'rate_limit:' . $identifier;
    $this->state->delete($key);
  }

  /**
   * Check and record attempt in one call.
   *
   * @param string $identifier
   *   Unique identifier.
   * @param int $max_attempts
   *   Maximum allowed attempts.
   * @param int $window_seconds
   *   Time window in seconds.
   *
   * @return array
   *   Array with 'allowed' boolean and optional 'reset_time' if blocked.
   */
  public function checkAndRecord(string $identifier, int $max_attempts, int $window_seconds): array {
    if ($this->isRateLimited($identifier, $max_attempts, $window_seconds)) {
      return [
        'allowed' => FALSE,
        'reset_time' => $this->getResetTime($identifier, $window_seconds),
        'remaining' => 0,
      ];
    }

    $this->recordAttempt($identifier, $window_seconds);

    return [
      'allowed' => TRUE,
      'remaining' => $this->getRemainingAttempts($identifier, $max_attempts, $window_seconds),
    ];
  }

}
