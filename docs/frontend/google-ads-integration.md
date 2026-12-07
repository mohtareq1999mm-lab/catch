# Google Ads Product Campaigns — Frontend Integration Guide

This guide documents the Admin API endpoints, request/response contracts, validation rules, and polling workflow for integrating Google Ads product campaigns in the frontend.

---

## Authentication & Headers

All endpoints require an authenticated admin/staff Sanctum token and are rate-limited under `throttle:admin`:

```http
Authorization: Bearer <sanctum_token>
Accept: application/json
Content-Type: application/json
```

Base URL prefix: `/api/v1`

---

## 1. Get Supported Campaign Types

Returns the list of supported Google Ads campaign types and whether they require ad text (`headlines` / `descriptions`). Use this to populate the campaign type selector dynamically.

- **Method & URL**: `GET /api/v1/google-ads/campaign-types`

### Success Response (`200 OK`)

```json
{
  "success": true,
  "message": "Fetched data successfully",
  "data": [
    {
      "value": "SEARCH",
      "label": "Search Campaign",
      "requires_ad_text": true
    },
    {
      "value": "DISPLAY",
      "label": "Display Campaign",
      "requires_ad_text": true
    },
    {
      "value": "SHOPPING",
      "label": "Shopping Campaign",
      "requires_ad_text": false
    },
    {
      "value": "PERFORMANCE_MAX",
      "label": "Performance Max Campaign",
      "requires_ad_text": true
    }
  ]
}
```

---

## 2. List Product Campaigns

Fetches all Google Ads campaigns created for a specific product, ordered newest first.

- **Method & URL**: `GET /api/v1/products/{productId}/google-ads`

### Success Response (`200 OK`)

```json
{
  "success": true,
  "message": "Fetched data successfully",
  "data": [
    {
      "id": 12,
      "product_id": 45,
      "campaign_type": "SEARCH",
      "google_budget_resource": "customers/1234567890/campaignBudgets/111",
      "google_campaign_id": "24574041740",
      "google_campaign_resource": "customers/1234567890/campaigns/24574041740",
      "google_ad_group_resource": "customers/1234567890/adGroups/333",
      "google_ad_resource": "customers/1234567890/adGroupAds/333~444",
      "daily_budget": 50,
      "product_url": "https://store.example.com/products/sidr-honey",
      "headlines": [
        "Buy Organic Sidr Honey",
        "Pure Kuwaiti Honey",
        "Fast Local Delivery"
      ],
      "descriptions": [
        "100% pure Sidr honey harvested fresh.",
        "Order online today with fast shipping."
      ],
      "campaign_settings": {
        "cpc_bid": 1.5,
        "keywords": ["sidr honey", "organic honey"]
      },
      "status": "ENABLED",
      "error_message": null,
      "created_at": "2026-12-07T08:00:00.000000Z",
      "updated_at": "2026-12-07T08:00:05.000000Z"
    }
  ]
}
```

---

## 3. Create & Queue a Product Campaign

Creates a local campaign record with status `PROCESSING` and queues `PublishGoogleAdJob` to publish it to Google Ads asynchronously.

- **Method & URL**: `POST /api/v1/products/{productId}/google-ads`

### Common Fields

| Field | Type | Required | Rules / Notes |
| --- | --- | --- | --- |
| `campaign_type` | `string` | No (default `SEARCH`) | One of: `SEARCH`, `DISPLAY`, `SHOPPING`, `PERFORMANCE_MAX` |
| `daily_budget` | `number` | Yes | Numeric, minimum `1` (account currency) |
| `cpc_bid` | `number` | No (default `1.00`) | Numeric, minimum `0.01` (used for `SEARCH`, `DISPLAY`, `SHOPPING`) |
| `product_url` | `string` | No | Valid URL, max `2048` chars. Auto-generated from `frontend_url + /products/{slug}` if omitted |

### Type-Specific Fields & Examples

#### A. `SEARCH` (Default)
- `headlines`: **Required**, `3–15` items, max `30` chars each
- `descriptions`: **Required**, `2–4` items, max `90` chars each
- `keywords`: Optional, array up to `20` items, max `80` chars each

```json
{
  "campaign_type": "SEARCH",
  "daily_budget": 50,
  "cpc_bid": 1.5,
  "headlines": ["Buy Organic Sidr Honey", "Pure Kuwaiti Honey", "Fast Local Delivery"],
  "descriptions": ["100% pure Sidr honey harvested fresh.", "Order online today with fast shipping."],
  "keywords": ["sidr honey", "organic honey"],
  "product_url": "https://store.example.com/products/sidr-honey"
}
```

#### B. `DISPLAY`
- `headlines`: **Required**, `1–5` items, max `30` chars each
- `descriptions`: **Required**, `1–5` items, max `90` chars each
- `long_headline`: **Required**, string, max `90` chars
- `business_name`: **Required**, string, max `25` chars

```json
{
  "campaign_type": "DISPLAY",
  "daily_budget": 30,
  "headlines": ["Sidr Honey Offer"],
  "long_headline": "Discover Authentic Kuwaiti Sidr Honey Delivered To Your Door",
  "descriptions": ["Fresh harvest delivered daily across Kuwait."],
  "business_name": "Meem Store"
}
```

#### C. `SHOPPING`
- `merchant_id`: **Required**, string, max `32` chars (Google Merchant Center ID)
- `sales_country`: Optional, 2-letter ISO code (e.g. `"KW"`, `"SA"`), defaults to `"KW"`
- `campaign_priority`: Optional, `0` (Low), `1` (Medium), or `2` (High)
- `headlines` / `descriptions`: Not required

```json
{
  "campaign_type": "SHOPPING",
  "daily_budget": 40,
  "merchant_id": "555666777",
  "sales_country": "KW",
  "campaign_priority": 2
}
```

#### D. `PERFORMANCE_MAX`
- `headlines`: **Required**, `3–15` items, max `30` chars each
- `descriptions`: **Required**, `2–4` items, max `90` chars each

```json
{
  "campaign_type": "PERFORMANCE_MAX",
  "daily_budget": 100,
  "headlines": ["Best Sidr Honey", "Pure Natural Taste", "Shop Meem Store"],
  "descriptions": ["Premium Sidr honey from trusted farms.", "Same-day delivery available."]
}
```

### Success Response (`202 Accepted`)

```json
{
  "success": true,
  "message": "Google Ad campaign queued for publishing.",
  "data": {
    "id": 13,
    "product_id": 45,
    "campaign_type": "SHOPPING",
    "daily_budget": 40,
    "product_url": "https://store.example.com/products/sidr-honey",
    "headlines": [],
    "descriptions": [],
    "campaign_settings": {
      "merchant_id": "555666777",
      "sales_country": "KW",
      "campaign_priority": 2
    },
    "status": "PROCESSING",
    "created_at": "2026-12-07T08:10:00.000000Z",
    "updated_at": "2026-12-07T08:10:00.000000Z"
  }
}
```

### Validation Error Response (`422 Unprocessable Entity`)

```json
{
  "message": "The merchant id field is required.",
  "errors": {
    "merchant_id": ["The merchant id field is required."]
  }
}
```

---

## 4. Toggle Campaign Status (`ENABLED` ↔ `PAUSED`)

Pauses an `ENABLED` campaign or enables a `PAUSED` campaign on Google Ads and updates the local record.

- **Method & URL**: `PATCH /api/v1/google-ads/{adCampaignId}/toggle`
- **Body**: None

### Success Response (`200 OK`)

```json
{
  "success": true,
  "message": "Google Ad campaign status updated successfully.",
  "data": {
    "id": 13,
    "status": "PAUSED"
  }
}
```

### Error Response (`422 Unprocessable Entity`)
Returned when the campaign is still `PROCESSING` / `FAILED` (not yet published to Google Ads) or if Google Ads API rejects the update:

```json
{
  "success": false,
  "message": "Campaign has not been published to Google Ads yet."
}
```

---

## 5. Recommended Frontend Flow

1. Load campaign types once via `GET /api/v1/google-ads/campaign-types`.
2. Render dynamic form fields based on the selected `campaign_type`.
3. Submit via `POST /api/v1/products/{productId}/google-ads` (expect `202`).
4. While any campaign in the list has `status === "PROCESSING"`, poll `GET /api/v1/products/{productId}/google-ads` every 3–5 seconds until `status` transitions to `"ENABLED"` or `"FAILED"` (and display `error_message` on `"FAILED"`).
5. Provide a Pause/Resume switch calling `PATCH /api/v1/google-ads/{adCampaignId}/toggle` (disabled while `status === "PROCESSING"` or `"FAILED"`).
