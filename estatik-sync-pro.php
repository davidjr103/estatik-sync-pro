<?php
/*
Plugin Name: Estatik SyncPro
Description: MLS sync audit stamps for Estatik imports using reliable post meta hooks.
Version: 1.1.9
Author: Zutechs LLC
Text Domain: estatik-sync-pro
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/includes/class-estatik-sync-pro.php';

Estatik_SyncPro::instance();
