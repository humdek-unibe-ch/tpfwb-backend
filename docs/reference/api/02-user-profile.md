# User Profile Management APIs

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench Symfony backend.
Last verified: 2026-12-28 (`PUT /auth/user/display-settings` and `display` on user data; D399, D401); 2026-12-19 (`created_at` and `last_login` on user-data, read fresh, F724, D335); 2026-12-18 (own id is the public id, D329); 2026-12-17 (`activity` on user data; `PUT /auth/user/activity-preference`; D321); 2026-12-10 (the client sample reads the text of an error from `message`, F515); 2026-11-30 (request bodies of timezone, password, account delete and validation checked against the schemas).
Source of truth: Controllers, JSON schemas, route definitions, and exported types in this repository.

## Overview

The User Profile Management APIs provide endpoints for users to manage their own account settings, preferences, and personal information. These endpoints require authentication and operate on the currently logged-in user.

## Profile Update Endpoints

### Update User Name

Update the display name for the current user.

**Endpoint:** `PUT /cms-api/v1/auth/user/name`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/update_name.json)
```json
{
  "name": "John Smith"
}
```

**Response:** the full user data, same shape as `GET /auth/user-data` (see below).

**Validation Rules:**
- `name`: Required, string, 1-255 characters

**Error Responses:**
- `400 Bad Request`: Invalid name format
- `401 Unauthorized`: Not authenticated

### Update User Timezone

Set the user's timezone preference for date/time display.

**Endpoint:** `PUT /cms-api/v1/auth/user/timezone`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/update_timezone.json)
```json
{
  "timezone_id": 42
}
```

**Response:**
Returns complete user data (same format as name update)

### Update activity preference

Record whether this participant shares activity with the study team. The user id comes from the token.

**Endpoint:** `PUT /cms-api/v1/auth/user/activity-preference`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/activity_preference.json)
```json
{
  "share": true
}
```

**Response:** `data` is the user-data `activity` object (same shape as `GET /auth/user-data` `activity`).

**Errors:** `401` when not signed in; `409 activity_choice_fixed` when the instance personal choice is `none`; `400 request_invalid` for a malformed body.

The layers that decide tracking are in [activity-tracking.md](../../developer/activity-tracking.md).

**Validation Rules:**
- `timezone_id`: the id of a `timezones` lookup row (IANA code such as `Europe/Zurich`); read the list from `GET /lookups`

**Common Timezones:**
- `UTC` - Coordinated Universal Time
- `America/New_York` - Eastern Time
- `America/Chicago` - Central Time
- `America/Denver` - Mountain Time
- `America/Los_Angeles` - Pacific Time
- `Europe/London` - GMT/BST
- `Europe/Berlin` - CET/CEST
- `Asia/Tokyo` - Japan Standard Time
- `Australia/Sydney` - Australian Eastern Time

### Update display settings

Change how the signed-in person wants the screens to look: light, dark or auto for website and admin, and the look of the admin. The choice is kept in the account (`users.display_settings`) and follows the person to every computer. It gives no right: `acl_version` does not change, and nothing is written to the history or the transaction log.

**Endpoint:** `PUT /cms-api/v1/auth/user/display-settings`

**Authentication:** Required (JWT Bearer token); no permission

**Request Body:** any part, at least one. What is not sent stays.
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/update_display_settings.json)
```json
{
  "color_scheme": "dark",
  "admin": { "accent": "teal" }
}
```

| Field | Values |
| --- | --- |
| `color_scheme` | `light`, `dark`, `auto` |
| `admin.layout` | `rail` (icon bar), `one` (one menu), `two` (two levels) |
| `admin.accent` | `ink`, `indigo`, `teal` |
| `admin.menu_collapsed` | boolean |
| `admin.shade_branch` | boolean |

**Response:**
Returns complete user data (same format as name update); the new values are in [`display`](#get-current-user-data).

**Errors:** `400` for `color_scheme: null`, an unknown value, an unknown field, `{}` and `{ "admin": {} }`; `401` when not signed in; `403 display_settings_while_impersonating` while an administrator acts as another person (nothing is saved).

### Update Password

Change the user's password with current password verification.

**Endpoint:** `PUT /cms-api/v1/auth/user/password`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/update_password.json)
```json
{
  "current_password": "oldpassword123",
  "new_password": "newSecurePassword456!"
}
```

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "message": "Password updated successfully"
  }
}
```

**Password Requirements:**
- 8 to 255 characters (schema); no other strength rule is enforced on the server
- The client may ask for the new password twice; only `current_password` and `new_password` are sent

**Error Responses:**
- `400 Bad Request`: current password incorrect, or a body the schema refuses

### Delete Account

Permanently delete the user's account and all associated data.

**Endpoint:** `DELETE /cms-api/v1/auth/user/account`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
[View JSON Schema](../../../config/schemas/api/v1/requests/auth/delete_account.json)
```json
{
  "email_confirmation": "user@example.com"
}
```

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": false,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "message": "Account deleted successfully"
  }
}
```

**Security Notes:**
- The body must repeat the account email (`email_confirmation`, case-insensitive)
- System accounts cannot be deleted
- This action cannot be undone: the user and their data are removed through `UserDataCleanerService`

**Error Responses:**
- `400 Bad Request`: the email does not match, or a system account
- `401 Unauthorized`: Not authenticated

## User Data Retrieval

### Get Current User Data

Retrieve comprehensive information about the current user including roles, permissions, and groups.

**Endpoint:** `GET /cms-api/v1/auth/user-data`

**Authentication:** Required (JWT Bearer token)

**Response** (`responses/auth/user_data.json`; the `data` object is flat):

```json
{
  "data": {
    "id": "3f2b8c1e-9d4a-4b7e-8f21-0c6d5a4e3b00",
    "email": "user@example.com",
    "name": "Jane Doe",
    "user_name": "jane",
    "blocked": false,
    "acl_stamp": "3f2a9c0d1b7e4a55",
    "acl_version": "17",
    "receives_notifications": true,
    "receives_emails": true,
    "created_at": "2026-12-19T08:08:47Z",
    "last_login": "2026-12-19T08:31:02Z",
    "language": { "id": 2, "locale": "de-CH", "name": "Deutsch" },
    "timezone": { "id": 42, "code": "Europe/Zurich", "name": "Zurich", "description": "..." },
    "roles": [{ "id": 1, "name": "admin", "description": "...", "is_superuser": true }],
    "permissions": ["admin.access", "admin.page.read"],
    "groups": [{ "id": 3, "name": "subject", "description": "..." }],
    "activity": {
      "tracked": false,
      "kinds": { "page_view": false, "click": false },
      "choice": "opt_in",
      "share": false
    },
    "display": {
      "color_scheme": null,
      "admin": { "layout": "rail", "accent": "ink", "menu_collapsed": false, "shade_branch": false }
    }
  }
}
```

`acl_stamp` is computed fresh on every call (not cached) and equals the `X-Acl-Stamp` header of the same reply; a client that sees a different stamp reloads its user data ([31-live-sync-change-notices.md](../../developer/31-live-sync-change-notices.md)). `created_at` and `last_login` are also read fresh after the cache: a sign-in does not empty the user cache. Both are UTC ISO 8601 with `Z`; `last_login` is `null` when there was none. `activity` is also computed after the cache: `tracked` follows the activity layers and is false while an administrator impersonates the caller; `share` is `null` only for a guest. `display` is read fresh after the cache as well and is present for everybody, participants too; the sample shows its defaults. `display.color_scheme` is `null` when the person never chose; a stored value that is not known gives the default of its field. Roles are found by `is_superuser`, never by name.

## Language Settings

### Set User Language

Update the user's preferred language for the interface.

**Endpoint:** `POST /cms-api/v1/auth/set-language`

**Authentication:** Required (JWT Bearer token)

**Request Body:**
```json
{
  "language_id": 2
}
```

**Response:**
```json
{
  "status": 200,
  "message": "OK",
  "error": null,
  "logged_in": true,
  "meta": {
    "version": "v1",
    "timestamp": "2025-01-23T10:30:00Z"
  },
  "data": {
    "language_id": 2,
    "language_locale": "de",
    "language_name": "German"
  }
}
```

**Notes:**
- `language_id` must reference an existing language in the system
- This affects UI language and date/time formatting

## Security Best Practices

1. **Password Strength**: Always enforce strong password requirements
2. **Current Password Verification**: Require current password for sensitive changes
3. **Confirmation for Destructive Actions**: Require explicit confirmation for account deletion
4. **Rate Limiting**: Implement rate limiting on profile update endpoints
5. **Audit Logging**: Log all profile changes for security monitoring
6. **Data Validation**: Validate all input data against strict schemas
7. **Secure Storage**: Never store sensitive data in local storage

## Error Handling

```javascript
// Comprehensive error handling for profile updates
const handleProfileUpdate = async (endpoint, data) => {
  try {
    const response = await apiRequest(endpoint, {
      method: 'PUT',
      body: JSON.stringify(data)
    });

    if (response.status === 200) {
      return { success: true, data: response.data };
    }
  } catch (error) {
    const errorData = error.response?.data;

    if (errorData?.status === 400) {
      // Validation errors
      return {
        success: false,
        error: 'Validation failed',
        details: errorData.message
      };
    } else if (errorData?.status === 401) {
      // Authentication error
      return {
        success: false,
        error: 'Authentication required',
        action: 'redirect_to_login'
      };
    } else if (errorData?.status === 422) {
      // Business logic validation
      return {
        success: false,
        error: 'Invalid data',
        validation: errorData.validation
      };
    } else {
      // Generic error
      return {
        success: false,
        error: 'An unexpected error occurred'
      };
    }
  }
};
```

---

**Next:** [User Validation APIs](./03-user-validation.md) | **Previous:** [Authentication](./01-authentication.md) | **Back to:** [API Overview](../../README.md)
