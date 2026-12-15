<?php
return [
    'version' => env('XBOARDPLUS_VERSION', '0.1.0-dev'),
    'release_channel' => 'manual',
    'node_installer_url' => env('XBOARDPLUS_NODE_INSTALLER_URL', env('XBOARD_NODE_INSTALLER_URL', 'https://raw.githubusercontent.com/Sakawat-hossain/xboardnodeplus/main/install.sh')),
];
