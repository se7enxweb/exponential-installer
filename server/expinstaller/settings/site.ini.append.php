<?php /* #?ini charset="utf-8"?

# The API views check themselves (expInstallerServer::visible(): 404 before the launch). Stats and admin keep their
# policies (expinstaller/stats, expinstaller/admin).
[RoleSettings]
PolicyOmitList[]=expinstaller/script
PolicyOmitList[]=expinstaller/key
PolicyOmitList[]=expinstaller/manifest
PolicyOmitList[]=expinstaller/channels
PolicyOmitList[]=expinstaller/versions
PolicyOmitList[]=expinstaller/recipe
PolicyOmitList[]=expinstaller/checksums
PolicyOmitList[]=expinstaller/download
PolicyOmitList[]=expinstaller/report
PolicyOmitList[]=expinstaller/telemetry
PolicyOmitList[]=expinstaller/schema

*/ ?>
