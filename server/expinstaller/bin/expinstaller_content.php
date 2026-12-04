<?php
/**
 * The children of the "Installer" content folder (the landing page's node): Channels, Versions, Recipes, Node roles,
 * Checksums, Statistics, Docs, as folders in the parent's section (pre-launch: installer_prelaunch, not readable by
 * Anonymous). Idempotent; plan by default. Run as the installation's user, with its root as current folder:
 *   EXPI_MODE=plan|apply EXPI_PARENT_NODE=<node id> php bin/php/ezexec.php <path>/expinstaller_content.php -s <siteaccess>
 * Prints PLAN/PASS/SKIP lines and one RESULT line with the node ids (for [InstallerSettings] in expinstaller.ini).
 *
 * @copyright Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 */

$mode = getenv( 'EXPI_MODE' ) ?: 'plan';
$parentNodeID = (int)getenv( 'EXPI_PARENT_NODE' );
$cli = eZCLI::instance();
$children = array(
    'Channels' => 'The release channels of the installer: stable, beta and main, each with its signed manifest.',
    'Versions' => 'Released versions of the installer and the Exponential version each channel installs.',
    'Recipes' => 'The recipes: small declarative files for quickstart, multisite, cluster, Velocity, headless and more.',
    'Node roles' => 'The roles a machine can take in a cluster: web, database, cache and load balancer.',
    'Checksums' => 'sha256 of every published file, and the release public key (minisign).',
    'Statistics' => 'Download and install statistics, aggregated, with no personal data.',
    'Docs' => 'How to use the Exponential Installer.',
);

if ( !in_array( $mode, array( 'plan', 'apply' ), true ) || $parentNodeID <= 2 )
{
    $cli->error( 'FAIL set EXPI_MODE=plan|apply and EXPI_PARENT_NODE (the Installer folder\'s node id)' );
    $script->shutdown( 1 );
}
$parent = eZContentObjectTreeNode::fetch( $parentNodeID );
if ( !$parent instanceof eZContentObjectTreeNode )
{
    $cli->error( "FAIL node $parentNodeID does not exist" );
    $script->shutdown( 1 );
}
$admin = eZUser::fetchByName( 'admin' );
if ( !$admin instanceof eZUser )
{
    $cli->error( 'FAIL no admin user to act as' );
    $script->shutdown( 1 );
}
$admin->loginCurrent();
$sectionID = (int)$parent->attribute( 'object' )->attribute( 'section_id' );
$cli->output( "parent node $parentNodeID \"" . $parent->attribute( 'name' ) . "\", section $sectionID" );

$ids = array();
foreach ( $children as $name => $intro )
{
    $found = eZContentObjectTreeNode::subTreeByNodeID( array( 'Depth' => 1, 'DepthOperator' => 'eq', 'Limitation' => array(), 'IgnoreVisibility' => true,
                                                              'ClassFilterType' => 'include', 'ClassFilterArray' => array( 'folder' ),
                                                              'AttributeFilter' => array( array( 'name', '=', $name ) ) ), $parentNodeID );
    if ( $found )
    {
        $node = $found[0];
        $cli->output( "SKIP \"$name\" exists, node " . $node->attribute( 'node_id' ) );
    }
    elseif ( $mode === 'plan' )
    {
        $cli->output( "PLAN create folder \"$name\" under node $parentNodeID in section $sectionID" );
        continue;
    }
    else
    {
        $xml = '<?xml version="1.0" encoding="utf-8"?>' . "\n"
             . '<section xmlns:image="http://ez.no/namespaces/ezpublish3/image/" xmlns:xhtml="http://ez.no/namespaces/ezpublish3/xhtml/" xmlns:custom="http://ez.no/namespaces/ezpublish3/custom/">'
             . '<paragraph>' . htmlspecialchars( $intro, ENT_XML1 ) . '</paragraph></section>' . "\n";
        $object = eZContentFunctions::createAndPublishObject( array(
            'parent_node_id' => $parentNodeID,
            'class_identifier' => 'folder',
            'creator_id' => $admin->attribute( 'contentobject_id' ),
            'section_id' => $sectionID,
            'attributes' => array( 'name' => $name, 'short_name' => $name, 'short_description' => $xml, 'show_children' => '0', 'exclude_from_top_menu' => '1' ),
        ) );
        if ( !$object instanceof eZContentObject )
        {
            $cli->error( "FAIL \"$name\" was not published" );
            $script->shutdown( 1 );
        }
        $node = $object->attribute( 'main_node' );
        $cli->output( "PASS \"$name\" published, node " . $node->attribute( 'node_id' ) . ', object ' . $object->attribute( 'id' ) );
    }
    if ( (int)$node->attribute( 'object' )->attribute( 'section_id' ) !== $sectionID )
    {
        if ( $mode === 'apply' )
        {
            eZContentObjectTreeNode::assignSectionToSubTree( (int)$node->attribute( 'node_id' ), $sectionID );
            $cli->output( "PASS \"$name\" moved to section $sectionID" );
        }
        else
            $cli->output( "PLAN move \"$name\" to section $sectionID" );
    }
    $ids[$name] = (int)$node->attribute( 'node_id' );
}
if ( $mode === 'apply' )
    eZContentCacheManager::clearContentCacheIfNeeded( (int)$parent->attribute( 'contentobject_id' ) );
$cli->output( 'RESULT ' . json_encode( $ids ) );
$script->shutdown( 0 );
