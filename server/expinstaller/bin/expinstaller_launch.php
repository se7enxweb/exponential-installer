<?php
/**
 * The public launch of install.exponential.earth (owner approval): the Installer subtree into section Standard
 * (Anonymous reads it), and the policy expinstaller/stats for the Anonymous role. Idempotent; plan by default.
 *   EXPI_MODE=plan|apply EXPI_PARENT_NODE=<node id> php bin/php/ezexec.php extension/expinstaller/bin/expinstaller_launch.php -s <siteaccess>
 * Public=enabled itself is an INI change ([InstallerSettings] in the siteaccess's expinstaller.ini.append.php).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

$mode = getenv( 'EXPI_MODE' ) ?: 'plan';
$nodeID = (int)getenv( 'EXPI_PARENT_NODE' );
$cli = eZCLI::instance();
if ( !in_array( $mode, array( 'plan', 'apply' ), true ) || $nodeID <= 2 )
{
    $cli->error( 'FAIL set EXPI_MODE=plan|apply and EXPI_PARENT_NODE' );
    $script->shutdown( 1 );
}
$admin = eZUser::fetchByName( 'admin' );
$admin->loginCurrent();
$node = eZContentObjectTreeNode::fetch( $nodeID );
$standard = eZSection::fetchByIdentifier( 'standard' );
if ( !$node instanceof eZContentObjectTreeNode || !$standard instanceof eZSection )
{
    $cli->error( 'FAIL node or section standard missing' );
    $script->shutdown( 1 );
}

// 1. section Standard for the subtree
$current = (int)$node->attribute( 'object' )->attribute( 'section_id' );
if ( $current === (int)$standard->attribute( 'id' ) )
    $cli->output( 'SKIP the subtree is in section Standard' );
elseif ( $mode === 'plan' )
    $cli->output( "PLAN move the subtree of node $nodeID from section $current to Standard (" . $standard->attribute( 'id' ) . ')' );
else
{
    eZContentObjectTreeNode::assignSectionToSubTree( $nodeID, (int)$standard->attribute( 'id' ) );
    $cli->output( 'PASS subtree in section Standard' );
}

// 2. Anonymous: expinstaller/stats
$role = eZRole::fetchByName( 'Anonymous' );
if ( !$role instanceof eZRole )
{
    $cli->error( 'FAIL no Anonymous role' );
    $script->shutdown( 1 );
}
$has = false;
foreach ( $role->attribute( 'policies' ) as $policy )
{
    if ( $policy->attribute( 'module_name' ) === 'expinstaller' && in_array( $policy->attribute( 'function_name' ), array( 'stats', '*' ), true ) )
        $has = true;
}
if ( $has )
    $cli->output( 'SKIP Anonymous has expinstaller/stats' );
elseif ( $mode === 'plan' )
    $cli->output( 'PLAN give Anonymous expinstaller/stats' );
else
{
    $role->appendPolicy( 'expinstaller', 'stats' );
    $role->store();
    eZRole::expireCache();
    eZUser::cleanupCache();
    $cli->output( 'PASS Anonymous has expinstaller/stats' );
}

if ( $mode === 'apply' )
    eZContentCacheManager::clearContentCacheIfNeeded( (int)$node->attribute( 'contentobject_id' ) );
$script->shutdown( 0 );
