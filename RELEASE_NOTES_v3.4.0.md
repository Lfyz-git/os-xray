# os-xray v3.4.0 — Dashboard and logging

## What's new

- **Xray connections dashboard:** shows service and TUN status, the applied direct node or estimated LeastLoad preferred pool, and node health.
- **Traffic and health metrics:** TUN upload/download throughput, per-node outbound rates and counters, latency, probe loss and fallback designation.
- **Automatic metrics ports:** local ports are assigned automatically for supported LeastLoad configurations, with optional manual override or disabling.
- **Dashboard usability:** structured status cards, stable scrolling and clear visual indicators.
- **Improved logging:** private per-instance logs, safe rotation and bounded boot history.

The preferred pool is an estimate, not the actual node selected for an individual connection. Outbound counters can include health probes. Local metrics endpoints are unauthenticated; disable metrics if local access cannot be trusted.

## Installation and upgrade

Package revision `3.4.0_3` fixes automatic subscription validation with Xray versions that require a `.json` configuration filename. Failed refreshes preserve the working node list and report safe diagnostic reasons; subscription and rotation warnings are sent to the system log. It includes the IPv6 listener validation fix from `3.4.0_2`.

Native packages for **OPNsense 26.7 / FreeBSD 15 amd64** are available through the signed package repository. Existing package installations can be updated via Firmware. Legacy script installations require a separate clean installation; automatic migration is not supported. Existing running processes adopt the new log handling after a controlled instance restart.

[Installation and repository setup](https://github.com/Lfyz-git/os-xray/blob/main/packaging/repository/README.md)
