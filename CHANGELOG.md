# Changelog

## 0.2.0

- Releases the `WithoutOverlapping` locks of a job whose worker died, when the job is taken again (`release_stale_locks`, on by default).

## 0.1.0

- `queue:on-demand`: one dispatcher starts stock `queue:work` processes while queues have ready jobs; they exit when the queues are empty.
- Groups of queues with per-group and global worker limits.
- Lease renewal from inside running jobs for `database`, `redis` and `sqs`.
- Ready-job counting for `database`, `redis`, `sqs` and `beanstalkd`; `Drivers::extend()` for others.
- Honors `queue:restart` and `queue:pause`; optional idle restart.
- `queue:on-demand:status`.
