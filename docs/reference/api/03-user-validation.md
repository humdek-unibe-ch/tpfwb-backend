# User Validation APIs

- **Audience:** developers and integrators.
- **Status:** active.
- **Applies to:** TPF Workbench backend 0.2.0.
- **Last verified:** 2026-12-22 (GET writes nothing; complete checks form inputs, then activates in one transaction); 2026-12-18 (GET and complete answers carry no `user_id`, D313, D327); 2026-12-16 (the link and both routes carry only the 32-hex token; GET sets `activated_at` without consuming the token; D313, D314); 2026-12-08 (the controller calls `UserValidationCompletionService`; behaviour unchanged); 2026-11-30 (rewritten from the controller and schemas: the request has no `user_name`, `confirm_password` or `language_id`, and the answer holds no tokens; invented frontend and test samples removed).
- **Source of truth:** `src/Controller/Api/V1/Auth/UserValidationController.php`, `src/Service/Auth/UserValidationService.php`, `src/Service/Auth/UserValidationCompletionService.php`, `config/schemas/api/v1/requests/auth/complete_validation.json`, `config/schemas/api/v1/responses/auth/validate_token.json`, `config/schemas/api/v1/responses/auth/complete_validation.json`.

A new user (registered through a `register` section, or created by an admin) gets an email with a link `/validate/{token}` (32 hex characters). The `validate` style on that page checks the token and then completes the account. Both routes are public (`api_routes.is_public`). The stored `users.token` is the SHA-256 hex of that token.

## Check the token

`GET /cms-api/v1/validate/{token}`

Looks up the hashed token and writes nothing. `activated_at` stays empty until the account is completed. A blocked account answers `403 account_blocked`. An unknown or used token answers `404 validation_token_invalid`.

```json
{
  "data": {
    "email": "user@example.com",
    "name": "Jane Doe",
    "token_valid": true,
    "message": "Token is valid. You can proceed with account setup."
  }
}
```

The success answer names the person by `email` and `name` only; it carries no user id.

## Complete the account

`POST /cms-api/v1/validate/{token}/complete`

```json
{
  "password": "at-least-8-characters",
  "name": "Jane Doe",
  "section_id": 45,
  "form_inputs": { "section_812": "value" }
}
```

| Field | Rule |
| --- | --- |
| `password` | Required, 8 to 255 characters |
| `name` | Required, 1 to 255 characters |
| `section_id` | Optional: the `validate` section whose extra inputs are sent |
| `form_inputs` | Optional: extra inputs of that section. They are checked against the published `validate` form before the token is used, then saved through `DataService::saveData` as the user's record (`id_users` is the validated user). Unknown keys, `id_users` and other protected keys are `400`. |

No other key is accepted (`additionalProperties: false`).

What happens (`UserValidationCompletionService::complete()`): extra inputs are accepted first, so a refused payload leaves the token unused. Then one transaction checks and clears the hashed token, sets `activated_at`, sets status `active` without changing `blocked`, stores the password and name, saves the inputs, queues a welcome email and writes a `transactions` row. A blocked account answers `403 account_blocked`. A refusal is a `ServiceException` (`404 validation_token_invalid` for an unknown or used token, `400` with the reason) that the controller answers with the same status.

```json
{
  "data": {
    "message": "Account validation completed successfully",
    "email": "user@example.com",
    "name": "Jane Doe"
  }
}
```

The answer signs nobody in: the client sends the person to the login page.

Errors: `404 validation_token_invalid` (unknown or used token), `403 account_blocked`, `400` (`"Account is already active."`, a body the schema refuses, or inputs the form refuses), `500` (unexpected failure; logged).

A new validation email can be sent by an admin (see [07-admin-users.md](07-admin-users.md)); for an active user it is refused.

---

**Next:** [Admin Pages & Sections](./04-admin-pages-sections.md) | **Previous:** [User Profile Management](./02-user-profile.md) | **Back to:** [API Overview](./index.md)
