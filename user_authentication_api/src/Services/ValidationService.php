<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Services;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Component\Utility\EmailValidatorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Validation service for user registration data.
 */
class ValidationService {
  use StringTranslationTrait;

  /**
   * The entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * The email validator service.
   *
   * @var \Drupal\Component\Utility\EmailValidatorInterface
   */
  protected EmailValidatorInterface $emailValidator;

  /**
   * Constructs a new ValidationService instance.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Component\Utility\EmailValidatorInterface $email_validator
   *   The email validator service.
   */
  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    EmailValidatorInterface $email_validator,
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->emailValidator = $email_validator;
  }

  /**
   * Validate registration data.
   *
   * @param array $data
   *   The registration data to validate.
   *
   * @return array
   *   An array of validation errors, keyed by field name.
   */
  public function validateRegistration(array $data): array {
    $errors = [];

    // Validate first name (required).
    if (empty($data['first_name'])) {
      $errors['first_name'] = 'First name is required';
    }
    elseif (strlen(trim($data['first_name'])) < 2) {
      $errors['first_name'] = 'First name must be at least 2 characters';
    }
    elseif (strlen(trim($data['first_name'])) > 50) {
      $errors['first_name'] = 'First name must not exceed 50 characters';
    }
    elseif (!preg_match("/^[a-zA-Z\s\-']+$/", $data['first_name'])) {
      $errors['first_name'] = 'First name can only contain letters, spaces, hyphens, and apostrophes';
    }

    // Validate last name (optional).
    if (!empty($data['last_name'])) {
      if (strlen(trim($data['last_name'])) < 1) {
        $errors['last_name'] = 'Last name must be at least 1 character if provided';
      }
      elseif (strlen(trim($data['last_name'])) > 50) {
        $errors['last_name'] = 'Last name must not exceed 50 characters';
      }
      elseif (!preg_match("/^[a-zA-Z\s\-']+$/", $data['last_name'])) {
        $errors['last_name'] = 'Last name can only contain letters, spaces, hyphens, and apostrophes';
      }
    }

    // Validate phone (required).
    if (empty($data['phone'])) {
      $errors['phone'] = 'Phone number is required';
    }
    else {
      $phone = $this->sanitizePhone($data['phone']);

      if (!$this->isValidPhone($phone)) {
        $errors['phone'] = 'Invalid phone number. Must be a valid 10-digit Indian mobile number';
      }
      elseif ($this->phoneExists($phone)) {
        $errors['phone'] = 'This phone number is already registered';
      }
    }

    // Validate email (optional).
    if (!empty($data['email'])) {
      if (!$this->emailValidator->isValid($data['email'])) {
        $errors['email'] = 'Invalid email address';
      }
      elseif ($this->emailExists($data['email'])) {
        $errors['email'] = 'This email address is already registered';
      }
    }

    // Validate date of birth (optional).
    if (!empty($data['dob'])) {
      $dob_error = $this->validateDob($data['dob']);
      if ($dob_error) {
        $errors['dob'] = $dob_error;
      }
    }

    // Validate gender (optional).
    if (!empty($data['gender'])) {
      $gender_error = $this->validateGender($data['gender']);
      if ($gender_error) {
        $errors['gender'] = $gender_error;
      }
    }

    // Password is NOT required for OTP-based registration
    // User account will be created with a random secure password after OTP verification

    return $errors;
  }

  /**
   * Sanitize phone number.
   *
   * @param string $phone
   *   The phone number to sanitize.
   *
   * @return string
   *   The sanitized phone number.
   */
  public function sanitizePhone(string $phone): string {
    $phone = preg_replace('/[^0-9+]/', '', trim($phone));

    if (!str_starts_with($phone, '+91')) {
      $phone = '+91' . ltrim($phone, '+0');
    }

    return $phone;
  }

  /**
   * Validate phone format.
   *
   * @param string $phone
   *   The phone number to validate.
   *
   * @return bool
   *   TRUE if the phone number is valid, FALSE otherwise.
   */
  public function isValidPhone(string $phone): bool {
    return (bool) preg_match('/^\+91[6-9]\d{9}$/', $phone);
  }

  /**
   * Check if phone exists (username check).
   *
   * @param string $phone
   *   The phone number to check.
   *
   * @return bool
   *   TRUE if the phone exists, FALSE otherwise.
   */
  public function phoneExists(string $phone): bool {
    // Phone is stored as username.
    $users = $this->entityTypeManager
      ->getStorage('user')
      ->loadByProperties(['name' => $phone]);

    return !empty($users);
  }

  /**
   * Check if email exists.
   *
   * @param string $email
   *   The email address to check.
   *
   * @return bool
   *   TRUE if the email exists, FALSE otherwise.
   */
  public function emailExists(string $email): bool {
    $users = $this->entityTypeManager
      ->getStorage('user')
      ->loadByProperties(['mail' => $email]);

    return !empty($users);
  }

  /**
   * Sanitize full name.
   *
   * @param string $name
   *   The name to sanitize.
   *
   * @return string
   *   The sanitized name.
   */
  public function sanitizeName(string $name): string {
    $name = preg_replace("/[^a-zA-Z\s\-']/", '', trim($name));
    $name = preg_replace('/\s+/', ' ', $name);
    return $name;
  }

  /**
   * Sanitize address.
   *
   * @param string $address
   *   The address to sanitize.
   *
   * @return string
   *   The sanitized address.
   */
  public function sanitizeAddress(string $address): string {
    $address = preg_replace('/[^a-zA-Z0-9\s,.\-#\/]/', '', trim($address));
    return $address;
  }

  /**
   * Validate date of birth.
   *
   * @param string $dob
   *   The date of birth in YYYY-MM-DD format.
   *
   * @return string|null
   *   Error message if validation fails, NULL otherwise.
   */
  public function validateDob(string $dob): ?string {
    // Check format YYYY-MM-DD.
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
      return 'Date of birth must be in YYYY-MM-DD format';
    }

    // Validate date.
    $date_parts = explode('-', $dob);
    if (!checkdate((int) $date_parts[1], (int) $date_parts[2], (int) $date_parts[0])) {
      return 'Invalid date of birth';
    }

    // Check age constraints (must be at least 13 years old, not more than 120).
    $birth_date = new \DateTime($dob);
    $today = new \DateTime('today');
    $age = $birth_date->diff($today)->y;

    if ($age < 13) {
      return 'You must be at least 13 years old to register';
    }

    if ($age > 120) {
      return 'Invalid date of birth';
    }

    // Date cannot be in the future.
    if ($birth_date > $today) {
      return 'Date of birth cannot be in the future';
    }

    return NULL;
  }

  /**
   * Validate gender.
   *
   * @param string $gender
   *   The gender value.
   *
   * @return string|null
   *   Error message if validation fails, NULL otherwise.
   */
  public function validateGender(string $gender): ?string {
    $allowed_values = ['male', 'female', 'other', 'prefer_not_to_say'];
    
    if (!in_array(strtolower($gender), $allowed_values, TRUE)) {
      return 'Invalid gender value. Allowed values: male, female, other, prefer_not_to_say';
    }

    return NULL;
  }

  /**
   * Validate honeypot fields.
   *
   * @param string $honeypot_value
   *   The honeypot field value.
   * @param string $honeypot_time
   *   The honeypot timestamp.
   *
   * @return bool
   *   TRUE if validation passes, FALSE otherwise.
   */
  public function validateHoneypot(string $honeypot_value, string $honeypot_time): bool {
    if (!empty($honeypot_value)) {
      return FALSE;
    }

    $time_threshold = 5;
    $current_time = time();

    if (empty($honeypot_time) || !is_numeric($honeypot_time)) {
      return FALSE;
    }

    $time_elapsed = $current_time - (int) $honeypot_time;

    if ($time_elapsed < $time_threshold) {
      return FALSE;
    }

    return TRUE;
  }

}
