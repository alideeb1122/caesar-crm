# Staging verification delivery — ORG1c-3

The reviewed code schedules both identity verification commands every minute,
only for `APP_ENV=staging`, each with `--limit=10`. It uses the existing bounded
database delivery leases; terminal `unknown` results are not blindly resent.
Adding the schedule to code does not install the hosting cron.

After exact-source CI, trusted activation and effective staging configuration
verification, inspect existing crontab first and preserve unrelated entries.
Install exactly one CRM scheduler entry, not separate duplicate delivery jobs:

```cron
* * * * * cd /home/caesar/caesar-crm-staging/current && /usr/local/bin/ea-php84 artisan schedule:run >> /dev/null 2>&1
```

Verify `artisan schedule:list` with the hosted interpreter lists both commands.
Then request a staff verification through its normal form and check the bounded
outbox state/counts, without printing encrypted payloads or verification links.
If SMTP fails or delivery is unknown, inspect safe error/state fields; do not
reset states to queued or increase retry limits. New requests cancel old links
and retain the same-browser setup and existing rate limits.

Code-only rollback to a prior reviewed release does not revert activated users,
audit/history or department state. This slice introduces no migrations. Remove
only the exact added CRM cron line if scheduler rollback is needed; preserve all
other jobs and configuration. Never print SMTP credentials or private APP_KEY.
