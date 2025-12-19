# Razorpay API Module - Comprehensive Error Handling & Flow Documentation

## Overview
This module provides secure, production-ready REST API endpoints for Razorpay payment integration in decoupled Drupal applications.

---

## Success & Failure Flows

### 1. ORDER CREATION FLOW

#### Success Path:
```
Next.js → POST /api/razorpay/order
         ↓
    Validate amount (>0, <10 crore)
         ↓
    Validate currency (INR/USD/EUR/GBP)
         ↓
    Call Razorpay API
         ↓
    Return { success: true, order: {...}, key_id: "rzp_xxx" }
```

#### Possible Failures:

| Error | Cause | HTTP Code | Response |
|-------|-------|-----------|----------|
| **Missing Amount** | `amount` field not provided | 400 | `{ error: "Amount is required" }` |
| **Invalid Amount** | Non-numeric or <=0 | 400 | `{ error: "Amount must be greater than zero" }` |
| **Amount Too Large** | >10,00,00,000 INR | 400 | `{ error: "Amount exceeds maximum limit" }` |
| **Invalid Currency** | Not in allowed list | 400 | `{ error: "Invalid currency. Allowed: INR, USD..." }` |
| **API Keys Missing** | Not configured | 500 | `{ error: "Razorpay API keys are not configured" }` |
| **Razorpay API Error** | Network/API failure | 400 | `{ error: "Unable to create order. Please contact support" }` |
| **Permission Denied** | User lacks permission | 403 | `{ error: "Access denied to Razorpay API" }` |

**How to Handle (Frontend):**
```javascript
try {
  const response = await createOrder(500);
  if (response.success) {
    // Proceed with Razorpay checkout
  }
} catch (error) {
  if (error.status === 400) {
    // Show validation error to user
    showError(error.message);
  } else if (error.status === 500) {
    // Show generic error, log for admin
    showError("Service temporarily unavailable");
  }
}
```

---

### 2. PAYMENT VERIFICATION FLOW

#### Success Path:
```
User completes payment → Razorpay returns payment details
         ↓
Next.js → POST /api/razorpay/verify
         {
           razorpay_order_id,
           razorpay_payment_id,
           razorpay_signature
         }
         ↓
    Verify signature using Razorpay SDK
         ↓
    Dispatch "payment_success" event
         ↓
    Check if payment node exists
         ↓
    Create/Skip payment node
         ↓
    Return { success: true, message: "Payment verified" }
```

#### Possible Failures:

| Error | Cause | HTTP Code | Response | Action |
|-------|-------|-----------|----------|--------|
| **Missing Fields** | order_id/payment_id/signature missing | 400 | `{ error: "razorpay_order_id is required" }` | Show error to user |
| **Invalid Signature** | Signature verification failed | 400 | `{ success: false, error_code: "INVALID_SIGNATURE" }` | **CRITICAL** - Log fraud attempt, notify admin |
| **Verification Error** | SDK/service error | 500 | `{ error_code: "VERIFICATION_ERROR" }` | Show "Contact support" |
| **Permission Denied** | No access | 403 | `{ error: "Access denied" }` | Redirect to login |

**How to Handle (Frontend):**
```javascript
const verifyPayment = async (paymentData) => {
  try {
    const result = await fetch('/api/razorpay/verify', {
      method: 'POST',
      body: JSON.stringify(paymentData)
    });
    
    const data = await result.json();
    
    if (data.success) {
      // Show success, redirect to thank you page
      showSuccess("Payment successful!");
      router.push('/order-confirmation');
    } else {
      if (data.error_code === 'INVALID_SIGNATURE') {
        // Critical - potential fraud
        showError("Payment verification failed. Contact support.");
      } else {
        showError(data.message);
      }
    }
  } catch (error) {
    showError("Network error. Please refresh and check payment status.");
  }
};
```

---

### 3. WEBHOOK PROCESSING FLOW

#### Success Path:
```
Razorpay → POST /api/razorpay/webhook
          Headers: { X-Razorpay-Signature: "..." }
          Body: { event: "payment.captured", payload: {...} }
         ↓
    Verify webhook signature
         ↓
    Check if webhook already processed (replay protection)
         ↓
    Dispatch "webhook_received" event
         ↓
    Route to specific handler (payment.captured/failed/etc.)
         ↓
    Check for existing payment node
         ↓
    Create/Update payment node
         ↓
    Execute business logic (email, fulfillment, etc.)
         ↓
    Mark webhook as processed
         ↓
    Return { status: "success" } (200 OK)
```

#### Possible Failures:

| Error | Cause | Response | Handling |
|-------|-------|----------|----------|
| **Missing Signature** | Header not provided | 400 | Store in failed_webhooks table, alert admin |
| **Invalid Signature** | Tampered webhook | 400 | **CRITICAL** - Potential security breach, log IP |
| **Webhook Secret Not Configured** | Missing config | 400 | Alert admin immediately |
| **Invalid Payload** | Missing event/payload fields | 400 | Store for manual review |
| **Webhook Replay** | Same webhook_id processed before | Skip silently | Log info, return 200 (prevent Razorpay retries) |
| **Database Error** | Can't create payment node | 200* | Store in failed_webhooks, queue for retry |
| **Business Logic Error** | Email/fulfillment fails | 200* | Payment node created, queue task for retry |

*_Returns 200 to prevent Razorpay from retrying (we handle retry internally)_

**Webhook Retry Mechanism:**
```
Failed webhook stored in razorpay_failed_webhooks table
         ↓
Cron job runs every 15 minutes
         ↓
Fetch webhooks with status='failed' AND retry_count < 5
         ↓
Attempt reprocessing
         ↓
If success: Mark status='resolved'
If fail again: Increment retry_count
If retry_count >= 5: Mark status='manual_review_needed'
```

---

### 4. PAYMENT STATUS CHECK FLOW

#### Success Path:
```
Next.js polls → GET /api/razorpay/status/{payment_id}
         ↓
    Validate payment_id format (pay_xxxxx)
         ↓
    Check database first (fast)
         ↓
    If not found, fetch from Razorpay API
         ↓
    Return { success: true, status: "captured", amount: 500 }
```

#### Possible Failures:

| Error | Cause | HTTP Code | Response |
|-------|-------|-----------|----------|
| **Invalid Payment ID** | Wrong format | 404 | `{ error: "Invalid payment ID format" }` |
| **Payment Not Found** | Doesn't exist anywhere | 404 | `{ error: "Payment not found" }` |
| **API Error** | Razorpay API down | 500 | `{ error_code: "FETCH_ERROR" }` |

**How to Use (Frontend):**
```javascript
const checkPaymentStatus = async (paymentId) => {
  const maxRetries = 10;
  let retries = 0;
  
  const poll = async () => {
    const response = await fetch(`/api/razorpay/status/${paymentId}`);
    const data = await response.json();
    
    if (data.status === 'captured') {
      showSuccess("Payment confirmed!");
      return true;
    } else if (data.status === 'failed') {
      showError("Payment failed");
      return false;
    } else if (retries < maxRetries) {
      retries++;
      setTimeout(poll, 2000); // Retry after 2 seconds
    } else {
      showWarning("Still processing. You'll receive email confirmation.");
    }
  };
  
  poll();
};
```

---

## Common Error Scenarios & Solutions

### Scenario 1: User closes browser after payment
**Problem:** Payment successful but verification never reaches backend  
**Solution:** Webhook handles it → payment node created → Send confirmation email  
**User Action:** Check email or poll payment status

### Scenario 2: Webhook arrives before frontend verification
**Problem:** Duplicate payment node creation  
**Solution:** Duplicate prevention checks payment_id before creating  
**Result:** Webhook creates node, verify endpoint skips

### Scenario 3: Both webhook AND verify create nodes
**Problem:** Race condition  
**Solution:** Database query with payment_id checks existence  
**Result:** Only one node created, second attempt skips

### Scenario 4: Invalid signature sent to verify endpoint
**Problem:** Potential fraud or implementation error  
**Solution:** Log warning, return error, do NOT create payment node  
**Action:** Review logs for suspicious activity

### Scenario 5: Webhook signature verification fails
**Problem:** Tampered webhook or wrong webhook secret  
**Solution:** Reject with 400, log IP address, alert security team  
**Action:** Investigate immediately - potential attack

### Scenario 6: Payment node creation fails
**Problem:** Database down or missing content type  
**Solution:** Store in failed_webhooks table, retry via cron  
**Action:** Fix database/content type, reprocess failed webhooks

### Scenario 7: Razorpay API is down during order creation
**Problem:** Can't create order  
**Solution:** Return error to frontend  
**User Action:** Show "Service temporarily unavailable" message

### Scenario 8: Email service fails after successful payment
**Problem:** Payment processed but no confirmation email  
**Solution:** Payment node created successfully, queue email for retry  
**Action:** Cron job resends failed emails

---

## Required Content Type Configuration

Create "Payment" content type with these fields:

| Field Name | Machine Name | Type | Required | Notes |
|------------|--------------|------|----------|-------|
| Razorpay Order ID | `field_razorpay_order_id` | Text | Yes | Indexed |
| Razorpay Payment ID | `field_razorpay_payment_id` | Text | Yes | **Unique**, Indexed |
| Payment Amount | `field_payment_amount` | Number (decimal) | Yes | 2 decimals |
| Payment Method | `field_payment_method` | Text | No | card/upi/netbanking |
| Payment Status | `field_payment_status` | List | Yes | captured/failed/refunded |
| Customer Email | `field_customer_email` | Email | No | |
| Customer Contact | `field_customer_contact` | Telephone | No | |
| Error Code | `field_error_code` | Text | No | For failed payments |
| Error Description | `field_error_description` | Text (long) | No | For failed payments |
| Error Source | `field_error_source` | Text | No | customer/merchant/bank |
| Error Step | `field_error_step` | Text | No | authorization/payment |
| Error Reason | `field_error_reason` | Text | No | payment_cancelled/etc |

---

## Security Best Practices

1. **Never expose API secret** - Only stored in backend config
2. **Always verify signatures** - Both payment and webhook
3. **Use HTTPS only** - No plain HTTP in production
4. **Rate limit API endpoints** - Prevent abuse
5. **Log suspicious activity** - Invalid signatures, unusual patterns
6. **Validate all inputs** - Amount, currency, IDs
7. **Use webhook secret** - Prevent webhook spoofing
8. **Implement replay protection** - Track processed webhook IDs
9. **Sanitize user data** - Before storing in database
10. **Monitor failed webhooks** - Investigate patterns

---

## Monitoring & Alerts

### Critical Alerts (Immediate Action):
- Webhook signature verification failures (>5 per hour)
- Payment verification signature failures (>3 per hour)
- API key configuration errors
- Failed webhook count >50

### Warning Alerts (Review within 24h):
- Failed webhook retries exhausted (>10)
- Payment status fetch errors (>20 per hour)
- Order creation failures (>10% failure rate)

### Logs to Monitor:
```bash
# Check Razorpay logs
drush watchdog:show --filter=razorpay_api

# Check failed webhooks
SELECT * FROM razorpay_failed_webhooks WHERE status='failed';

# Check signature verification failures
drush watchdog:show --filter=razorpay_api --severity=warning
```

---

## Testing Scenarios

### Test Case 1: Successful Payment Flow
1. Create order → Verify order created
2. Simulate payment → Verify signature valid
3. Call verify endpoint → Verify payment node created
4. Webhook arrives → Verify node updated, not duplicated

### Test Case 2: Failed Payment
1. Create order
2. Simulate failed payment
3. Webhook with payment.failed → Verify failure node created
4. Check error fields populated

### Test Case 3: Webhook Replay Attack
1. Process webhook once → Success
2. Send same webhook again → Skipped (already processed)
3. Verify only one payment node exists

### Test Case 4: Invalid Signature
1. Send verify request with wrong signature
2. Verify returns error
3. Verify no payment node created
4. Verify warning logged

---

This comprehensive error handling ensures your payment system is production-ready, secure, and resilient to failures! 🚀
