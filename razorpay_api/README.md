# Razorpay API Module

## Description
REST API endpoints for Razorpay payment integration in decoupled Drupal architecture. This module provides secure backend endpoints for creating orders, verifying payments, and handling webhooks.

## Features
- ✅ Create Razorpay orders via REST API
- ✅ Verify payment signatures securely
- ✅ Handle Razorpay webhooks
- ✅ Event-driven architecture for payment processing
- ✅ Secure API key management
- ✅ Comprehensive logging

## Requirements
- Drupal 10 or 11
- `custom_razorpay` module (for configuration)
- REST module enabled
- Razorpay PHP SDK (included in vendor)

## Installation

1. Enable required core modules:
```bash
drush en rest serialization hal
```

2. Enable this module:
```bash
drush en razorpay_api
```

3. Configure Razorpay credentials in `custom_razorpay` settings

4. Grant permissions:
   - `access razorpay api` - for API users
   - `administer razorpay api` - for administrators

## API Endpoints

### 1. Create Order
**POST** `/api/razorpay/order`

**Request:**
```json
{
  "amount": 500,
  "currency": "INR",
  "receipt": "order_12345",
  "notes": {
    "customer_id": "123"
  }
}
```

**Response:**
```json
{
  "success": true,
  "order": {
    "id": "order_xyz",
    "amount": 50000,
    "currency": "INR",
    "receipt": "order_12345"
  },
  "key_id": "rzp_test_xxx"
}
```

### 2. Verify Payment
**POST** `/api/razorpay/verify`

**Request:**
```json
{
  "razorpay_order_id": "order_xyz",
  "razorpay_payment_id": "pay_abc",
  "razorpay_signature": "signature_hash"
}
```

**Response:**
```json
{
  "success": true,
  "message": "Payment verified successfully",
  "payment_id": "pay_abc"
}
```

### 3. Webhook
**POST** `/api/razorpay/webhook`

Handles Razorpay webhook events (payment.captured, payment.failed, order.paid, etc.)

## Next.js Integration Example

```javascript
// 1. Create Order
const createOrder = async (amount) => {
  const response = await fetch('https://your-drupal.com/api/razorpay/order', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify({ amount })
  });
  return await response.json();
};

// 2. Initialize Razorpay Checkout
const handlePayment = async () => {
  const { order, key_id } = await createOrder(500);
  
  const options = {
    key: key_id,
    amount: order.amount,
    currency: order.currency,
    order_id: order.id,
    handler: async (response) => {
      // 3. Verify Payment
      const verifyResponse = await fetch('https://your-drupal.com/api/razorpay/verify', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(response)
      });
      const result = await verifyResponse.json();
      
      if (result.success) {
        console.log('Payment successful!');
      }
    }
  };
  
  const razorpay = new Razorpay(options);
  razorpay.open();
};
```

## Security Best Practices

1. **Never expose API secrets to frontend** - Only `key_id` is sent to frontend
2. **Always verify signatures** - Server-side verification prevents tampering
3. **Use HTTPS in production** - Encrypt all API communication
4. **Validate webhook signatures** - Ensure webhooks are from Razorpay
5. **Implement rate limiting** - Prevent abuse of API endpoints
6. **Grant permissions carefully** - Only authenticated users should access APIs

## Event Subscribers

The module dispatches events for custom business logic:

- `razorpay_api.payment_success` - Triggered after successful payment verification
- `razorpay_api.webhook_received` - Triggered when webhook is received

## CORS Support

For cross-domain requests (Next.js on different domain), enable the `razorpay_api_cors` module.

## Troubleshooting

### Enable REST resources:
```bash
drush cr
drush config:export
```

### Check logs:
```bash
drush watchdog:show --filter=razorpay_api
```

### Verify permissions:
- Anonymous users need `access razorpay api` permission for public checkout

## Architecture

```
Next.js Frontend           Drupal Backend
─────────────────          ──────────────
│                          │
│ Razorpay Checkout.js     │
│ (payment UI)             │
│                          │
└──POST /api/razorpay/order──→ RazorpayOrderResource
                              └→ RazorpayApiService
                                 └→ Razorpay API
                          │
User completes payment    │
│                          │
└──POST /api/razorpay/verify─→ RazorpayVerifyResource
                              └→ RazorpayVerificationService
                                 └→ Event Dispatch
                                    └→ Business Logic
```

## License
GPL-2.0+

## Author
Custom Module for Decoupled Drupal
