<?php
/**
 * Dashboard widget: service requests (PLAN 20.10 pattern).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ServiceRequests;

defined( 'ABSPATH' ) || exit;

/**
 * Counts of open requests and the latest few, with a link to the module screen.
 * Shown to administrators; it can be switched off in the Dashboard Widgets module.
 */
final class DashboardWidget {

	/** Widget id (ModuleWidgets switches it on and off by this id). */
	public const ID = 'uxstudio_service_requests_widget';

	/** The module that owns the data. */
	private static ?Module $module = null;

	/**
	 * Register the widget on the dashboard.
	 *
	 * @param Module $module Owning module.
	 */
	public static function register( Module $module ): void {
		self::$module = $module;
		add_action( 'wp_dashboard_setup', array( self::class, 'add' ) );
	}

	/**
	 * Add the widget.
	 */
	public static function add(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_add_dashboard_widget(
			self::ID,
			__( 'Service requests', 'ux-studio' ),
			array( self::class, 'render' )
		);
	}

	/**
	 * Human label of a request's status (central when paired, local otherwise).
	 *
	 * @param array<string, mixed> $item Formatted request.
	 */
	private static function status_label( array $item ): string {
		$central = array(
			'new'            => __( 'New', 'ux-studio' ),
			'triaged'        => __( 'Triaged', 'ux-studio' ),
			'in_progress'    => __( 'In progress', 'ux-studio' ),
			'waiting_client' => __( 'Waiting for you', 'ux-studio' ),
			'waiting_vendor' => __( 'Waiting for a third party', 'ux-studio' ),
			'resolved'       => __( 'Resolved', 'ux-studio' ),
			'closed'         => __( 'Closed', 'ux-studio' ),
			'rejected'       => __( 'Rejected', 'ux-studio' ),
		);
		$local   = array(
			'open'        => __( 'New', 'ux-studio' ),
			'in_progress' => __( 'In progress', 'ux-studio' ),
			'done'        => __( 'Done', 'ux-studio' ),
			'rejected'    => __( 'Rejected', 'ux-studio' ),
		);
		if ( '' !== (string) $item['central_status'] ) {
			return $central[ $item['central_status'] ] ?? (string) $item['central_status'];
		}
		return $local[ $item['status'] ] ?? (string) $item['status'];
	}

	/**
	 * Render the widget body.
	 */
	public static function render(): void {
		if ( null === self::$module ) {
			return;
		}
		$data   = self::$module->query_items( array( 'per_page' => 5 ) );
		$screen = admin_url( 'admin.php?page=ux-studio#/module?id=service-requests' );
		$counts = $data['counts'];
		$today  = current_time( 'Y-m-d' );
		?>
		<div class="uxs-sr-widget" style="font-size:13px;">
			<p style="margin:0 0 8px;">
				<strong><?php echo esc_html( (string) ( $counts['open'] ?? 0 ) ); ?></strong> <?php esc_html_e( 'new', 'ux-studio' ); ?>
				&middot; <strong><?php echo esc_html( (string) ( $counts['in_progress'] ?? 0 ) ); ?></strong> <?php esc_html_e( 'in progress', 'ux-studio' ); ?>
				&middot; <strong><?php echo esc_html( (string) ( $counts['done'] ?? 0 ) ); ?></strong> <?php esc_html_e( 'done', 'ux-studio' ); ?>
			</p>
			<?php if ( empty( $data['items'] ) ) : ?>
				<p style="color:#646970;font-style:italic;"><?php esc_html_e( 'No service requests yet.', 'ux-studio' ); ?></p>
			<?php else : ?>
				<table style="width:100%;border-collapse:collapse;font-size:12px;">
					<tbody>
						<?php foreach ( $data['items'] as $item ) : ?>
							<?php $overdue = '' !== (string) $item['deadline'] && (string) $item['deadline'] < $today && ! in_array( $item['status'], array( 'done', 'rejected' ), true ); ?>
							<tr>
								<td style="padding:4px 0;">
									<a href="<?php echo esc_url( $screen ); ?>"><?php echo esc_html( (string) $item['title'] ); ?></a>
									<?php if ( $overdue ) : ?>
										<span style="color:#b32d2e;" title="<?php esc_attr_e( 'Past the deadline', 'ux-studio' ); ?>">&#9888;</span>
									<?php endif; ?>
								</td>
								<td style="color:#646970;white-space:nowrap;"><?php echo esc_html( self::status_label( $item ) ); ?></td>
								<td style="text-align:right;color:#646970;white-space:nowrap;">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %s: human-readable time difference, e.g. "2 hours". */
											__( '%s ago', 'ux-studio' ),
											human_time_diff( (int) strtotime( (string) $item['created_at'] ), (int) current_time( 'timestamp' ) ) // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
										)
									);
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
			<p style="margin-top:10px;"><a href="<?php echo esc_url( $screen ); ?>" class="button button-small"><?php esc_html_e( 'Open service requests', 'ux-studio' ); ?></a></p>
		</div>
		<?php
	}
}
