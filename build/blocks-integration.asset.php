<?php
/**
 * Asset file for GetPayIn blocks integration.
 *
 * The version is the plugin version, so a browser loads the new block script after an update. The
 * plugin defines the constant before it loads this file; when something else loads the file
 * first, the version is the time the script was last changed, so it still changes with the script.
 */

return array(
    'dependencies' => array(
        'wc-blocks-registry',
        'wc-settings',
        'wp-element',
        'wp-html-entities',
        'wp-i18n'
    ),
    'version' => defined('PAYLINK_VERSION') ? PAYLINK_VERSION : (string) filemtime(__DIR__ . '/blocks-integration.js'),
);

