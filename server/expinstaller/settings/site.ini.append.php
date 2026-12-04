<?php /* #?ini charset="utf-8"?

# The API views check themselves (expInstallerServer::visible(): 404 before the launch). Stats and admin keep their
# policies (installer/stats, installer/admin).
[RoleSettings]
PolicyOmitList[]=installer/script
PolicyOmitList[]=installer/key
PolicyOmitList[]=installer/manifest
PolicyOmitList[]=installer/channels
PolicyOmitList[]=installer/recipe
PolicyOmitList[]=installer/checksums
PolicyOmitList[]=installer/download
PolicyOmitList[]=installer/report

*/ ?>
