<?php
/**
 * Loads the extension's classes without the installation's autoload array, so the extension works when it is
 * active for one siteaccess only (ActiveAccessExtensions) and before ezpgenerateautoloads has run.
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expinstaller
 */

foreach ( array( 'expinstallerdb', 'expinstallerrequest', 'expinstallerstats', 'expinstallersecurity', 'expinstallerabuse', 'expinstallerreport', 'expinstallerserver', 'expinstallerruns', 'expinstallerrunstore' ) as $expInstallerClassFile )
    require_once __DIR__ . '/' . $expInstallerClassFile . '.php';
unset( $expInstallerClassFile );
