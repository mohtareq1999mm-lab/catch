# Delete Own Account (Customer Self-Service)

Allows an authenticated customer to delete their own account while preserving all existing orders (`orders`).

## Endpoint

```http
DELETE /api/v1/user/account
```

- **Authentication**: Required (`auth:sanctum`)
- **Rate Limit**: `throttle:authenticated`

## Headers

| Header | Required | Value | Description |
| --- | --- | --- | --- |
| `Authorization` | Yes | `Bearer <token>` | Sanctum access token |
| `Accept` | Yes | `application/json` | JSON response |
| `lang` | No | `ar` \| `en` | Response message language (defaults to `en`) |

## Request Body

None.

## Responses

### `200 OK` — Account Deleted

English (`lang: en` or omitted):

```json
{
  "status": 200,
  "message": "Your account has been deleted successfully",
  "success": true
}
```

Arabic (`lang: ar`):

```json
{
  "status": 200,
  "message": "تم حذف حسابك بنجاح",
  "success": true
}
```

### `401 Unauthorized` — Unauthenticated

Returned when the Bearer token is missing, expired, or invalid.

### `403 Forbidden` — Admin Account Not Allowed

Returned if an `admin` / `super_admin` account attempts to use this customer self-deletion endpoint.

English (`lang: en` or omitted):

```json
{
  "status": 403,
  "message": "Admin accounts cannot be self-deleted",
  "success": false
}
```

Arabic (`lang: ar`):

```json
{
  "status": 403,
  "message": "لا يمكن لحساب الأدمن حذف نفسه من هذا المسار",
  "success": false
}
```

## Frontend Integration Notes

1. **Confirmation**: Show a confirmation dialog before calling `DELETE /api/v1/user/account`.
2. **Session Cleanup**: On `200 OK`, all Sanctum tokens (`personal_access_tokens`) are revoked and active push notification device tokens (`user_device_tokens`) are deactivated on the server. Clear the stored token and user state on the client and redirect to the login or home page.
3. **Orders Preserved**: Existing orders remain intact in the database (`orders`).
