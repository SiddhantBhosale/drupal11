<?php

declare(strict_types=1);

namespace Drupal\user_authentication_api\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configure User Authentication API settings.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'user_authentication_api_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['user_authentication_api.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('user_authentication_api.settings');

    // Environment variable info.
    $form['env_info'] = [
      '#type' => 'markup',
      '#markup' => '<div class="messages messages--warning">' .
        '<strong>Best Practice:</strong> For production, use environment variables instead of storing keys in the database:<br>' .
        '<code>MSG91_AUTH_KEY</code>, <code>MSG91_TEMPLATE_ID</code>, <code>TURNSTILE_SECRET_KEY</code><br>' .
        'Values below are used only if environment variables are not set.' .
        '</div>',
    ];

    // MSG91 Settings.
    $form['msg91'] = [
      '#type' => 'details',
      '#title' => $this->t('MSG91 OTP Service'),
      '#open' => TRUE,
    ];

    $msg91_auth_key_from_env = getenv('MSG91_AUTH_KEY') !== FALSE;
    $form['msg91']['msg91_auth_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('MSG91 Auth Key'),
      '#default_value' => $msg91_auth_key_from_env ? '********' : $config->get('msg91_auth_key'),
      '#description' => $msg91_auth_key_from_env
        ? $this->t('Currently using value from <code>MSG91_AUTH_KEY</code> environment variable.')
        : $this->t('Your MSG91 authentication key. Get it from <a href="@url" target="_blank">MSG91 Dashboard</a>.', [
          '@url' => 'https://control.msg91.com/app/settings',
        ]),
      '#disabled' => $msg91_auth_key_from_env,
      '#required' => !$msg91_auth_key_from_env,
    ];

    $msg91_template_id_from_env = getenv('MSG91_TEMPLATE_ID') !== FALSE;
    $form['msg91']['msg91_template_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('MSG91 Template ID (Optional)'),
      '#default_value' => $msg91_template_id_from_env ? '********' : $config->get('msg91_template_id'),
      '#description' => $msg91_template_id_from_env
        ? $this->t('Currently using value from <code>MSG91_TEMPLATE_ID</code> environment variable.')
        : $this->t('Optional: Template ID for custom OTP message format.'),
      '#disabled' => $msg91_template_id_from_env,
    ];

    // Cloudflare Turnstile Settings.
    $form['turnstile'] = [
      '#type' => 'details',
      '#title' => $this->t('Cloudflare Turnstile'),
      '#open' => TRUE,
    ];

    $turnstile_secret_from_env = getenv('TURNSTILE_SECRET_KEY') !== FALSE;
    $form['turnstile']['turnstile_secret_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Turnstile Secret Key'),
      '#default_value' => $turnstile_secret_from_env ? '********' : $config->get('turnstile_secret_key'),
      '#description' => $turnstile_secret_from_env
        ? $this->t('Currently using value from <code>TURNSTILE_SECRET_KEY</code> environment variable.')
        : $this->t('Your Cloudflare Turnstile secret key. Get it from <a href="@url" target="_blank">Cloudflare Dashboard</a>.', [
          '@url' => 'https://dash.cloudflare.com/?to=/:account/turnstile',
        ]),
      '#disabled' => $turnstile_secret_from_env,
      '#required' => !$turnstile_secret_from_env,
    ];

    // Test Connection Section.
    $form['test'] = [
      '#type' => 'details',
      '#title' => $this->t('Connection Status'),
      '#open' => FALSE,
    ];

    $form['test']['info'] = [
      '#type' => 'markup',
      '#markup' => '<p>' . $this->t('After saving, you can test your API connections:') . '</p>' .
        '<ul>' .
        '<li>' . $this->t('MSG91: Use the registration endpoint with a test phone number') . '</li>' .
        '<li>' . $this->t('Turnstile: Check browser console for validation errors') . '</li>' .
        '</ul>',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('user_authentication_api.settings');

    // Only save values that are not from environment variables.
    if (getenv('MSG91_AUTH_KEY') === FALSE) {
      $config->set('msg91_auth_key', $form_state->getValue('msg91_auth_key'));
    }

    if (getenv('MSG91_TEMPLATE_ID') === FALSE) {
      $config->set('msg91_template_id', $form_state->getValue('msg91_template_id'));
    }

    if (getenv('TURNSTILE_SECRET_KEY') === FALSE) {
      $config->set('turnstile_secret_key', $form_state->getValue('turnstile_secret_key'));
    }

    $config->save();

    parent::submitForm($form, $form_state);
  }

}
