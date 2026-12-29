# Native OPNsense package: os-xray 3.4.0 (v3.4.0)

The standard native build is provided under `packaging/native/` and uses
`opnsense/plugins/Mk/plugins.mk` to generate a genuine FreeBSD `.pkg`,
including OPNsense plugin metadata, generated package hooks and dependencies.

## Packages

- **os-xray 3.4.0**: MVC/GUI, service actions, boot/cron integration, config
  generator and subscription manager. No bundled Xray or tun2socks executable.
- **xray-core**: regular OPNsense package (`security/xray-core`). The plugin
  uses `/usr/local/bin/xray`; its version is independent of os-xray.
- **xray-tun2socks 2.7.0**: separately packaged FreeBSD amd64 upstream binary,
  downloaded with pinned SHA-256 and installed under
  `/usr/local/libexec/os-xray/tun2socks`, never on top of an official package.
- **php85-curl**: normal OPNsense package needed by HTTPS subscriptions.

The native plugin depends on the three other packages. The **signed private stable and test
repositories** carry `os-xray` and `xray-tun2socks`; the official OPNsense
repository provides `xray-core` and `php85-curl`.

## Build

The `Build native OPNsense packages` GitHub Actions workflow uses an isolated
FreeBSD 15.1 amd64 VM and the upstream OPNsense plugin build system.
On a FreeBSD build host, with `opnsense/plugins` checked out at
`./opnsense-plugins` and build dependencies installed:

```sh
sh packaging/native/build.sh
```

Build output in `dist/`: `os-xray-3.4.0.pkg` and
`xray-tun2socks-2.7.0.pkg`. No installation on a running OPNsense system
takes place during CI. The generated plugin package includes normal OPNsense
post-install integration hooks, without running the old installer or Apply.

## Scope and installation policy

- **Clean installation only**, with `pkg` and matching OPNsense repositories.
- Only **pkg-to-pkg upgrades** will be supported. No scripts, tests, adapters
  or compatibility paths for `install.sh` or `upgrade.sh`.
- The old v3.2.1 release is independent and remains script-installed; its
  pinned binaries are not modified by this branch.
- Initial acceptance testing was done on **OPNsense test environment**, not example-host.
- The signed **stable** repository is published at
  `https://lfyz-git.github.io/os-xray/FreeBSD:15:amd64/26.7/stable/repo`.
  A separate `/test/repo` channel remains for OPNsense test environment; both are built and
  signed from the same new artifacts. Install only one channel per firewall.
  Install and upgrade via **System → Firmware → Plugins / Updates**.
- OPNsense test environment validated signed catalogue trust, clean GUI installation of
  `3.3.0`, the stock OPNsense `xray-core` dependency, native GUI update to
  `3.3.0_1`, successful subscription refresh, Xray/tun2socks startup and
  IPv4 client egress through the CZ (`192.0.2.10`) and KG
  (`192.0.2.11`) Example exits using LeastLoad. The Lab client routed via
  OPNsense test environment gateway `10.250.0.2`.
- Production migration from `install.sh` is intentionally **not** supported.
  An existing legacy device requires a separate, manually planned clean
  installation with backup and reconfiguration, not an in-place pkg upgrade.

## Updating the core from the GUI

Advanced shows installed and repository versions and offers explicit checks
and Xray-core upgrades through `pkg`. On confirmation, the updater records
which managed tunnels are running, stops those tunnels, upgrades only
`xray-core`, validates the applied JSON with the new binary and restarts only
previously running tunnels. Expect a brief interruption. An unmanaged process
blocks the update. Failures leave instances stopped for manual diagnosis.

The independent **Xray-core upgrade path**, system reboot recovery and
package removal have not all been exercised in the final Lab scenario.
Do not treat the successfully tested native plugin package upgrade as proof
that independent core upgrades are validated.
There is no automatic core rollback or unattended upgrade.

## Issue 22 · Dashboard

The internal 3.3.0_2 candidates remain test-only. Version 3.4.0 is the approved release version; building it does not deploy or sign with the publication key. See the release notes for actual Lab coverage and the remaining untested scenarios.

Direct Xray outbound counters are unavailable. Interface-wide TUN throughput
is collected independently from FreeBSD link counters (output = upload,
input = download), with verified tun2socks ownership and reset-safe rates.
Xray v26.3.27 metrics repeatedly request a
missing Observatory, accumulating [pending resolutions](https://github.com/XTLS/Xray-core/blob/v26.3.27/core/xray.go).
Only LeastLoad enables metrics. Reapply older direct candidates to remove
existing listeners. The collector skips them even before Apply.

The build-only native workflow uses the event commit SHA for the checkout and
artifact name. Use an isolated disposable FreeBSD 15.1 amd64
builder and an isolated OPNsense 26.7 Lab snapshot. Record immutable source and package hashes. Never feed build-only artifacts to publication: the signed catalogues require a fresh rebuild on main. No legacy installer or model data migration is needed.
The optional port field defaults to auto. Blank legacy values resolve to auto
on the next explicit Apply or fresh initialization; existing running configs are
not reconfigured by dashboard polling or the watchdog. Use off to disable.
The model version stays unchanged.

Add **Xray connections** under Dashboard with the Xray view privilege or existing
service privilege. For LeastLoad the default auto setting assigns a separate
port from 18190–28189, avoiding configured SOCKS and explicit metrics ports.
Auto enables metrics only when SOCKS listens on 127.0.0.1; a network-exposed
SOCKS listener requires an explicitly configured metrics port.
Apply validates OS listener ownership; override the port if a local service
conflicts. This exposes **unauthenticated debug/vars and pprof to local clients**,
including any proxy capable of reaching loopback. Use off on untrusted systems. The widget never enables control RPCs. The collector reads
only the applied 127.0.0.1 listener, checks process and socket snapshots before
and after polling, and discards mismatches. OS snapshots cannot exclude a
transient change and restoration between samples. No credentials, full configs,
debug payloads or command lines belong in dashboard responses. Use descriptive
names and tags without secrets.

Source reference, not a Lab run: the earlier lifecycle report mentions Xray
26.3.27. Compare the installed version with upstream
[metrics](https://github.com/XTLS/Xray-core/blob/v26.3.27/app/metrics/metrics.go),
[configuration](https://github.com/XTLS/Xray-core/blob/v26.3.27/infra/conf/metrics.go),
[Burst](https://github.com/XTLS/Xray-core/blob/v26.3.27/app/observatory/burst/burstobserver.go)
and [router RPCs](https://github.com/XTLS/Xray-core/blob/v26.3.27/app/router/command/command.proto).
Omitting the tag can synthesize Metrics. Reserve os-xray-metrics and reject
selector collisions. GET /debug/vars can independently expose the following.

- stats.outbound[tag].uplink and downlink are cumulative bytes. The API sends
  decimal strings. Deltas require the same process, file and node within 35 s.
  Probes can move counters. Neither user activity nor fallback activation is proven.
- observatory[tag].health_ping.all and fail count probes (omitted zero fail
  follows Go omitempty). delay is mean milliseconds. In Xray 26.10.21
  [Burst Observer](https://github.com/XTLS/Xray-core/blob/v26.10.21/app/observatory/burst/burstobserver.go)
  last_try_time and last_seen_time are explicitly zero; the widget shows the
  reported health without a fabricated timestamp. Burst discards samples past
  twice the sampling period; if a valid Unix timestamp exists, stale is marked
  beyond that window.
- Membership and fallback use the applied selector and fallbackTag. Source
  names are current labels for matched IDs only. Unmatched hashes or differing
  candidates leave applied identity unknown. Stable node hashes are used only
  internally, not rendered. The read-only estimate of the preferred pool uses
  current Burst reports and os-xray's supported unweighted LeastLoad settings,
  following the Xray 26.10.21 [strategy](https://github.com/XTLS/Xray-core/blob/v26.10.21/app/router/strategy_leastload.go).
  Unsupported settings or inconsistent reports remain unknown. No routing RPC
  is enabled: GetBalancerInfo shares RoutingService with OverrideBalancerTarget.
  The estimate is not proof of actual selected routes, traffic or runtime override.
  The widget has a fixed scrollable viewport, preserving expansion and scroll
  state across refreshes.

One GET every 10 s, abort at 6 s or on hide/close. Concurrent collectors fail
fast. Collection rotates through instances within a 2.5 s soft deadline, with
350 ms and 2 MiB per fetch. Final verification adds two commands capped at 1 s
each. Busy, malformed, missing or overdue results must not reuse live values.

Lab acceptance checklist (remaining scenarios are not claimed as passed)

1. Check actual pkg files, executable modes, upgrade from 3.3.0_1, unchanged
   legacy hash/PIDs, configd action registration, widget discovery and no-store.
   Exercise denied, view-only (all mutations denied) and existing service roles.
2. Record ps/sockstat formats, verify loopback only, reject foreign/wildcard
   listeners before Stop, verify self-owned restart, failed Apply and rollback.
3. Exercise direct, duplicate cross-feed tags, pending edits/deleted feeds,
   LeastLoad, probes failing, fallback inside/outside pool, restart/reset and
   disabled/stopped states. Compare sanitized results with local counters.
4. Test slow/malformed endpoints, multiple tabs and many instances, hide/close,
   concurrent Apply and PID replacement. Confirm bounded configd load and no leaks.

## Задача 22 · проверка в Lab

Внутренние сборки 3.3.0_2 не публикуются; релизный пакет — 3.4.0. Зафиксируйте версии и хеш пакета. Порт метрик по умолчанию auto; для поддерживаемого LeastLoad достаточно применить настройки. При конфликте можно указать свободный порт 1024–65535 либо off. **Локальные debug/vars и pprof
доступны без авторизации**, в том числе через прокси с доступом к loopback.

В прямом режиме счётчики недоступны. Примените настройки повторно для удаления старого порта.
Публикация — только явным ручным запуском из main после проверки и согласования. Непроверенные в Lab сценарии отмечены в примечаниях к релизу.

Счётчики uplink/downlink показывают байты, включая возможные пробы. all/fail
показывают число проверок и ошибок, delay — среднюю задержку в мс. При нулевом времени измерения показывается состояние по данным Burst без выдуманной отметки свежести. Фактический выбор узла и включение резерва неизвестны; виджет показывает расчётный предпочтительный пул. Управляющий RPC
отключён. Опрос каждые 10 с, отмена через 6 с, бюджет сбора 2,5 с плюс итоговая
проверка, до 350 мс и 2 МиБ на экземпляр.

В Lab проверьте обновление без перезапуска, права просмотра и запрет изменений,
занятые порты, откат, прямой маршрут, одинаковые имена в разных подписках,
LeastLoad, резерв, ошибки проб, остановку и смену PID. Сравните счётчики при
нескольких вкладках, медленных ответах и параллельном применении настроек.

## 3.4.0 logging and migration

The native minute watchdog checks logs even with automatic service recovery off.
Confirm the existing Xray watchdog autocron entry runs after package upgrade.
Both writers append to /var/log/os-xray-UUID.log (0600). Their separate
daemon(8) supervisors use -H -o and -P, while -p still identifies each child.
No automatic restart flag is used. At 600 KiB the collector retains three
plain generations, atomically replaces the active name and checks the locked
supervisor PID, child command, parent relationship and open inode before HUP.
No signal goes to a child. The private basename avoids overlapping newsyslog
rules. The old newsyslog glob only covers legacy files. FreeBSD 15.1 newsyslog
R supplies a signal number, not a per-file UUID.

This is a periodic threshold, not a quota. Bursts can exceed it between runs.
If reopening fails, the retry marker blocks further rotation until recovery.
Inspect system warnings and the viewer. A failed supervisor open can require a
controlled restart. A bounded fstat -n snapshot checks writable descriptors
on every generation against verified owners, with a reader witness per inode.
Keep the pending .next inode until all writers reopen. No truncation occurs.
Unknown writers or missing owner records can block rotation indefinitely.
Monitor free space during failures. Warnings repeat at most every 15 minutes
per log. Inspect .retry and .degraded markers before recovery. Legacy empty
retry markers require manual review with writers stopped. The boot viewer
accepts only a fixed root-owned legacy summary when new history is absent.
Older inherited descriptors cannot be redirected by
installation. In Lab only, schedule a controlled restart of each legacy pair
and verify both new supervisors. Never restart solely for logging on upgrade.
The viewer also reads bounded legacy plain and bzip2 history for the same UUID.

Boot hooks append fixed UTC start/result summaries to the last 150 records
in /var/log/os-xray-boot.history. Each actual hook invocation can produce a
pair. RAM-backed /var/log can lose prior boots. No package install, manual start
or watchdog tick creates a boot event. In isolated Lab verify an actual reboot,
both POST viewers, private modes, two live PIDs across rotation, retry and
rollback, retention and old-to-new migration. Treat all log access as sensitive.

## Журналы 3.4.0

Проверьте ежеминутное задание watchdog. Xray и tun2socks пишут в общий журнал
экземпляра. При 600 КиБ сохраняются три архива. При длительном сбое возможна
задержка ротации без обрезки файлов. Контролируйте свободное место. Установка не меняет открытые дескрипторы.
В Lab проверьте переход при плановом перезапуске экземпляра, ротацию без
смены PID, повтор после ошибки и реальную загрузку. История загрузки содержит
150 событий. При размещении /var/log в ОЗУ прошлая история может исчезнуть.
