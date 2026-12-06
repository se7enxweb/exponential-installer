<?php
// The cluster CI's probe, run on a web node through the kernel's own script runner:
//   cd /var/www/exponential && EXP_PROBE=publish EXP_PROBE_TITLE=... php bin/php/ezexec.php /root/probe.php --allow-root-user
// publish: publishes a folder under the root node as the administrator and stores a file through the cluster's file
// handler (the DFS on the shared storage); prints "node <id>". read: prints the file's content as this node's cluster
// file handler sees it.
$title = (string) getenv('EXP_PROBE_TITLE');
$name = 'var/storage/exp-cluster-probe.txt';
if (getenv('EXP_PROBE') === 'node') {
    $node = eZContentObjectTreeNode::fetch((int) getenv('EXP_PROBE_NODE'));
    echo $node ? $node->attribute('name') : 'missing', "\n";
    return 0;
}
if (getenv('EXP_PROBE') === 'read') {
    $file = eZClusterFileHandler::instance($name);
    echo $file->exists() ? $file->fetchContents() : 'missing', "\n";
    return 0;
}
$admin = eZUser::fetchByName('admin');
eZUser::setCurrentlyLoggedInUser($admin, (int) $admin->attribute('contentobject_id'));
$object = eZContentFunctions::createAndPublishObject(['class_identifier' => 'folder', 'parent_node_id' => 2, 'attributes' => ['name' => $title]]);
if (!$object) {
    fwrite(STDERR, "the folder was not published\n");
    return 1;
}
eZClusterFileHandler::instance($name)->storeContents($title, 'binaryfile', 'text/plain');
echo 'node ', $object->attribute('main_node_id'), "\n";
return 0;
