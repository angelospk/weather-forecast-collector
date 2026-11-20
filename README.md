# Weather Forecast Collector

A PHP backend that collects the weather forecast for a set of locations once per
day from [Open-Meteo](https://open-meteo.com/) and [WeatherAPI](https://www.weatherapi.com/),
stores hourly and daily temperature and precipitation in PostgreSQL, and serves
the collected data through a small read-only JSON API.

Every day's forecast is kept as its own record ("run"); a new day never
replaces an older one. So the data answers two questions a farmer planning
work actually has:

- *Do the providers agree about tomorrow?*
- *How did the forecast for Saturday change during the week?*

---

## 1. Installation and setup

### Prerequisites

- Docker with Docker Compose v2.24 or newer
- A free WeatherAPI key: <https://www.weatherapi.com/signup.aspx> (Open-Meteo needs no key)

### Install and run

```bash
git clone <this repository> weather-forecast-collector
cd weather-forecast-collector
cp .env.example .env            # then set WEATHERAPI_KEY in .env
docker compose up -d --build
```

This starts three containers:

| Service     | What it does |
|-------------|--------------|
| `db`        | PostgreSQL 17, data in the `pgdata` volume |
| `app`       | The JSON API on <http://localhost:8000>. On start it runs the migrations and creates the default location (Larissa, Greece). |
| `scheduler` | Laravel scheduler. Runs `weather:collect` every hour (see [Collection](#collection-schedule)). |

Collect right away instead of waiting for the next full hour, then query the API:

```bash
docker compose exec app php artisan weather:collect
curl http://localhost:8000/api/locations/1/forecasts/daily
```

### Useful commands

```bash
# Add a location (validated: coordinates in range, IANA timezone).
# "--" lets negative coordinates through as arguments, not options.
docker compose exec app php artisan weather:location:add -- "Thessaloniki" 40.6401 22.9444 Europe/Athens
docker compose exec app php artisan weather:location:add -- "Mendoza" -32.8895 -68.8458 America/Argentina/Mendoza

# Collect only some locations / providers, or fetch today's run again
docker compose exec app php artisan weather:collect --location=1 --provider=open-meteo --force

# Run the test suite against a throwaway PostgreSQL
docker compose run --rm test

# Logs (the collector logs every failed fetch)
docker compose logs -f scheduler
```

### Environment variables

All variables are in [`.env.example`](.env.example). The important ones:

| Variable | Default | Meaning |
|----------|---------|---------|
| `WEATHERAPI_KEY` | (empty) | WeatherAPI key. If it is empty, WeatherAPI is skipped with a warning and Open-Meteo still runs. |
| `WEATHERAPI_FORECAST_DAYS` | `3` | Days requested from WeatherAPI. The free plan returns at most 3. |
| `OPEN_METEO_FORECAST_DAYS` | `7` | Days requested from Open-Meteo (max 16). |
| `WEATHER_HTTP_TIMEOUT` | `10` | Seconds per HTTP request. |
| `WEATHER_HTTP_RETRIES` | `2` | Retries inside one fetch, only for connection errors, HTTP 429 and 5xx. |
| `WEATHER_MAX_ATTEMPTS_PER_DAY` | `5` | Fetch attempts per location, provider and day before the collector gives up until the next day. |
| `WEATHER_LOCATION_NAME/LAT/LON/TZ` | Larissa | The location created on first start. |
| `APP_PORT` | `8000` | Host port of the API. |
| `DB_DATABASE/USERNAME/PASSWORD` | `weather` | PostgreSQL credentials (used by both the `db` and the PHP containers). |
| `APP_KEY` | (empty) | Generated at start when empty; the API keeps no encrypted state. |

### API

All endpoints are `GET`, return JSON and are rate limited to 120 requests per
minute per IP. Invalid parameters return `422` with the validation errors.

| Endpoint | Returns |
|----------|---------|
| `/api/locations` | The locations. |
| `/api/locations/{id}/forecasts/daily` | Daily min/max temperature and precipitation. Filters: `provider`, `from`, `to` (local dates, `YYYY-MM-DD`), `issued_on`. |
| `/api/locations/{id}/forecasts/hourly` | Hourly temperature and precipitation, times in UTC. Filters: `provider`, `from`, `to` (ISO 8601 date-times), `issued_on`. |
| `/api/locations/{id}/forecasts/daily/{date}/history` | Every forecast ever made for one local day, per provider, with `lead_days` (how many days ahead it was made). Filter: `provider`. |
| `/api/locations/{id}/runs` | The collection log: one row per provider and day with status, attempts and the last error. Filters: `provider`, `status`, `limit`. |

Without `issued_on`, the daily and hourly endpoints return the latest
successful run of each provider. With `issued_on=2026-11-18` they return the
forecast as it was on that day.

Example: how both providers saw 21 November, collected on the 20th:

```json
GET /api/locations/1/forecasts/daily/2026-11-21/history
{
  "location": { "id": 1, "name": "Larissa", "latitude": 39.639, "longitude": 22.4191, "timezone": "Europe/Athens" },
  "valid_on": "2026-11-21",
  "data": {
    "open-meteo": [ { "issued_on": "2026-11-20", "lead_days": 1, "temperature_min_c": 9.3,  "temperature_max_c": 21.8, "precipitation_mm": 0, ... } ],
    "weatherapi": [ { "issued_on": "2026-11-20", "lead_days": 1, "temperature_min_c": 10.6, "temperature_max_c": 20.2, "precipitation_mm": 0, ... } ]
  }
}
```

---

## 2. Implementation choices

### Stack

| Choice | Why |
|--------|-----|
| **Laravel 13** (PHP 8.4) | Gives the scheduler, HTTP client with retries and fakes, migrations, validation and a test harness out of the box, so the code is mostly domain logic. |
| **PostgreSQL 17** | `timestamptz` for unambiguous hourly times, row-value comparisons, solid JSON support for the raw payloads. The schema uses only portable Laravel column types, so MySQL works too. |
| **FrankenPHP** image | One container serves PHP over HTTP without a separate nginx + php-fpm pair. The same image runs the scheduler. |
| No extra packages | The framework covers everything this needs. Fewer dependencies, less to audit. |

### Data model

```
locations ─┬─< forecast_runs ─┬─< hourly_forecasts   (valid_at UTC, temperature_c, precipitation_mm)
           │  (provider,      └─< daily_forecasts    (valid_on local date, temperature_min_c, temperature_max_c, precipitation_mm)
           │   issued_on, status, attempts, error, raw_response)
```

- **A run is the unit of collection**: one provider, one location, one local
  day of that location (`issued_on`). A unique key on
  `(location_id, provider, issued_on)` makes the collector idempotent: running
  it twice in a day never creates duplicates. Because `issued_on` and the daily
  `valid_on` are both local dates, `lead_days` is a plain date difference.
- **Each day's forecast is kept.** A new day adds a new run; it never replaces
  an older one. This is what makes provider comparison and "how did the
  forecast change" queries possible. The only overwrite is explicit: `--force`
  fetches *today's* run again and replaces its values.
  The cost is more rows (about 240 hourly rows per location per day with the
  default settings), which PostgreSQL handles easily for years at this scale.
- **Typed columns, not a key/value table.** Each variable is a real column with a
  unit in its name (`temperature_c`, `precipitation_mm`). Queries stay simple and
  the database checks the types. The trade-off: a new variable needs a
  migration. With many more variables I would move to a long format
  (`variable`, `value`) table; see [Next steps](#4-next-steps).
- **Status and errors live on the run**, so `/runs` doubles as a monitoring view:
  you can see which provider failed on which day and why.
- **The raw provider response is stored** with each successful run. If a parsing
  bug is found later, or a new variable is needed, past data can be re-parsed
  instead of being lost.

### Differences between providers

Each provider is one class behind the `WeatherProvider` interface
(`app/Weather/Providers`). It translates its API into a common shape
(`HourlyValue`, `DailyValue`) and never touches the database. Adding a provider
means one class and one entry in `config/weather.php`.

The differences the code handles:

| | Open-Meteo | WeatherAPI |
|---|---|---|
| Response shape | Columnar: one `time` array plus one array per variable | Nested: a list of days, each with a list of hours |
| Hourly time | Requested as Unix timestamps (`timeformat=unixtime`) | `time_epoch` (Unix) |
| Daily date | Unix timestamp of local midnight, read in the location timezone | `date`, already local |
| Forecast length | 7 days (configurable, up to 16) | 3 days on the free plan |
| Auth | None | API key in the query string |

**Time handling.** Hourly values are stored in UTC (`timestamptz`) so values from
different providers line up exactly by hour. Daily values belong to the
location's local calendar day, because a farmer's "tomorrow" is a local day:
Open-Meteo is asked for daily aggregates in the location timezone, and
WeatherAPI already returns them per local day.

Open-Meteo applies one fixed UTC offset to all timestamps in a response (the
offset at request time). The daily dates are derived with that offset, so a
daylight-saving change inside the 7-day range does not shift a day.

**Daily values come from the provider**, not from summing the hourly data.
Providers compute daily min/max and totals from finer data than they publish,
so their own aggregates are the better number. The hourly data is stored too,
so the two can be compared.

**Missing values stay `NULL`**, never `0`. For precipitation the difference
between "no rain" and "no data" matters.

### When things go wrong

| Problem | Behaviour |
|---------|-----------|
| Connection error, timeout, HTTP 429 or 5xx | Retried inside the same fetch with a growing delay (`WEATHER_HTTP_RETRIES`). |
| Other HTTP 4xx (bad key, bad parameters) | Not retried, it would fail again. The provider's own error message is stored on the run. |
| Malformed or incomplete response | Rejected before anything is written (missing blocks, arrays of different length, non-numeric values, days without hours). |
| WeatherAPI matched a place in another timezone | Rejected. Its daily values would cover a different 24-hour window than the other providers' days, so mixing them would make comparisons wrong. |
| A fetch still fails | The run is marked `failed` with the error. The scheduler tries again the next hour, up to `WEATHER_MAX_ATTEMPTS_PER_DAY` times. |
| One provider is down | The other providers and locations are not affected. The command exits non-zero so a cron monitor notices. |
| Provider not configured (no key) | Skipped with a warning; the rest still runs. |
| Error while saving | Values of a run are replaced in one transaction, so a run never holds half a forecast. The error fails only that run; the others continue. |
| A forced refresh (`--force`) fails | The forecast that already succeeded stays available; the run keeps the error for inspection. |
| Two collections at the same time (scheduler and a manual run) | A short lock per location and provider lets only one of them fetch; the other skips that pair. The lock expires by itself if the process dies. |
| Secrets | The API key is removed from every stored or logged error message (connection errors include the request URL). Error messages never echo response values. The raw response, which is stored, contains no key. |

### Collection schedule

The scheduler runs `weather:collect` **every hour**, but a location/provider
pair is fetched only while it has no successful run for the location's current
local day. So:

- on a normal day each provider is called **once per location**;
- a failure at 06:00 is retried at 07:00, not tomorrow;
- after a restart or downtime, the next hourly run catches up by itself.


### Free-tier limits

The design keeps the number of calls at the minimum: one request per location,
provider and day, plus a few retries on bad days, with an upper bound set by
`WEATHER_MAX_ATTEMPTS_PER_DAY`. Every variable is fetched in that single request
(hourly and daily together). This stays far below both free quotas even with
hundreds of locations. Two limits do shape the data:

- WeatherAPI's free plan returns only 3 forecast days, so comparisons between
  providers cover 3 days; Open-Meteo alone covers 7.
- Open-Meteo's free API is for non-commercial use. A commercial product would
  need its paid plan; only `OPEN_METEO_BASE_URL` (and an API key parameter)
  would change.

### Tests

37 PHPUnit tests (`tests/`), run against PostgreSQL in Docker with
`docker compose run --rm test`. No test calls a real API: the HTTP client is
faked with fixtures in `tests/Fixtures`, recorded from the real response shapes.

- **Providers**: normalisation (time zones, a DST change, units, nulls),
  request parameters, retry rules (5xx and 429 retried, 4xx not), payload
  validation, timezone mismatch, API key redaction.
- **Collector**: storing a run, once-per-day behaviour, local-day boundaries,
  provider isolation, retry on the next run, the daily attempt limit,
  `--force` (values replaced, no duplicates, failure keeps the old forecast),
  storage errors, the per-pair lock, keeping old runs.
- **API**: latest-run selection, `issued_on` and date filters, hourly UTC
  times, history with lead time, validation errors and 404.

---

## 3. Incomplete requirements

All stated requirements are met. Things I left out on purpose to keep the
scope at the expected size:

- **No authentication on the API.** It is read-only and rate limited, but a real
  deployment would put it behind an API key or the platform's own auth.
- **Time zones with a 30 or 45-minute offset** (for example India, Nepal):
  Open-Meteo aligns its hourly series to local hours there, so those hourly
  values sit 30 or 45 minutes off the full UTC hour that WeatherAPI uses. The
  fix is a second Open-Meteo request in UTC for the hourly series; I left it
  out because the current location does not need it and it doubles the calls.
- **No API to manage locations.** Locations are added with an artisan command.

## 4. Next steps

1. **Store observations and score the providers.** Collect what actually
   happened (for example from Open-Meteo's historical API) and compute errors per
   provider and lead time. That turns the archive into an answer to "which
   provider should I trust for frost warnings here?".
2. **Queue one job per location and provider** when the number of locations
   grows, with a rate limiter per provider, instead of one sequential command.
3. **Long-format values** (`variable`, `value`, `unit`) once more variables are
   added (wind, humidity, soil moisture, evapotranspiration for irrigation), so
   a new variable needs config, not a migration.
4. **Agronomy endpoints** on top of the archive: frost risk (hourly min below a
   threshold, with provider agreement), spray windows (dry hours with low
   wind), irrigation need.
5. **Retention for raw payloads** (for example, keep 90 days) and table
   partitioning by month for the hourly table.
6. **Operational extras**: OpenAPI spec, a health check that fails when today's
   collection failed, alerts on repeated failures.

## 5. Additional notes

- Default location: Larissa, in the Thessaly plain, the largest farming area in
  Greece. Change it with the `WEATHER_LOCATION_*` variables before the first
  start, or add more locations with `weather:location:add`.
- The provider fetches the forecast for the exact coordinates. WeatherAPI and
  Open-Meteo each snap them to their own grid point; the raw response keeps the
  coordinates each provider actually used.
- CI (GitHub Actions) runs the same `docker compose run --rm test` on every push.
