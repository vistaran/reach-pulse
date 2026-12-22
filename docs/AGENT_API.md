# Agent API

The Agent API lets an external assistant read campaign tracking data and manage contacts. Authenticate with `X-Api-Key` or a Bearer token that matches `AGENT_API_KEY`.

Requests are throttled to 60 per minute. If `AGENT_API_KEY` is empty, the API returns `503`.

Base URL example: `https://your-domain.com/api`

## Tracking

```http
GET /api/agent/tracking
X-Api-Key: your-agent-key
```

Optional query parameters:

| Parameter | Description |
| --- | --- |
| `status` | Filter campaigns by status |
| `campaign_id` | Return one campaign |
| `limit` | 1 to 100, default 50 |

The response includes generated time, KPI totals, and per-campaign tracking without HTML bodies.

## List contacts

```http
GET /api/agent/contacts?search=acme&status=active&owner_email=admin@vistaran.com
X-Api-Key: your-agent-key
```

Optional filters: `search`, `status`, `owner_email`, `group_id`, `per_page` (1 to 100).

## Add one contact

```http
POST /api/agent/contacts
X-Api-Key: your-agent-key
Content-Type: application/json

{
  "owner_email": "admin@vistaran.com",
  "email": "alex@example.com",
  "first_name": "Alex",
  "last_name": "Shah",
  "company": "Example Co",
  "group_id": 1
}
```

`owner_email` and `email` are required. Suppressed or duplicate emails are rejected.

## Bulk add contacts

```http
POST /api/agent/contacts/bulk
X-Api-Key: your-agent-key
Content-Type: application/json

{
  "owner_email": "admin@vistaran.com",
  "group_id": 1,
  "contacts": [
    { "email": "alex@example.com", "first_name": "Alex" },
    { "email": "sam@example.com", "company": "Example Co" }
  ]
}
```

Maximum 500 contacts per request. The report includes imported, duplicate, invalid, and suppressed counts.

## Add contacts to a group

```http
POST /api/agent/groups/1/contacts
X-Api-Key: your-agent-key
Content-Type: application/json

{
  "emails": ["alex@example.com"],
  "contact_ids": [12]
}
```

Provide `emails`, `contact_ids`, or both. Contacts that are suppressed, inactive, or not opted in are skipped.

## Contact fields

Optional fields on create: `first_name`, `last_name`, `company`, `job_title`, `phone`, `website`, `country`, `city`.

New agent-created contacts are stored as `active` and `opted_in` with consent source `agent_api`.
