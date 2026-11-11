<?php
/**
 * Removes Caltrixio settings (including the stored secret key) on uninstall.
 *
 * @package Caltrixio
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'caltrixio_settings' );
delete_option( 'caltrixio_backfill' );
delete_option( 'caltrixio_reported_version' );

// Stop the recurring coupon sync and settings report. Coupons already created stay in WooCommerce.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'caltrixio_sync_coupons' );
	as_unschedule_all_actions( 'caltrixio_report_settings' );
	// And every queued request, retry and history-sync page: their payloads hold customer details.
	as_unschedule_all_actions( '', array(), 'caltrixio' );
}
