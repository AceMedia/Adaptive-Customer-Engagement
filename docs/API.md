# Leads API and webhooks

Other systems can read and add leads, look up who covers a postcode, and be told when a lead changes.

Base address: `https://your-site.example/wp-json/adaptive-customer-engagement/v1`

## Signing in

Use a WordPress **application password** (Users → Profile → Application Passwords) for a user who can manage the plugin (the `manage_ace_engagement` capability; administrators have it). Send it as HTTP Basic authentication over HTTPS.

```bash
curl -u "username:xxxx xxxx xxxx xxxx xxxx xxxx" https://your-site.example/wp-json/adaptive-customer-engagement/v1/leads
```

Create a separate user for each system so access can be withdrawn one at a time.

## Leads

### `GET /leads`

| Parameter | Meaning |
|---|---|
| `status` | `new`, `contacted` or `closed` |
| `outcome` | `won` or `lost` |
| `kind` | `hot` or `warm` |
| `person` | Salesperson ID; `0` for leads nobody owns |
| `territory` | Area ID |
| `group` | Product type slug |
| `brand` | Brand slug |
| `search` | Matches company, name, email or postcode |
| `since` | Only leads changed at or after this time (ISO 8601) |
| `page`, `per_page` | Paging; `per_page` is 50 by default, 100 at most |

Returns `{ "leads": [...], "page": 1, "per_page": 50, "next_page": 2 }`. `next_page` is `null` on the last page.

To keep another system in step, call with `since` set to the time of your last call and follow `next_page`.

### `GET /leads/{id}`

One lead.

### `POST /leads`

Raise a lead. It is routed to a salesperson and emailed exactly as a lead from the website would be.

```json
{
  "source_ref": "crm-48213",
  "kind": "hot",
  "postcode": "AB1 2CD",
  "country": "GB",
  "product_type": "example-type",
  "brand": "example-brand",
  "contact": { "name": "Sam Lee", "company": "Example Ltd", "email": "sam@example.com", "phone": "01234 567890" },
  "summary": "Asked for a call about a bulk order."
}
```

At least one contact detail is required. `source_ref` is your own reference: sending the same one twice returns `409` instead of a duplicate. If you leave it out, one is made for you. Returns `201` with the lead.

### `PUT /leads/{id}`

Any of:

```json
{ "status": "contacted", "outcome": "won", "person_id": 3, "note": "Ordered by phone." }
```

`outcome` (`won` or `lost`) closes the lead. Setting `status` to `new` or `contacted` reopens it and clears the outcome. `person_id` `0` removes the owner. Returns the lead.

### The lead

```json
{
  "id": 17,
  "kind": "hot",
  "status": "closed",
  "outcome": "won",
  "source": "form",
  "source_ref": "form-123",
  "postcode": "AB1 2CD",
  "product_type": "example-type",
  "brand": "example-brand",
  "contact": { "name": "Sam Lee", "email": "sam@example.com", "phone": "", "company": "Example Ltd" },
  "summary": "",
  "reasons": ["enquiry"],
  "item_count": 0,
  "order_total": 0,
  "order_id": null,
  "existing_client": false,
  "salesperson": { "id": 3, "name": "Alex Reed", "email": "alex@example.com" },
  "territory_id": 5,
  "notes": [ { "at": "2026-12-24T09:30:00+00:00", "by": "Alex Reed", "text": "Ordered by phone." } ],
  "contacted_at": "2026-12-24T09:30:00+00:00",
  "reminded_at": null,
  "escalated_at": null,
  "created_at": "2026-12-23T14:02:11+00:00",
  "updated_at": "2026-12-24T09:30:00+00:00"
}
```

All times are UTC.

## Salespeople, areas and routing

- `GET /salespeople`: each person with their product types, brands and whether they are away.
- `GET /territories`: each area with its postcodes and who covers which product type.
- `GET /route?postcode=AB1+2CD&product=example-type&brand=example-brand`: who would get a lead for that postcode, and why.

## Webhooks

Set an address under **Sales territories → Leads → Lead settings → Send leads to another system**. The plugin then posts JSON to it:

| Event | When |
|---|---|
| `lead.created` | A lead is raised from the website, an order or the API |
| `lead.updated` | Its status, outcome, owner or notes change |
| `test` | You press **Send a test** |

```json
{ "event": "lead.created", "sent_at": "2026-12-24T09:30:00+00:00", "site": "https://your-site.example", "lead": { } }
```

Headers:

- `X-ACE-Event`: the event name.
- `X-ACE-Timestamp`: Unix time the request was signed.
- `X-ACE-Signature`: `sha256=` followed by the HMAC-SHA256 of `<timestamp>.<raw body>`, keyed with the signing secret shown in the settings.

Check the signature before trusting a request, and reject timestamps more than a few minutes old:

```php
$expected = 'sha256=' . hash_hmac( 'sha256', $_SERVER['HTTP_X_ACE_TIMESTAMP'] . '.' . $raw_body, $secret );
$genuine  = hash_equals( $expected, $_SERVER['HTTP_X_ACE_SIGNATURE'] ) && abs( time() - (int) $_SERVER['HTTP_X_ACE_TIMESTAMP'] ) < 300;
```

Answer with any `2xx` status within 10 seconds. Anything else is tried again up to three more times, after 5, 20 and 45 minutes. The last 20 deliveries are listed in the settings. Events are sent by WordPress's scheduler, so they arrive shortly after the change, not in the same instant, and may arrive out of order: use `updated_at` to decide which is newer.

The address must be reachable from the public internet; private and loopback addresses are refused.

## For developers on the same site

```php
add_action( 'ace_sales_lead_raised', function ( array $lead, array $route ) { /* new lead */ }, 10, 2 );
add_action( 'ace_sales_lead_updated', function ( array $lead ) { /* status, outcome, owner or note changed */ } );
```
