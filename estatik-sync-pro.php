<?php
/*
Plugin Name: Estatik SyncPro
Description: MLS synchronization enhancements and direct agent CSV exports for Estatik.
Version: 1.2.0
Requires PHP: 7.4
Author: Zutechs LLC
Text Domain: estatik-sync-pro
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/includes/class-estatik-sync-pro.php';
require_once __DIR__ . '/includes/class-estatik-sync-pro-member-reader.php';
require_once __DIR__ . '/includes/class-estatik-sync-pro-member-exporter.php';

Estatik_SyncPro::instance();
