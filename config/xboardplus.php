<?php
return [
    'version' => env('XBOARDPLUS_VERSION', '1.0.1'),
    'release_channel' => 'manual',
    'online_window_seconds' => (int) env('XBOARDPLUS_ONLINE_WINDOW_SECONDS', 300),
    'node_installer_url' => env('XBOARDPLUS_NODE_INSTALLER_URL', env('XBOARD_NODE_INSTALLER_URL', 'https://raw.githubusercontent.com/Sakawat-hossain/xboardnodeplus/main/install.sh')),
];
