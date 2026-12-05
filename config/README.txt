!!! Make sure this directory is not accessible in your Web-Server config !!!

This directory now also contains the SQLite runtime store for the new queue/template system.

Files:

static_config.json
Static codec/language metadata and scan module definitions.

decision_template.json
Legacy decision template. The new runtime seeds its first editable template from this file.

runtime.sqlite
SQLite database for jobs, batches, templates, worker state and events.

worker-feedback.jsonl
Append-only worker feedback stream. Each line is a JSON object with the current worker state.

Output storage:
- Video jobs using `move` or `error` require hard links within each output directory.
  The worker checks this before starting FFmpeg. Local Linux filesystems such
  as ext4 typically support hard links. exFAT does not, and support on network
  mounts depends on the server and mount configuration.
- `overwrite` uses atomic rename within the output directory. Where hard links
  are available, it keeps a reference to the output until the job is marked
  complete. Recovery reports an unverifiable publication as a conflict and
  retains any remaining temporary output for inspection.
- Deleting a job or batch first records a `deleting` state, then removes
  retained temporary output. If interrupted, choose Delete again to finish.
  Some temporary files may already have been removed.
- The worker tracks each temporary video and its lock in the job database.
  Recovery waits for an interrupted encoder to release the lock. A retry
  removes the previous temporary video before encoding again.
- On Linux the worker uses /proc to identify the supervising process and its
  encoder across restarts. Recovery stops verified orphaned encoder groups.
  Resuming an interrupted job starts a fresh encode.
- To check recovery and retry on an NFS mount with server-side locking, run
  `QUMA_REVIEW_OUTPUT_ROOT=/path/to/nfs php tests/PullRequestReviewTest.php`
  from the repository root as the worker user.

ID
Simple unique ID for the installation.

Recommended permissions:
- Web server user needs read access to `static_config.json`, `decision_template.json`, `ID`.
- Web server user and queue worker user need read/write access to `runtime.sqlite` and `worker-feedback.jsonl`.
- Do not expose this directory via HTTP.
