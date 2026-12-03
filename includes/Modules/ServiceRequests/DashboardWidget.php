<?php
/**
 * WordPress dashboard widget summarising recent Service Requests.
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered, exactly the BotThrottle\DashboardWidget pattern
 * (PLAN.md 20.10): static register()/add()/render(), no React - this
 * widget lives on the native wp-admin dashboard, not inside the SPA.
 */
final class DashboardWidget {

	private const STATUS_COLORS = array(
		'open'        => '#d63638',
		'in_progress' => '#dba617',
		'done'        => '#16a34a',
	);

	/**
	 * Register the widget on the dashboard.
	 */
	public static function register(): void {
		add_action( 'wp_dashboard_setup', array( self::class, 'add' ) );
	}

	/**
	 * Add the widget (admins only).
	 */
	public static function add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			'uxstudio_service_requests_widget',
			__( 'Service Requests - recent', 'ux-studio' ),
			array( self::class, 'render' )
		);
	}

	/**
	 * Render the widget body.
	 */
	public static function render(): void {
		$requests = self::recent( 8 );
		$screen   = admin_url( 'admin.php?page=ux-studio#/module?id=service-requests' );
		?>
		<div class="uxs-sr-widget" style="font-size:13px;">
			<?php if ( empty( $requests ) ) : ?>
				<p style="color:#646970;font-style:italic;"><?php esc_html_e( 'No service requests recorded yet.', 'ux-studio' ); ?></p>
			<?php else : ?>
				<table style="width:100%;border-collapse:collapse;font-size:12px;">
					<thead>
						<tr>
							<th style="text-align:left;color:#646970;"><?php esc_html_e( 'Request', 'ux-studio' ); ?></th>
							<th style="text-align:left;color:#646970;"><?php esc_html_e( 'Status', 'ux-studio' ); ?></th>
							<th style="text-align:left;color:#646970;"><?php esc_html_e( 'Requester', 'ux-studio' ); ?></th>
							<th style="text-align:right;color:#646970;"><?php esc_html_e( 'When', 'ux-studio' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $requests as $row ) : ?>
							<?php
							$status = (string) $row['status'];
							$color  = self::STATUS_COLORS[ $status ] ?? '#646970';
							?>
							<tr>
								<td style="padding:4px 0;"><strong>#<?php echo (int) $row['id']; ?></strong> <?php echo esc_html( mb_strimwidth( (string) $row['title'], 0, 40, '…' ) ); ?></td>
								<td>
									<span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:11px;font-weight:600;color:#fff;background:<?php echo esc_attr( $color ); ?>;">
										<?php echo esc_html( $status ); ?>
									</span>
								</td>
								<td style="color:#646970;padding-right:8px;">
									<?php echo esc_html( (string) ( $row['requester_name'] ?: $row['requester_email'] ) ); ?>
								</td>
								<td style="text-align:right;color:#646970;white-space:nowrap;">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: human-readable time difference, e.g. "2 hours". */
											__( '%s ago', 'ux-studio' ),
											human_time_diff( strtotime( (string) $row['created_at'] ), current_time( 'timestamp' ) )
										)
									);
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<p style="margin-top:10px;">
				<a href="<?php echo esc_url( $screen ); ?>" class="button button-small"><?php esc_html_e( 'Open Service Requests', 'ux-studio' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Most recent requests, decoupled from Module::list_items() on purpose
	 * (same pattern as BotThrottle\Log / Forms\Submissions): the widget must
	 * keep working even if the module's REST-facing formatting changes.
	 *
	 * @param int $limit Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function recent( int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, created_at, title, status, requester_email, requester_name
				   FROM {$wpdb->prefix}uxstudio_service_requests
				  ORDER BY id DESC
				  LIMIT %d",
				$limit
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}
}
