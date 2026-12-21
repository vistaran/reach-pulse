# Amazon SES v2 Setup Guide

## 1. Local Development (Mock Mode)
By default, `SES_MOCK_MODE=true` in `backend/.env` allows running and testing the entire platform without AWS credentials. All email sends are simulated and logged.

## 2. Production AWS SES v2 Configuration
1. **Verify Sending Domain**: Add your domain (e.g., `vistaran.com`) in Amazon SES and publish the 3 CNAME DKIM records, SPF TXT record, and DMARC TXT record.
2. **Create Configuration Set**: Create a configuration set (e.g., `vistaran-tracking`) with Event Destinations for `Send`, `Delivery`, `Bounce`, `Complaint`, `Reject`, `Open`, and `Click` pointing to an SNS topic.
3. **IAM Permissions**: Attach `ses:SendEmail`, `ses:GetAccount`, `ses:CreateEmailIdentity`, `ses:GetEmailIdentity` to your IAM user or role.
4. **Update `.env`**:
   ```env
   SES_MOCK_MODE=false
   AWS_ACCESS_KEY_ID=your_key
   AWS_SECRET_ACCESS_KEY=your_secret
   AWS_DEFAULT_REGION=us-east-1
   AWS_SES_CONFIGURATION_SET=vistaran-tracking
   ```
