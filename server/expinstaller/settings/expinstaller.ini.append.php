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
