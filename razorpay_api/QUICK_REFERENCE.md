# Razorpay API - Quick Reference Guide

## API Endpoints

### 1. Create Order
**POST** `/api/razorpay/order`

**Request:**
```json
{
  "amount": 500,
  "currency": "INR",
  "receipt": "order_12345",
  "notes": { "customer_id": "123" }
}
```

**Response (Success):**
```json
{
  "success": true,
  "order": {
    "id": "order_xyz",
    "amount": 50000,
    "currency": "INR"
  },
  "key_id": "rzp_test_xxx"
}
```

---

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

**Response (Success):**
```json
{
  "success": true,
  "message": "Payment verified successfully",
  "payment_id": "pay_abc",
  "order_id": "order_xyz"
}
```

---

### 3. Check Payment Status (NEW!)
**GET** `/api/razorpay/status/{payment_id}`

**Response:**
```json
{
  "success": true,
  "payment_id": "pay_abc",
  "order_id": "order_xyz",
  "status": "captured",
  "amount": 500,
  "source": "database"
}
```

---

### 4. Webhook
**POST** `/api/razorpay/webhook`

**Headers:**
```
X-Razorpay-Signature: <signature>
```

**Request:**
```json
{
  "event": "payment.captured",
  "payload": {
    "payment": {
      "entity": {
        "id": "pay_abc",
        "order_id": "order_xyz",
        "amount": 50000,
        "status": "captured"
      }
    }
  }
}
```

---

## Error Codes

| Code | Meaning | Action |
|------|---------|--------|
| `INVALID_SIGNATURE` | Signature verification failed | Contact support, potential fraud |
| `VERIFICATION_ERROR` | Service error during verification | Retry or contact support |
| `FETCH_ERROR` | Can't fetch payment status | Retry later |

---

## Payment Statuses

| Status | Meaning |
|--------|---------|
| `created` | Order created, payment pending |
| `authorized` | Payment authorized (manual capture) |
| `captured` | Payment successful |
| `failed` | Payment failed |
| `refunded` | Payment refunded |

---

## Next.js Integration

### Complete Flow:
```javascript
// 1. Create Order
const createOrder = async (amount) => {
  const res = await fetch('/api/razorpay/order', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ amount })
  });
  return res.json();
};

// 2. Open Razorpay Checkout
const handlePayment = async () => {
  const { order, key_id } = await createOrder(500);
  
  const options = {
    key: key_id,
    amount: order.amount,
    currency: order.currency,
    order_id: order.id,
    name: "Your Store",
    description: "Product Purchase",
    handler: async function (response) {
      // 3. Verify Payment
      const result = await fetch('/api/razorpay/verify', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(response)
      });
      
      const data = await result.json();
      
      if (data.success) {
        // Success!
        router.push('/thank-you');
      } else {
        alert('Payment verification failed');
      }
    },
    modal: {
      ondismiss: function() {
        // User closed payment modal
        alert('Payment cancelled');
      }
    }
  };
  
  const razorpay = new Razorpay(options);
  razorpay.open();
};

// 4. (Optional) Poll Payment Status
const checkStatus = async (paymentId) => {
  const res = await fetch(`/api/razorpay/status/${paymentId}`);
  const data = await res.json();
  
  if (data.status === 'captured') {
    return true;
  } else {
    // Retry after 2 seconds
    await new Promise(r => setTimeout(r, 2000));
    return checkStatus(paymentId);
  }
};
```

---

## Required Drupal Configuration

### 1. Enable Modules:
```bash
drush en rest serialization hal razorpay_api
```

### 2. Configure API Keys:
- Go to custom_razorpay settings
- Add: `key_id`, `key_secret`, `webhook_secret`

### 3. Create Payment Content Type:
**Required Fields:**
- `field_razorpay_order_id` (Text)
- `field_razorpay_payment_id` (Text, Unique)
- `field_payment_amount` (Number, Decimal)
- `field_payment_method` (Text)
- `field_payment_status` (List: captured/failed/refunded)
- `field_customer_email` (Email)
- `field_customer_contact` (Telephone)
- `field_error_code` (Text)
- `field_error_description` (Text)
- `field_error_source` (Text)
- `field_error_step` (Text)
- `field_error_reason` (Text)

### 4. Set Permissions:
- Grant "access razorpay api" to authenticated users
- Grant "administer razorpay api" to admin only

### 5. Configure Razorpay Dashboard:
- Add webhook URL: `https://your-site.com/api/razorpay/webhook`
- Select events: `payment.captured`, `payment.failed`, `order.paid`
- Copy webhook secret to Drupal config

---

## Troubleshooting

### Order Creation Fails:
```bash
# Check API keys configured
drush config:get custom_razorpay.settings

# Check logs
drush watchdog:show --filter=razorpay_api

# Check status page
/admin/reports/status
```

### Payment Verification Fails:
- Check signature calculation
- Verify order_id/payment_id are correct
- Check logs for "Invalid payment signature"

### Webhook Not Working:
```bash
# Check webhook secret configured
drush config:get custom_razorpay.settings webhook_secret

# Check webhook signature failures
drush watchdog:show --filter=razorpay_api --severity=warning

# Test webhook manually
curl -X POST https://your-site.com/api/razorpay/webhook \
  -H "Content-Type: application/json" \
  -H "X-Razorpay-Signature: test" \
  -d '{"event":"payment.captured","payload":{}}'
```

### Check Failed Webhooks:
```sql
SELECT * FROM razorpay_failed_webhooks 
WHERE status='failed' 
ORDER BY created DESC 
LIMIT 10;
```

---

## Common Errors

| Error | Solution |
|-------|----------|
| "API keys are not configured" | Configure in custom_razorpay settings |
| "Invalid or missing amount" | Ensure amount is numeric and > 0 |
| "Invalid webhook signature" | Check webhook secret matches Razorpay dashboard |
| "Payment not found" | Payment ID may be incorrect or not yet processed |
| "Failed to create payment node" | Check Payment content type exists with all fields |

---

## Monitoring Commands

```bash
# Watch realtime logs
drush watchdog:tail

# Show errors only
drush watchdog:show --severity=error

# Export failed webhooks
drush sqlq "SELECT * FROM razorpay_failed_webhooks" --extra=--csv

# Clear old logs
drush watchdog:delete all

# Check module status
drush pm:list --filter=razorpay
```

---

## Testing in Development

### Use Razorpay Test Mode:
- Test Key ID: `rzp_test_xxxxx`
- Test Key Secret: `test_secret_xxxxx`

### Test Cards:
- **Success:** 4111 1111 1111 1111
- **Failure:** 4000 0000 0000 0002
- Any future date, any CVV

### Test UPI:
- **Success:** success@razorpay
- **Failure:** failure@razorpay

---

## Production Checklist

- [ ] Replace test keys with live keys
- [ ] Configure webhook secret
- [ ] Enable HTTPS
- [ ] Set up monitoring alerts
- [ ] Test complete payment flow
- [ ] Test webhook processing
- [ ] Review failed webhooks table
- [ ] Set up cron for webhook retry
- [ ] Configure email notifications
- [ ] Add rate limiting (optional)
- [ ] Review permissions
- [ ] Test error scenarios

---

**Support:** Check `ERROR_HANDLING.md` for detailed error scenarios  
**Improvements:** See `IMPROVEMENTS.md` for changelog
