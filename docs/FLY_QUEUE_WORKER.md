# Fly.io queue worker

The web process and one Laravel worker run under Supervisor on the same Fly Machine. Keep exactly one `app` Machine in `fra` with the existing `erp_storage` volume mounted at `/var/www/html/storage/app`. The SQLite database, queue, and uploaded files are stored on that volume. A separate worker Machine or additional app replicas would have separate volumes and would not share this state. Use shared storage and a shared database before adding replicas.

## Before deploying

- Confirm the existing Machine is attached to the correct volume, and take and verify a backup of the database and uploads. Do not create a new empty volume in place of it.
- Keep the existing `APP_KEY` unchanged. Verify that the AI provider secrets used by the deployment are set (for example, `GEMINI_API_KEY` if it uses Gemini). The worker inherits the app's secrets; no additional worker secret is needed.
- Review Fly.io compute costs before deploying. `min_machines_running = 1` keeps the Machine in the primary region running when idle so jobs can finish without incoming HTTP traffic.

## After deploying to staging

- Check the app's HTTP response and use Fly logs to confirm Apache and `queue` reach `RUNNING`.
- Submit a test AI generation using synthetic data. Confirm that it leaves `queued` and finishes, and that any result attachment is available through the app.
- Review any failed jobs before retrying. The existing AI job has an explicit one-attempt policy; the worker does not retry paid AI calls automatically. Other jobs without their own override get up to three attempts with a 10-second backoff. The worker times out after 80 seconds and the database reservation expires after 120 seconds.
- For a planned Machine stop, Supervisor asks the worker to finish its current job before stopping Apache. Fly's shutdown grace period is best effort, so a forced stop can still interrupt a job.
