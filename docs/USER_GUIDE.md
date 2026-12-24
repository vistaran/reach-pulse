# User guide

This guide walks through the screens in Vistaran Reach Pulse after you sign in.

## Sign in

1. Open the app and enter your email and password.
2. Inactive or suspended accounts cannot sign in.
3. Use **Sign out** in the sidebar when you are done.

Local seeded accounts are listed in [Quick start](QUICK_START.md).

## Dashboard

Use the date range control to switch among today, yesterday, 7 days, 30 days, and 90 days.

The dashboard shows:

- Total sent, delivered, unique opens, and unique clicks
- Daily sending and delivery volume
- Amazon SES account health and quota
- Active deliverability alerts
- Recent campaigns

## Contacts

1. Open **Contacts**.
2. Search by email, name, or company.
3. Click **Add Contact** to create a recipient with name, company, and an optional group.
4. Click **Import CSV** to upload a file with headers:

   ```csv
   email,first_name,last_name,company,job_title,country,city
   ```

5. Review the import report for imported, duplicate, invalid, and suppressed rows.
6. Delete a contact when it should leave the active list.

Suppressed addresses are not added as mailable contacts.

## Groups

1. Open **Groups**.
2. Create a group with a name and optional description.
3. Open a group to add or remove members.
4. Delete a group when it is no longer needed.

Campaigns can target one or more groups, or all eligible contacts when no group is selected.

## Templates

1. Open **Templates**.
2. Create a template in the visual editor, or clone a seeded template into your drafts.
3. Copy merge variables from the editor toolbar, for example `{{first_name}}` and `{{unsubscribe_url}}`.
4. Preview, edit, or delete templates you own.

Published templates can be cloned by other users on the team.

## Sender identities

1. Open **Sender Identities**.
2. Super Admins and Managers can add a sender and start Amazon SES verification.
3. Sync verification and DKIM status after DNS or SES updates.
4. Super Admins can delete a sender.

Employees can send only from senders assigned to them.

## Campaigns

1. Open **Campaigns** and click **New Campaign**.
2. Enter a name, choose a sender, optionally pick a template, select target groups, and write the subject and HTML body.
3. Save the draft.
4. Launch the draft when the sender is verified and eligible recipients exist.
5. Pause a queued or sending campaign, or cancel a campaign that is not completed.
6. Open campaign details to review rates and per-recipient opens and clicks.

The queue worker must be running for launched campaigns to send.

## Deliverability

1. Open **Deliverability**.
2. Review the domain health score and SPF / DKIM / DMARC badges.
3. Click **Run DNS Check** to refresh SPF, DMARC, and MX results.
4. Resolve alerts after the underlying issue is handled.

## Suppressions

1. Open **Suppressions**.
2. Add an email that should never receive mail.
3. Super Admins can remove a suppression.

Hard bounces, complaints, and unsubscribes are added automatically.

## AWS SES settings

Super Admins can open **AWS SES Settings** to review the account, region, configuration set, sending status, quota, and mock-mode banner, then sync quota from SES.

Live sending still requires the environment and DNS steps in [Amazon SES setup](AWS_SES_SETUP.md).

## Recommended first campaign

1. Confirm a verified sender.
2. Import a small opted-in contact list.
3. Clone a seeded template and adjust the copy.
4. Create a draft campaign targeting one group.
5. Launch the campaign with the queue worker running.
6. Watch delivery, opens, and clicks on the campaign details panel.
