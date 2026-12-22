<?php /* #?ini charset="utf-8"?

[InstallerSettings]
# disabled until the owner approves the launch: anonymous requests get 404, expinstaller/preview and expinstaller/admin
# see everything
Public=disabled
# the signed files (manifests, signatures, installer.sh, minisign.pub, recipes/, dl/); empty: var/expinstaller
FilesDir=
# the load balancer's X-Forwarded-For (last hop) is the client
TrustForwardedFor=enabled
# an internal location of the front web server for the files folder (nginx: location ^~ <prefix> { internal; alias
# <files folder>/; }): large downloads are then sent by the web server, not by PHP. Empty: PHP streams them.
AccelRedirectPrefix=
# node ids of the content tree "Installer" (filled in by the content setup; the API does not need them)
RootNodeID=
StatsNodeID=
PrivacyNodeID=

[Stats]
# raw rows (events, reports, security events) and the daily salts are deleted after this many days;
# aggregates stay forever
RetentionDays=30
# The hosts of your own automation (release proofs, CI, monitors): addresses or CIDR networks, IPv4 or IPv6. Their
# requests are stored as internal and never counted in the public figures (the admin metric "internal" shows them).
# A client can also mark its own requests with the header X-Exp-Internal: 1 (the installer sends it when
# EXP_TELEMETRY_CHANNEL_INTERNAL=1). Keep the real list in the installation's private settings override, e.g.
# InternalSources[]=192.0.2.10
# InternalSources[]=2001:db8:1::/64
InternalSources[]

[Runs]
# The install and upgrade runs of every install path (POST /api/v1/telemetry, expInstallerRunStore)
# Per-run rows are kept this many days, then folded into daily (installs) and monthly (upgrades) totals:
# 1095 = 3 years (owner, 2026-12-13); 1825 to 4383 for 5 to 12 years
KeepRunDays=1095
# Limits, counted from the stored rows (no address needed): new runs and reports per minute, reports per run
NewRunsPerMinute=60
ReportsPerMinute=600
MaxEventsPerRun=400
# The view (ezsite_data expinstaller_runs_view, read by the statistics page) is rebuilt after reports at most every
# this many seconds, and by the daily aggregate
RebuildSeconds=30
SparkWeeks=12

[Abuse]
PerMinute=60
PerHour=600
BurstBinary=10
LoopPerHour=30
AsnPerMinute=1200
BlockSeconds=900
# ASNs with a record of abuse: downloads from them are logged as bad-network
BadAsnList[]

[Alerts]
VerifyFailuresPerHour=5
VerifyFailureMirrors=3

*/ ?>
