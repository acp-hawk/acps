# Face Worker Guidance

These instructions apply to `face-worker/`; also follow the root [AGENTS.md](../AGENTS.md).

## Runtime and Dependencies

- This directory is a separate Node project. Install its dependencies from `face-worker`; installing packages at the repository root does not install worker dependencies.
- Use Node.js 22.12 or newer, matching the root Electron runtime requirement. After changing Node versions, reinstall or rebuild native dependencies under the exact Node version that will run the worker.
- `better-sqlite3` and `sharp` include native binaries. If Node reports a `NODE_MODULE_VERSION` mismatch, run `npm rebuild better-sqlite3 sharp` from this directory, then verify `process.versions.modules` and restart the worker.
- `npm start` launches a long-running service. Start only one instance per configured port.

## Service Operations

- The default bind address is `0.0.0.0` and the default port is `3100`; configure them with `FACE_WORKER_BIND` and `FACE_WORKER_PORT`.
- Santa hot-folder watching, composite processing, and the admin status indicator are enabled only when `ENABLE_SANTA_MODE=true`; restart the worker after changing the flag.
- Before starting after `EADDRINUSE`, check `http://127.0.0.1:3100/stats`. A response with `worker_online: true` means the worker is already running; do not start another copy.
- If another process owns the port, identify it before stopping anything. Do not terminate an unknown or supervisor-managed process.
- The Windows login launcher runs through `run-face-worker-supervisor.ps1`, which holds an exclusive file handle to prevent duplicate supervisors and restarts a crashed worker. An `EADDRINUSE` exit stops that supervisor instead of retrying against the existing listener.
- `/stats` is read-only and reports queue counts, the active image age, the oldest queued image, and recent failures. `/wake` and `/enqueue` trigger queue work. `/retry-stalled` requeues failed jobs and processing rows older than 10 minutes only while no image is actively processing. `/restart` exits the worker so its batch supervisor can restart it; startup returns any interrupted processing row to queued.
- The admin dashboard's **Face Queue** tab polls status and provides wake/retry/restart controls. It does not delete queue items or completed results. Restart interrupts a live inference, so use it only when the active job is demonstrably stuck.
- The worker loads root `.env` and then `.env.local`; the latter overrides existing values for this process.
- Run `npm run check` from `face-worker` to verify the configured Node runtime and native modules, package lock, login startup entry, live health endpoints, and the current date's database. It is read-only and exits nonzero when a check fails.
- Run `npm run setup-startup` from `face-worker` once per Windows user/location to register the current user's login startup entry and launch the worker if it is not already running. It requires no administrator rights and does not start a duplicate worker process.