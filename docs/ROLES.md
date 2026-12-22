# Roles and access

Reach Pulse uses three roles. Data access is scoped by ownership and manager relationships.

## Role summary

| Role | Data scope | Typical use |
| --- | --- | --- |
| **Super Admin** | Every record | Platform setup, SES settings, sender cleanup, suppression removal |
| **Manager** | Own records plus users whose `manager_id` is that manager | Team campaigns, contacts, groups, and templates |
| **Employee** | Own records only | Personal outreach lists and campaigns |

## What every signed-in user can do

- Sign in, restore a session, and sign out
- View the dashboard for records in their scope
- Create, launch, pause, cancel, and monitor campaigns
- Add, import, search, and delete contacts in their scope
- Create and manage groups
- Create, clone, preview, and manage templates in their scope
- View suppressions and add a manual suppression
- View deliverability status, run DNS checks, and resolve alerts
- Sync sender verification status for senders they can access

## Manager extras

- See team campaigns, contacts, groups, and templates
- Create sender identities
- See the full sender list

Managers and employees can launch a campaign only from a sender assigned to them.

## Super Admin extras

- Access **AWS SES Settings**
- Delete sender identities
- Remove suppressions
- Send from any sender
- View Horizon outside the local environment

## Seeded local users

| Role | Email |
| --- | --- |
| Super Admin | `admin@vistaran.com` |
| Manager | `manager@vistaran.com` |
| Employee | `vandanaba@vistaran.com` |

User creation, role assignment, and password-reset screens are not part of the current UI. Accounts are created in the database or seeder.

See [Security and compliance](SECURITY.md) for authentication controls.
