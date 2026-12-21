<?php

namespace Database\Seeders;

use App\Models\AwsSesAccount;
use App\Models\Role;
use App\Models\SenderIdentity;
use App\Models\SendingDomain;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $superAdminRole = Role::firstOrCreate(
            ['name' => 'super_admin'],
            ['display_name' => 'Super Admin', 'description' => 'Complete application access']
        );

        $managerRole = Role::firstOrCreate(
            ['name' => 'manager'],
            ['display_name' => 'Manager', 'description' => 'Team campaign and contact management']
        );

        $employeeRole = Role::firstOrCreate(
            ['name' => 'employee'],
            ['display_name' => 'Employee', 'description' => 'Own campaigns, contacts, and templates']
        );

        $admin = User::firstOrCreate(
            ['email' => 'admin@vistaran.com'],
            [
                'name' => 'System Administrator',
                'password' => Hash::make('Admin@123456'),
                'role_id' => $superAdminRole->id,
                'status' => 'active',
            ]
        );

        $manager = User::firstOrCreate(
            ['email' => 'manager@vistaran.com'],
            [
                'name' => 'Manager',
                'password' => Hash::make('Manager@123456'),
                'role_id' => $managerRole->id,
                'status' => 'active',
            ]
        );

        $employee1 = User::firstOrCreate(
            ['email' => 'vandanaba@vistaran.com'],
            [
                'name' => 'Vandanaba',
                'password' => Hash::make('Employee@123456'),
                'role_id' => $employeeRole->id,
                'manager_id' => $manager->id,
                'status' => 'active',
            ]
        );

        $employee2 = User::firstOrCreate(
            ['email' => 'sales.rep@vistaran.com'],
            [
                'name' => 'Sales Team',
                'password' => Hash::make('Employee@123456'),
                'role_id' => $employeeRole->id,
                'manager_id' => $manager->id,
                'status' => 'active',
            ]
        );

        $sesAccount = AwsSesAccount::firstOrCreate(
            ['name' => 'Primary Vistaran SES'],
            [
                'region' => config('ses.default_region', 'us-east-1'),
                'configuration_set' => config('ses.default_configuration_set', 'vistaran-tracking'),
                'is_default' => true,
                'is_active' => true,
                'production_access' => false,
                'sending_enabled' => true,
                'daily_quota' => 50000,
                'max_send_rate' => 14,
            ]
        );

        $domain = SendingDomain::firstOrCreate(
            ['domain' => 'vistaran.com'],
            [
                'aws_ses_account_id' => $sesAccount->id,
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
                'spf_status' => 'valid',
                'dmarc_status' => 'valid',
                'health_score' => 95,
            ]
        );

        $outreachSender = SenderIdentity::firstOrCreate(
            ['email' => 'outreach@vistaran.com'],
            [
                'aws_ses_account_id' => $sesAccount->id,
                'sending_domain_id' => $domain->id,
                'display_name' => 'Vandanaba',
                'reply_to_email' => 'outreach@vistaran.com',
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
                'status' => 'active',
                'daily_limit' => 2000,
            ]
        );

        $managerSender = SenderIdentity::firstOrCreate(
            ['email' => 'manager@vistaran.com'],
            [
                'aws_ses_account_id' => $sesAccount->id,
                'sending_domain_id' => $domain->id,
                'display_name' => 'Manager',
                'reply_to_email' => 'manager@vistaran.com',
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
                'status' => 'active',
                'daily_limit' => 2000,
            ]
        );

        $salesSender = SenderIdentity::firstOrCreate(
            ['email' => 'sales@vistaran.com'],
            [
                'aws_ses_account_id' => $sesAccount->id,
                'sending_domain_id' => $domain->id,
                'display_name' => 'Sales Team',
                'reply_to_email' => 'sales@vistaran.com',
                'verification_status' => 'verified',
                'dkim_status' => 'verified',
                'status' => 'active',
                'daily_limit' => 2000,
            ]
        );

        $employee1->senderIdentities()->syncWithoutDetaching([$outreachSender->id => ['is_default' => true]]);
        $manager->senderIdentities()->syncWithoutDetaching([$managerSender->id => ['is_default' => true]]);
        $employee2->senderIdentities()->syncWithoutDetaching([$salesSender->id => ['is_default' => true]]);

        // Predefined Clonable Email Templates
        $templates = [
            [
                'name' => 'B2B Cold Outreach - Introduction',
                'category' => 'outreach',
                'subject' => 'Quick question for {{company}}',
                'html_content' => '<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc;padding:32px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;"><tr><td align="center"><table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;"><tr><td style="padding:24px 32px;border-bottom:1px solid #f1f5f9;"><span style="display:inline-block;background-color:#eff6ff;color:#1d4ed8;font-size:12px;font-weight:600;padding:4px 10px;border-radius:999px;">Vistaran Reach Pulse</span></td></tr><tr><td style="padding:32px;color:#1e293b;font-size:15px;line-height:1.7;"><p style="margin:0 0 16px;">Hi {{first_name | default: "there"}},</p><p style="margin:0 0 16px;">I noticed the work <strong>{{company | default: "your team"}}</strong> is doing and wanted to reach out briefly.</p><div style="background-color:#f8fafc;border-left:4px solid #2563eb;padding:16px 20px;margin:20px 0;border-radius:0 6px 6px 0;"><p style="margin:0;font-size:14px;color:#334155;">We help B2B teams streamline outbound email operations with <strong>verified SES deliverability</strong>, automated bounce protection, and real-time campaign analytics.</p></div><p style="margin:0 0 24px;">Would you be open to a quick 10-minute chat this week to see if it fits your workflow?</p><p style="margin:0 0 28px;"><a href="{{website | default: \"https://vistaran.com\"}}" style="display:inline-block;background-color:#2563eb;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:12px 24px;border-radius:6px;">Book a 10-Min Intro</a></p><p style="margin:0;font-size:14px;color:#475569;">Best regards,<br/><strong style="color:#0f172a;">Vistaran Outreach Team</strong></p></td></tr><tr><td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">Vistaran Technologies &bull; <a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a></td></tr></table></td></tr></table>',
                'plain_text_content' => "Hi {{first_name}},\n\nI noticed the work {{company}} is doing and wanted to reach out briefly.\n\nWould you be open to a quick 10-minute chat this week?\n\nBest regards,\nVistaran Outreach Team",
            ],
            [
                'name' => 'Follow-Up - Quick Check-In',
                'category' => 'follow-up',
                'subject' => 'Following up on my previous note',
                'html_content' => '<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc;padding:32px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;"><tr><td align="center"><table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;"><tr><td style="background-color:#0f172a;padding:20px 32px;"><span style="color:#ffffff;font-size:16px;font-weight:600;">Quick Follow-Up</span></td></tr><tr><td style="padding:32px;color:#1e293b;font-size:15px;line-height:1.7;"><p style="margin:0 0 16px;">Hi {{first_name | default: "there"}},</p><p style="margin:0 0 16px;">Just floating this back to the top of your inbox in case my last note got buried.</p><p style="margin:0 0 24px;">If now isn\'t the right time for <strong>{{company | default: "your team"}}</strong>, no worries at all-just let me know and I\'ll close the loop.</p><p style="margin:0 0 24px;"><a href="{{website | default: \"https://vistaran.com\"}}" style="display:inline-block;background-color:#0f172a;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:11px 22px;border-radius:6px;">Reply or View Details</a></p><p style="margin:0;font-size:14px;color:#475569;">Best,<br/><strong style="color:#0f172a;">Vistaran Team</strong></p></td></tr><tr><td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">Vistaran Technologies &bull; <a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a></td></tr></table></td></tr></table>',
                'plain_text_content' => "Hi {{first_name}},\n\nJust floating this back to the top of your inbox in case it got buried.\n\nBest,\nVistaran Team",
            ],
            [
                'name' => 'Product Launch & Announcement',
                'category' => 'marketing',
                'subject' => 'Introducing our newest release for {{company}}',
                'html_content' => '<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f1f5f9;padding:32px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;"><tr><td align="center"><table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;"><tr><td style="background-color:#2563eb;color:#ffffff;padding:32px;text-align:center;"><p style="margin:0 0 8px;font-size:12px;text-transform:uppercase;letter-spacing:1px;color:#bfdbfe;">New Release</p><h1 style="margin:0;font-size:24px;font-weight:700;">What\'s New at Vistaran</h1></td></tr><tr><td style="padding:32px;color:#1e293b;font-size:15px;line-height:1.7;"><p style="margin:0 0 16px;">Hi {{first_name | default: "there"}},</p><p style="margin:0 0 20px;">We\'re excited to share our latest platform updates designed to help <strong>{{company | default: "your team"}}</strong> reach more customers reliably.</p><table width="100%" cellpadding="0" cellspacing="0" style="margin:20px 0;background-color:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;"><tr><td style="padding:16px 20px;font-size:14px;color:#334155;">&#10003; <strong>Real-time Deliverability Checks:</strong> SPF, DKIM &amp; DMARC monitoring<br/>&#10003; <strong>Smart Suppression:</strong> Automatic hard-bounce &amp; complaint protection<br/>&#10003; <strong>Campaign Analytics:</strong> Open, click, and delivery tracking</td></tr></table><p style="text-align:center;margin:28px 0;"><a href="{{website | default: \"https://vistaran.com\"}}" style="display:inline-block;background-color:#2563eb;color:#ffffff;padding:13px 28px;text-decoration:none;border-radius:6px;font-weight:600;font-size:14px;">Explore What\'s New</a></p><p style="margin:0;font-size:14px;color:#475569;">Thanks for being with us,<br/><strong style="color:#0f172a;">The Vistaran Team</strong></p></td></tr><tr><td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">Vistaran Technologies &bull; <a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a></td></tr></table></td></tr></table>',
                'plain_text_content' => "Hi {{first_name}},\n\nWe're excited to share our latest platform updates for {{company}}.\n\nThe Vistaran Team",
            ],
            [
                'name' => 'Welcome & Onboarding',
                'category' => 'onboarding',
                'subject' => 'Welcome aboard, {{first_name | default: "friend"}}!',
                'html_content' => '<table width="100%" cellpadding="0" cellspacing="0" style="background-color:#f8fafc;padding:32px 16px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;"><tr><td align="center"><table width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;"><tr><td style="background-color:#059669;padding:28px 32px;color:#ffffff;"><h1 style="margin:0;font-size:22px;font-weight:700;">Welcome to Vistaran!</h1><p style="margin:6px 0 0;font-size:14px;color:#d1fae5;">Let\'s get your outreach workspace ready.</p></td></tr><tr><td style="padding:32px;color:#1e293b;font-size:15px;line-height:1.7;"><p style="margin:0 0 16px;">Hi {{first_name | default: "there"}},</p><p style="margin:0 0 20px;">We\'re thrilled to have you and <strong>{{company | default: "your team"}}</strong> with us. Here are 3 quick steps to get started:</p><table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 24px;"><tr><td style="padding:10px 14px;background-color:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;font-size:14px;color:#166534;"><strong>1.</strong> Verify your sender identity<br/><strong>2.</strong> Import your first contact list<br/><strong>3.</strong> Launch your first campaign</td></tr></table><p style="margin:0 0 24px;"><a href="{{website | default: \"https://vistaran.com\"}}" style="display:inline-block;background-color:#059669;color:#ffffff;text-decoration:none;font-weight:600;font-size:14px;padding:12px 24px;border-radius:6px;">Go to Dashboard</a></p><p style="margin:0;font-size:14px;color:#475569;">Cheers,<br/><strong style="color:#0f172a;">Vistaran Onboarding</strong></p></td></tr><tr><td style="background-color:#f8fafc;padding:18px 32px;border-top:1px solid #e2e8f0;font-size:12px;color:#64748b;text-align:center;">Vistaran Technologies &bull; <a href="{{unsubscribe_url}}" style="color:#475569;text-decoration:underline;">Unsubscribe</a></td></tr></table></td></tr></table>',
                'plain_text_content' => "Welcome to Vistaran!\n\nHi {{first_name}}, we're thrilled to have you with us.",
            ],
        ];

        foreach ($templates as $tpl) {
            \App\Models\EmailTemplate::updateOrCreate(
                ['name' => $tpl['name']],
                [
                    'owner_id' => $admin->id,
                    'category' => $tpl['category'],
                    'subject' => $tpl['subject'],
                    'html_content' => $tpl['html_content'],
                    'plain_text_content' => $tpl['plain_text_content'],
                    'is_draft' => false,
                ]
            );
        }
    }
}
