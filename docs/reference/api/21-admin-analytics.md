# Admin Analytics

Audience: Developers and integrators.
Status: active.
Applies to: TPF Workbench backend `0.1.33+`.
Last verified: 2026-12-30 (today's numbers count real people, and staff with `admin.scheduled_job.read` may open today); 2026-12-08 (the tracker reads the request through the request context); 2026-11-30.
Source of truth: `src/Controller/Api/V1/Admin/AdminAnalyticsController.php`, `src/Service/CMS/Admin/AdminAnalyticsService.php`, `src/Service/CMS/Frontend/PageViewTrackerService.php`, schemas under `config/schemas/api/v1/responses/admin/analytics/`, `migrations/Version20261222090234.php`, `db/seed/api_routes.sql`, and `db/seed/rel_api_routes_permissions.sql`.

Read-only aggregates that power the `/admin` dashboard: anonymous page-view
analytics (split by web/mobile) and a "today's operations" snapshot.
`GET /admin/analytics/summary` requires `admin.analytics.read`.
`GET /admin/analytics/today` opens with `admin.analytics.read` or
`admin.scheduled_job.read`.

## Privacy model (how views are tracked)

`PageController` records one view per successfully delivered page through
`PageViewTrackerService::recordView(int $pageId, string $mode)` (live-preview
requests are never counted; tracking failures are logged and never break page
delivery). The service takes no request: the client address, `User-Agent`, host
and `X-Referrer-Host` come from `App\Http\RequestContext`
([32-architecture-layers.md](../../developer/32-architecture-layers.md)).

- Data lands in two daily-aggregate tables: `page_views`
  (`view_date` x `id_pages` x `platform` x `visitor_hash`, `views` counter)
  and `page_view_referrers` (`view_date` x `referrer_host`).
- The visitor key is a **daily rotating HMAC-SHA256**: authenticated users
  hash their user id, guests hash IP + User-Agent, both keyed with the app
  secret **and the UTC date**. No IP address, user agent, or user id is
  stored, and a hash cannot be correlated across days.
- "Unique visitors" therefore means **visitor-days**: multi-day ranges sum
  each day's uniques rather than deduplicating returning visitors.
- A page view is counted only when the page request carries `X-Page-View: 1` (never on prefetch, live refetch or preview; F135).
- External referrers come from the validated `X-Referrer-Host` header the web
  client sends on first navigation; self-referrals and invalid hosts are
  dropped.
- Platform is the resolved page-access mode: `mobile` for mobile-app
  deliveries, everything else counts as `web`.

## GET /cms-api/v1/admin/analytics/summary

Page-view series, totals, top pages, and referrers for a date range.

Query parameters (all optional):

| Parameter | Values | Default |
|-----------|--------|---------|
| `from` | `Y-m-d` | `to` minus 29 days |
| `to` | `Y-m-d` | today (UTC) |
| `granularity` | `day` \| `month` | `day` |
| `platform` | `all` \| `web` \| `mobile` | `all` |

Response `data` (schema `responses/admin/analytics/analytics_summary.json`):

```json
{
  "range": { "from": "2026-06-07", "to": "2026-07-06", "granularity": "day", "platform": "all" },
  "totals": {
    "views": 22, "unique_visitors": 3,
    "web": { "views": 16, "unique_visitors": 2 },
    "mobile": { "views": 6, "unique_visitors": 1 }
  },
  "series": [
    { "period": "2026-07-06", "web_views": 16, "mobile_views": 6, "web_uniques": 2, "mobile_uniques": 1 }
  ],
  "top_pages": [
    { "page_id": 1, "keyword": "home", "url": "/home", "views": 9, "unique_visitors": 2 }
  ],
  "referrers": [
    { "host": "www.google.com", "views": 4 }
  ]
}
```

`series` periods are `Y-m-d` for `day` and `Y-m` for `month` granularity.
`top_pages` and `referrers` are capped at 10 rows. The referrer table is not
platform-split, so the `platform` filter applies to series/totals/top pages
only.

## GET /cms-api/v1/admin/analytics/today

Operations snapshot for the current UTC day. The route opens with
`admin.analytics.read` **or** `admin.scheduled_job.read`; anybody else gets
`403`. Without a token the answer is `401`.

Response `data` (schema `responses/admin/analytics/analytics_today.json`):

```json
{
  "date": "2026-12-30",
  "scheduled_jobs": {
    "due_today": 124, "executed_today": 98,
    "by_status": { "done": 96, "queued": 22, "failed": 4, "skipped": 2 },
    "test_due_today": 5
  },
  "data": { "entries_today": 87, "users_submitted_today": 64, "test_entries_today": 3, "total_tables": 12, "total_rows": 4310 },
  "people": { "signed_in_today": 31, "test_signed_in_today": 2 },
  "visits": { "views_today": 412, "unique_visitors_today": 71, "web_views_today": 268, "mobile_views_today": 144 }
}
```

| Field | Meaning |
| --- | --- |
| `scheduled_jobs` | always there. With `admin.analytics.read`: every job. Without it: only jobs whose person is in `AdminScheduledJobAccess::visibleUserIds()` |
| `due_today`, `by_status`, `executed_today` | jobs of real people and jobs without a person. `test_due_today`: the due jobs of test participants |
| `data`, `people`, `visits` | `null` without `admin.analytics.read` |
| `entries_today`, `users_submitted_today` | without test participants; an entry without a person counts as real. `test_entries_today`: entries of test participants |
| `total_tables` | without tables marked deleted |
| `people.signed_in_today` | people whose `last_login` lies in today; a refresh does not count. Test participants are in `test_signed_in_today` |
| `visits` | everybody; page views are anonymous |

`scheduled_jobs.by_status` keys are the `scheduledJobsStatus` lookup codes of
jobs whose `date_to_be_executed` falls today; `executed_today` counts jobs
that reached `done` today.

## Permissions and routes

Both routes are DB-backed (`api_routes` rows `admin_analytics_summary` and
`admin_analytics_today`, seeded by `db/seed/api_routes.sql`). Summary is
linked to `admin.analytics.read`. Today is linked to `admin.analytics.read`
and `admin.scheduled_job.read` (`db/seed/rel_api_routes_permissions.sql`).
Users without the needed permission receive `403`.

## Consumers

- Frontend `/admin` dashboard (`tpfwb-frontend`
  `src/app/components/cms/dashboard/`, hooks `useAdminAnalytics.ts`).

## Tests

- `tests/Integration/CMS/Admin/AdminAnalyticsTest.php` — permission matrix,
  tracked-view aggregation, platform split, referrer validation.
- `tests/Integration/CMS/Admin/AdminAnalyticsTodayTest.php` — test participants
  count apart, staff without the numbers see their jobs only, both rights see
  every job, sign-ins count people of today, deleted tables do not count.
- `tests/Controller/Api/V1/Admin/AnalyticsSchemaContractTest.php` — the today
  answer fits `analytics_today.json`.
