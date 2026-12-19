# Monitoring

Ansilume exposes a `/metrics` endpoint for external monitoring systems. No authentication is required — restrict access via network policy or reverse-proxy rules if needed.

## Endpoints

| URL | Format | Use case |
|-----|--------|----------|
| `GET /metrics` | Prometheus OpenMetrics | Prometheus, Grafana, VictoriaMetrics |
| `GET /metrics?format=json` | JSON | Custom dashboards, scripts, Datadog, Zabbix |
| `GET /health` | JSON | Load balancer probes, Docker healthchecks |

## Prometheus setup

Add a scrape target to your `prometheus.yml`:

```yaml
scrape_configs:
  - job_name: ansilume
    static_configs:
      - targets: ['ansilume:8080']
    metrics_path: /metrics
    scrape_interval: 30s
```

## Available metrics

### Infrastructure health

| Metric | Type | Description |
|--------|------|-------------|
| `ansilume_database_up` | gauge | Database reachable (1) or down (0) |
| `ansilume_database_latency_ms` | gauge | Database probe latency in ms |
| `ansilume_redis_up` | gauge | Redis reachable (1) or down (0) |
| `ansilume_redis_latency_ms` | gauge | Redis probe latency in ms |

### Jobs

| Metric | Type | Labels | Description |
|--------|------|--------|-------------|
| `ansilume_jobs_total` | gauge | — | Total number of jobs |
| `ansilume_jobs_by_status` | gauge | `status` | Jobs by status: pending, queued, running, succeeded, failed, canceled, timed_out |
| `ansilume_jobs_avg_duration_seconds` | gauge | — | Average duration of jobs finished in the last hour |
| `ansilume_jobs_with_changes` | gauge | — | Jobs where at least one task made a change |

### Ansible task results

| Metric | Type | Labels | Description |
|--------|------|--------|-------------|
| `ansilume_tasks_total` | gauge | — | Total task results recorded |
| `ansilume_tasks_by_status` | gauge | `status` | All-time task results: ok, changed, failed, skipped, unreachable |
| `ansilume_tasks_last_1h` | gauge | `status` | Task results from the last hour only |

### Host statistics

| Metric | Type | Labels | Description |
|--------|------|--------|-------------|
| `ansilume_host_results_total` | gauge | `result` | Aggregated PLAY RECAP counters: ok, changed, failed, skipped, unreachable, rescued |
| `ansilume_hosts_unique` | gauge | — | Number of unique hosts seen across all jobs |
| `ansilume_hosts_with_changes` | gauge | — | Unique hosts that had at least one change |
| `ansilume_hosts_with_failures` | gauge | — | Unique hosts that had at least one failure |

### Runners

| Metric | Type | Description |
|--------|------|-------------|
| `ansilume_runners_total` | gauge | Total number of registered runners |
| `ansilume_runners_online` | gauge | Runners that checked in within the last 120 seconds |
| `ansilume_runners_offline` | gauge | Registered runners that are not responding |

### Schedules

| Metric | Type | Description |
|--------|------|-------------|
| `ansilume_schedules_total` | gauge | Total number of schedules |
| `ansilume_schedules_enabled` | gauge | Number of enabled schedules |
| `ansilume_schedules_overdue` | gauge | Enabled schedules past due by more than 5 minutes |

### Queue

| Metric | Type | Description |
|--------|------|-------------|
| `ansilume_queue_pending` | gauge | Jobs waiting to be picked up |
| `ansilume_queue_running` | gauge | Jobs currently executing |

### LDAP sync

Only while `LDAP_ENABLED=true`. `ldap/sync` records every run that is no
dry run ([ldap.md](ldap.md#console-commands)); offboarding depends on it.

| Metric | Type | Description |
|--------|------|-------------|
| `ansilume_ldap_sync_last_success_timestamp` | gauge | Unix time the last `ldap/sync` that exited with `0` ended; `0` before the first |
| `ansilume_ldap_sync_last_run_timestamp` | gauge | Unix time the last `ldap/sync` ended, whatever its exit code; absent before the first run |
| `ansilume_ldap_sync_last_exit_code` | gauge | Exit code of the last `ldap/sync`: `0` succeeded, `1` errors or stopped, `78` not configured; absent before the first run |

## Example Grafana queries

```promql
# Job failure rate (last 5 minutes)
rate(ansilume_jobs_by_status{status="failed"}[5m])

# Queue depth
ansilume_queue_pending + ansilume_queue_running

# Change ratio (tasks with changes vs total tasks, last hour)
ansilume_tasks_last_1h{status="changed"} / ignoring(status) ansilume_tasks_last_1h{status="ok"}

# Hosts with failures
ansilume_hosts_with_failures

# Overdue schedules (scheduler down?)
ansilume_schedules_overdue > 0

# Runner availability
ansilume_runners_online / ansilume_runners_total

# Alert: all runners offline
ansilume_runners_online == 0 and ansilume_runners_total > 0

# Alert: no successful ldap/sync for more than 25 hours (or never)
time() - ansilume_ldap_sync_last_success_timestamp > 90000
```

## JSON format

`GET /metrics?format=json` returns the same data as a JSON object
(`ldap_sync` holds `null` for each time and code while LDAP is disabled
or before the first run):

```json
{
  "health": {
    "database_up": true,
    "database_latency_ms": 0.82,
    "redis_up": true,
    "redis_latency_ms": 0.31
  },
  "jobs": {
    "total": 142,
    "by_status": {
      "pending": 0,
      "queued": 1,
      "running": 2,
      "succeeded": 120,
      "failed": 15,
      "canceled": 3,
      "timed_out": 1
    },
    "avg_duration_1h_sec": 34.2
  },
  "tasks": {
    "total": 2840,
    "by_status": { "ok": 2100, "changed": 420, "failed": 80, "skipped": 200, "unreachable": 40 },
    "last_1h": { "ok": 150, "changed": 30, "failed": 5, "skipped": 12, "unreachable": 0 }
  },
  "hosts": {
    "totals": { "ok": 5000, "changed": 1200, "failed": 90, "skipped": 300, "unreachable": 10, "rescued": 5 },
    "unique_hosts": 48,
    "hosts_with_changes": 32,
    "hosts_with_failures": 6,
    "jobs_with_changes": 85
  },
  "runners": { "total": 4, "online": 2, "offline": 2 },
  "schedules": { "total": 10, "enabled": 7, "overdue": 0 },
  "queue": { "pending": 1, "running": 2 },
  "ldap_sync": { "enabled": true, "last_success_at": 1797649200, "last_run_at": 1797649200, "last_exit_code": 0 }
}
```

## Health endpoint

`GET /health` returns a structured health check for load balancers, Docker healthchecks, and uptime monitors.

### Response

- **HTTP 200** — all checks pass, status `"ok"`
- **HTTP 503** — at least one critical check failed, status `"degraded"`

### Checks performed

| Check | What it does | Failure means |
|-------|-------------|---------------|
| `database` | Executes `SELECT 1` against the database | DB connection lost or server down |
| `redis` | Writes a test key with 5s TTL | Redis connection lost or server down |
| `runners` | Checks for online runners (DB `last_seen_at`) | No runners available to execute jobs |
| `scheduler` | Checks for overdue schedules (next_run_at > 5 min past) | Schedule runner likely stopped |

### Example response

```json
{
  "status": "ok",
  "checks": {
    "database": { "ok": true, "latency_ms": null },
    "redis": { "ok": true },
    "runners": { "ok": true, "online": 2, "total": 4 },
    "scheduler": { "ok": true, "enabled": 3, "overdue": 0 }
  },
  "runners": {
    "total": 4,
    "online": 2,
    "offline": 2
  },
  "schedules": {
    "total": 5,
    "enabled": 3
  },
  "queue": {
    "pending": 0,
    "running": 1
  }
}
```

### Notes

- Runners are registered runner agents tracked via `last_seen_at` in the database.
- Runners are considered offline if they haven't checked in within 120 seconds.
- The scheduler check detects overdue schedules — if enabled schedules have a `next_run_at` more than 5 minutes in the past, the schedule-runner container is likely not running.
- No authentication required — restrict access via network rules if the endpoint should not be public.
