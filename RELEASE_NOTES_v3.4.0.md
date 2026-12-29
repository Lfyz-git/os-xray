# os-xray v3.4.0 — Dashboard and logging

This minor native-package release introduces an OPNsense Dashboard widget and improved per-instance and boot logging.

## What's new

- **Xray connections**: applied connection mode, Xray and TUN helper status, direct node or estimated preferred pool for supported LeastLoad settings.
- Separate TUN upload/download throughput and per-node outbound rates, cumulative counters, latency, probe loss, eligible members and fallback designation.
- Metrics use automatically assigned loopback ports for supported LeastLoad configurations (starting at 18190). Override when a local listener conflicts, or choose off. Existing settings take effect on explicit Apply or fresh initialization, not dashboard polling.
- Stable scrollable layout, colors, no internal node hashes or misleading activity summary. The widget shows estimated preferred members, **not the actual route selected per connection**. Outbound counters can include probes; actual fallback activation is not inferred. Xray Burst versions reporting zero timestamps do not provide proof of measurement freshness.
- Private instance logs with watchdog-driven safe rotation at 600 KiB, retaining three generations; bounded boot history of 150 records. Both Xray and tun2socks writers are supervised and reopened without deliberately restarting the children. If ownership or reopen cannot be verified, rotation is deferred without truncation. Monitor free space if recovery is degraded.

**Security:** Xray debug/vars and pprof are unauthenticated on the applied local metrics listener; clients or proxies with loopback access may reach them. Use off on untrusted systems. No routing control RPC is enabled by the widget. Treat logs as sensitive.

## Distribution and upgrade

- **os-xray 3.4.0** — native plugin package (the 3.3.0_2 fix builds were internal candidates).
- **xray-tun2socks 2.7.0** — separate checksum-verified dependency.
- **xray-core** and **php85-curl** — official OPNsense dependencies, not bundled.

Target: **OPNsense 26.7 / FreeBSD 15 amd64**. Use the signed stable package repository:

`https://lfyz-git.github.io/os-xray/FreeBSD:15:amd64/26.7/stable/repo`

[Repository setup and signing-key verification](packaging/repository/README.md) · [Native package details](docs/native-core-package.md)

Update existing **pkg-installed** versions via Firmware. The package does not call Apply or deliberately stop the running VPN; old open log descriptors cannot be redirected retroactively. Schedule a controlled instance restart when convenient to adopt the new log supervisors. Legacy script installations require separately planned removal, clean installation and reconfiguration. No script migrator or legacy installer archive is provided for this release. Back up configuration and ensure independent console access.

## Validation and limitations

- OPNsense-Lab 26.7.11p3 / amd64, Xray 26.10.21_1 and tun2socks 2.7.0: iterative 3.3.0_2 packages through fix-009. Forced package replacement preserved running Xray and tun2socks PIDs; the widget displayed metrics and the preferred pool with the failed node excluded.
- Maintainer asked to remove the aggregate activity summary; fix-010 made that UI-only change and passed Core Checks and the native FreeBSD build. Additional Lab installation was explicitly waived.
- Automated FreeBSD checks exercised dual-writer reopen, stable child PIDs and failed signal recovery. The maintainer confirmed log viewing and accepted including logging in this release. Complete live old-to-new logging migration, managed restart and full rotation/retention cycle on OPNsense-Lab remain unverified.
- Independent core upgrade, system reboot recovery and package removal are not fully Lab-validated. The entire checklist in the native package guide is not claimed to have passed.
- No changes were installed on the production Styx firewall in this release preparation.
