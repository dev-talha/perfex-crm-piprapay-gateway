# PipraPay Gateway for Perfex CRM

This package is a Perfex CRM **module-style** payment gateway.

## Install

1. Upload the `piprapay_gateway` folder into your Perfex CRM `modules/` directory.
2. Go to **Setup > Modules** and activate **PipraPay Gateway**.
3. Go to **Setup > Settings > Payment Gateways > PipraPay**.
4. Set:
   - API Key
   - Base URL (`https://sandbox.piprapay.com` for sandbox, or your live PipraPay host)
   - Currency
5. Enable the gateway.

## URLs used by the module

- Return URL: `/piprapay_gateway/piprapay/verify_payment`
- Webhook URL: `/piprapay_gateway/piprapay/webhook/{key}`

## Notes

- The module registers the payment gateway using Perfex module hooks.
- The webhook route is added to the CSRF exclude list during app init.
- Verification is idempotent: an existing transaction ID will not be added twice.
