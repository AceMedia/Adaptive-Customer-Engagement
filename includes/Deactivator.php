<?php
/**
 * Deactivation handler.
 *
 * @package ACE\AdaptiveCustomerEngagement
 */

namespace ACE\AdaptiveCustomerEngagement;

use ACE\AdaptiveCustomerEngagement\Security\Capabilities;

defined( 'ABSPATH' ) || exit;

final class Deactivator {
	/**
	 * Deactivate the plugin.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		Capabilities::remove();
		wp_clear_scheduled_hook( 'ace_purge_expired_raw_data' );
		wp_clear_scheduled_hook( 'ace_sales_lead_digest' );
		wp_clear_scheduled_hook( 'ace_sales_lead_reminders' );
		wp_clear_scheduled_hook( 'ace_sales_weekly_report' );
		wp_unschedule_hook( 'ace_sales_webhook_send' );
		wp_unschedule_hook( 'ace_prospects_refresh' );
	}
}
