<?php /* #?ini charset="utf-8"?

# runcronjobs.php expinstaller (the systemd timer expinstaller-aggregate.timer runs it every 10 minutes)
[CronjobSettings]
ExtensionDirectories[]=expinstaller

[CronjobPart-expinstaller]
Scripts[]=expinstaller.php

*/ ?>
