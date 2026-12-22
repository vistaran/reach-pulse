# Amazon SES v2 setup

Reach Pulse sends through Amazon SES v2. Local development can stay in mock mode until AWS is ready.

## 1. Local development (mock mode)

By default, `SES_MOCK_MODE=true` in `backend/.env` lets you run the platform without AWS credentials. Sends are simulated and logged.

The dashboard and SES settings page show when mock mode is active.

## 2. Production AWS SES v2 configuration

1. **Verify a sending domain**  
   Add the domain in Amazon SES and publish the DKIM CNAME records, SPF TXT record, and DMARC TXT record.

2. **Create a configuration set**  
   Create a configuration set such as `vistaran-tracking` with event destinations for `Send`, `Delivery`, `Bounce`, `Complaint`, `Reject`, `Open`, and `Click` pointing to an SNS topic.

3. **Point SNS at the app webhook**  
   Subscribe the topic to:

   ```text
   https://your-domain.com/api/webhooks/ses
   ```

   Set `AWS_SNS_TOPIC_ARN` so the app accepts notifications from that topic only.

4. **IAM permissions**  
   Allow `ses:SendEmail`, `ses:GetAccount`, `ses:CreateEmailIdentity`, and `ses:GetEmailIdentity`.

5. **Update `.env`**

   ```env
   SES_MOCK_MODE=false
   AWS_ACCESS_KEY_ID=your_key
   AWS_SECRET_ACCESS_KEY=your_secret
   AWS_DEFAULT_REGION=us-east-1
   AWS_SES_CONFIGURATION_SET=vistaran-tracking
   AWS_SNS_TOPIC_ARN=arn:aws:sns:us-east-1:123456789012:vistaran-ses-events
   ```

6. **Verify senders in the app**  
   Add sender identities, complete SES verification, then sync status from **Sender Identities**.

## 3. After go-live

- Confirm SPF, DKIM, and DMARC on the [Deliverability](USER_GUIDE.md#deliverability) page
- Watch bounce and complaint alerts
- Keep the suppression list intact
- Sync SES quota from **AWS SES Settings**

See [Security and compliance](SECURITY.md) for webhook and unsubscribe behavior.
