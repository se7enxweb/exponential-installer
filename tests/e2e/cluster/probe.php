<?php
// The cluster CI's probe, run on a web node through the kernel's own script runner:
//   cd /var/www/exponential && EXP_PROBE=publish EXP_PROBE_TITLE=... php bin/php/ezexec.php /root/probe.php --allow-root-user
// publish: publishes a folder under the root node as the administrator and stores a file through the cluster's file
// handler (the DFS on the shared storage); prints "node <id>". read: prints the file's content as this node's cluster
// file handler sees it. totp: gives the administrator an authenticator the first time (the way the two-step
// sign-in's console tool does it for automated checks; its secret stays in /root/exp-probe-totp.json) and prints
// "code <current code>", or "code none" when the installation has no two-step sign-in.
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
if (getenv('EXP_PROBE') === 'totp') {
    if (!class_exists('sevenxAuthentication2faHelper')) {
        echo "code none\n";
        return 0;
    }
    $helper = sevenxAuthentication2faHelper::instance();
    $settings = $helper->totpSettings();
    $file = '/root/exp-probe-totp.json';
    if (!is_file($file)) {
        $secret = sevenxAuthentication2faTOTP::generateSecret($settings['bytes']);
        file_put_contents($file, json_encode(['secret' => $secret]));
        chmod($file, 0600);
        $helper->saveUserData((int) $admin->attribute('contentobject_id'), new sevenxAuthentication2fa('totp', $secret, true));
    }
    $secret = json_decode((string) file_get_contents($file), true)['secret'];
    echo 'code ', sevenxAuthentication2faTOTP::code($secret, null, $settings['digits'], $settings['period'], $settings['algorithm']), "\n";
    return 0;
}
eZUser::setCurrentlyLoggedInUser($admin, (int) $admin->attribute('contentobject_id'));
$object = eZContentFunctions::createAndPublishObject(['class_identifier' => 'folder', 'parent_node_id' => 2, 'attributes' => ['name' => $title]]);
if (!$object) {
    fwrite(STDERR, "the folder was not published\n");
    return 1;
}
eZClusterFileHandler::instance($name)->storeContents($title, 'binaryfile', 'text/plain');
echo 'node ', $object->attribute('main_node_id'), "\n";
return 0;
