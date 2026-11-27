<?php
/**
 * Uninstall cleanup for Fairshare Maintenance Visit Checklist.
 *
 * @package FairshareMaintenanceVisitChecklist
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'fmvc_state' );
delete_option( 'fmvc_before' );
delete_option( 'fmvc_after' );
delete_option( 'fmvc_logbook' );
delete_transient( 'fmvc_lock' );
