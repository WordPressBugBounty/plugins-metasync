<?php

/**
 * Fired during plugin deactivation
 *
 * @link       https://searchatlas.com
 * @since      1.0.0
 *
 * @package    Metasync
 * @subpackage Metasync/includes
 */

/**
 * Fired during plugin deactivation.
 *
 * This class defines all code necessary to run during the plugin's deactivation.
 *
 * @since      1.0.0
 * @package    Metasync
 * @subpackage Metasync/includes
 * @author     Engineering Team <support@searchatlas.com>
 */
class Metasync_Deactivator
{

	/**
	 * Short Description. (use period)
	 *
	 * Long Description.
	 *
	 * @since    1.0.0
	 */
	public static function deactivate($network_wide = false)
	{
		if ($network_wide && is_multisite()) {
			$site_ids = get_sites(array('fields' => 'ids', 'number' => 0));
			foreach ($site_ids as $site_id) {
				switch_to_blog($site_id);
				try {
					self::deactivate_current_site();
				} finally {
					restore_current_blog();
				}
			}
			return;
		}

		self::deactivate_current_site();
	}

	/**
	 * Clean up the current site's MetaSync cron state.
	 */
	private static function deactivate_current_site()
	{
		// Clean up announce ping counter
		delete_option('metasync_announce_attempt_count');

		// Unschedule every current and legacy MetaSync hook.
		foreach (Metasync_Activator::get_teardown_cron_hooks() as $hook) {
			wp_unschedule_hook($hook);
		}

		// Clear per-site sitemap and OTTO caches during network-wide teardown too.
		delete_transient('metasync_vsm_' . md5('news-sitemap.xml'));
		delete_transient('metasync_vsm_' . md5('video-sitemap.xml'));
		delete_option('metasync_sitemap_virtual_index');
		delete_transient('metasync_otto_js_detected');

		// Soft flush only (no .htaccess rewrite). A hard flush calls
		// save_mod_rewrite_rules(), which opens the site's root .htaccess with an
		// exclusive flock(). On hosts whose cache/optimizer layer also holds that
		// lock (e.g. SiteGround + SG Optimizer), the deactivation request blocks on
		// the lock until max_execution_time and the plugin never deactivates. MetaSync
		// registers its rewrite rules via add_rewrite_rule (stored in the
		// rewrite_rules option, NOT in .htaccess), so a soft flush fully clears them.
		flush_rewrite_rules(false);

		// Reset one-time cleanup flag so it re-runs on next activation/update
		delete_option('metasync_wp299_cron_cleanup_done');
	}
}
