<?php

declare(strict_types=1);

namespace Drupal\razorpay_api\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configuration form for Razorpay settings.
 */
class RazorpayConfigForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['custom_razorpay.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'custom_razorpay_config_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $config = $this->config('custom_razorpay.settings');

    $form['api_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('API Mode'),
      '#description' => $this->t('Select whether to use test or live API keys.'),
      '#options' => [
        'test' => $this->t('Test Mode'),
        'live' => $this->t('Live Mode'),
      ],
      '#default_value' => $config->get('api_mode') ?? 'test',
      '#required' => TRUE,
    ];

    $form['key_id'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Razorpay Key ID'),
      '#description' => $this->t('Enter your Razorpay Key ID (starts with rzp_test_ or rzp_live_).'),
      '#default_value' => $config->get('key_id'),
      '#required' => TRUE,
    ];

    $form['key_secret'] = [
      '#type' => 'password',
      '#title' => $this->t('Razorpay Key Secret'),
      '#description' => $this->t('Enter your Razorpay Key Secret. Leave empty to keep existing value.'),
      '#attributes' => [
        'placeholder' => $config->get('key_secret') ? '••••••••••••••••' : '',
      ],
    ];

    $form['webhook_secret'] = [
      '#type' => 'password',
      '#title' => $this->t('Webhook Secret'),
      '#description' => $this->t('Enter your Razorpay Webhook Secret (from Dashboard → Webhooks). Leave empty to keep existing value.'),
      '#attributes' => [
        'placeholder' => $config->get('webhook_secret') ? '••••••••••••••••' : '',
      ],
    ];

    $form['test_settings'] = [
      '#type' => 'details',
      '#title' => $this->t('Test Settings'),
      '#open' => TRUE,
    ];

    $form['test_settings']['test_amount'] = [
      '#type' => 'number',
      '#title' => $this->t('Default Test Amount'),
      '#description' => $this->t('Default amount in paise (₹1 = 100 paise) for testing payments.'),
      '#default_value' => $config->get('test_amount') ?? 50000,
      '#min' => 100,
      '#step' => 100,
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $key_id = $form_state->getValue('key_id');
    $api_mode = $form_state->getValue('api_mode');

    // Validate key ID format.
    if ($api_mode === 'test' && !str_starts_with($key_id, 'rzp_test_')) {
      $form_state->setErrorByName('key_id', $this->t('Test mode Key ID should start with "rzp_test_".'));
    }
    elseif ($api_mode === 'live' && !str_starts_with($key_id, 'rzp_live_')) {
      $form_state->setErrorByName('key_id', $this->t('Live mode Key ID should start with "rzp_live_".'));
    }

    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $config = $this->config('custom_razorpay.settings');

    $config->set('api_mode', $form_state->getValue('api_mode'));
    $config->set('key_id', $form_state->getValue('key_id'));
    $config->set('test_amount', $form_state->getValue('test_amount'));

    // Only update secret if new value provided.
    $key_secret = $form_state->getValue('key_secret');
    if (!empty($key_secret)) {
      $config->set('key_secret', $key_secret);
    }

    // Only update webhook secret if new value provided.
    $webhook_secret = $form_state->getValue('webhook_secret');
    if (!empty($webhook_secret)) {
      $config->set('webhook_secret', $webhook_secret);
    }

    $config->save();

    $this->messenger()->addStatus($this->t('Razorpay configuration has been saved.'));

    parent::submitForm($form, $form_state);
  }

}
