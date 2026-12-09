<?php
/**
 * Third-party login - the "Connected accounts" section of the user profile (profile.php and user-edit.php).
 *
 * Shown at the top of the screen (in the Personal Options table): every enabled provider with its state (connected,
 * e-mail, date) and a Connect / Disconnect button. On the own profile both work; on somebody else's profile only
 * Disconnect (a connection is made by the owner of the account, in the browser that is signed in to the provider).
 * A user whose role is not allowed sees a note instead of the buttons.
 *
 * Both buttons use the REST routes of RestController (the nonce of the logged-in user).
 *
 * @package UxStudio
 */

namespace UxStudio\Modules\ThirdPartyLogin;

use WP_User;

defined( 'ABSPATH' ) || exit;

final class Profile {

	private Module $module;

	/**
	 * @param Module $module Owning module.
	 */
	public function __construct( Module $module ) {
		$this->module = $module;
	}

	public function boot(): void {
		add_action( 'personal_options', array( $this, 'render' ) );
	}

	/**
	 * @param mixed $profile_user The user whose profile is shown.
	 */
	public function render( $profile_user ): void {
		if ( ! $profile_user instanceof WP_User ) {
			return;
		}
		$providers = $this->module->enabled_providers();
		if ( empty( $providers ) ) {
			return;
		}

		$own = get_current_user_id() === $profile_user->ID;
		if ( ! $own && ! current_user_can( 'edit_user', $profile_user->ID ) ) {
			return;
		}

		$labels  = $this->module->provider_labels();
		$allowed = $this->module->is_user_allowed( $profile_user );
		$can_link = $own && $allowed && '' !== $this->module->central_app_url() && $this->module->has_secret();
		$rest     = esc_url_raw( rest_url( 'uxstudio/v1/third-party-login/' ) );
		?>
		<tr class="uxstudio-tpl-profile" data-rest="<?php echo esc_attr( $rest ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>" data-user="<?php echo esc_attr( (string) $profile_user->ID ); ?>">
			<th scope="row"><?php esc_html_e( 'Connected accounts', 'ux-studio' ); ?></th>
			<td>
				<?php if ( ! $allowed ) : ?>
					<p class="description"><?php echo esc_html( $own ? __( 'Your role is not allowed to sign in through a third party, so accounts cannot be connected here.', 'ux-studio' ) : __( 'The role of this user is not allowed to sign in through a third party.', 'ux-studio' ) ); ?></p>
				<?php endif; ?>
				<?php foreach ( $providers as $provider ) : ?>
					<?php
					$sub       = (string) get_user_meta( $profile_user->ID, $this->module->sub_meta_key( $provider ), true );
					$email     = (string) get_user_meta( $profile_user->ID, $this->module->email_meta_key( $provider ), true );
					$linked_at = (int) get_user_meta( $profile_user->ID, $this->module->linked_at_meta_key( $provider ), true );
					$label     = (string) ( $labels[ $provider ] ?? $provider );
					?>
					<p style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0 0 8px">
						<strong style="min-width:84px"><?php echo esc_html( $label ); ?></strong>
						<?php if ( '' !== $sub ) : ?>
							<span>
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: e-mail address of the provider account (may be empty), 2: date */
										__( 'Connected %1$s%2$s', 'ux-studio' ),
										'' !== $email ? '(' . $email . ') ' : '',
										$linked_at > 0 ? wp_date( get_option( 'date_format' ), $linked_at ) : ''
									)
								);
								?>
							</span>
							<button type="button" class="button button-small uxstudio-tpl-unlink" data-provider="<?php echo esc_attr( $provider ); ?>"><?php esc_html_e( 'Disconnect', 'ux-studio' ); ?></button>
						<?php elseif ( $own ) : ?>
							<span class="description"><?php esc_html_e( 'Not connected', 'ux-studio' ); ?></span>
							<?php if ( $can_link ) : ?>
								<button type="button" class="button button-small uxstudio-tpl-link" data-provider="<?php echo esc_attr( $provider ); ?>"><?php esc_html_e( 'Connect', 'ux-studio' ); ?></button>
							<?php endif; ?>
						<?php else : ?>
							<span class="description"><?php esc_html_e( 'Not connected', 'ux-studio' ); ?></span>
						<?php endif; ?>
					</p>
				<?php endforeach; ?>
				<?php if ( $own && $allowed && ! $can_link ) : ?>
					<p class="description"><?php esc_html_e( 'Connecting needs the UX1 Network app address and the secret in the settings of Third-Party Login.', 'ux-studio' ); ?></p>
				<?php elseif ( ! $own ) : ?>
					<p class="description"><?php esc_html_e( 'An account is connected by its owner on their own profile. Here you can only disconnect it.', 'ux-studio' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<script>
		( function () {
			var row = document.querySelector( '.uxstudio-tpl-profile' );
			if ( ! row ) { return; }
			function call( path, body ) {
				return fetch( row.getAttribute( 'data-rest' ) + path, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': row.getAttribute( 'data-nonce' ), 'Content-Type': 'application/json' },
					body: JSON.stringify( body || {} )
				} ).then( function ( r ) { return r.json(); } );
			}
			row.addEventListener( 'click', function ( e ) {
				var link = e.target.closest( '.uxstudio-tpl-link' );
				var unlink = e.target.closest( '.uxstudio-tpl-unlink' );
				var button = link || unlink;
				if ( ! button ) { return; }
				button.disabled = true;
				var provider = encodeURIComponent( button.getAttribute( 'data-provider' ) );
				if ( link ) {
					call( 'link/' + provider ).then( function ( j ) {
						if ( j && j.data && j.data.redirect ) { window.location.href = j.data.redirect; return; }
						button.disabled = false;
					} ).catch( function () { button.disabled = false; } );
					return;
				}
				call( 'unlink/' + provider, { user_id: parseInt( row.getAttribute( 'data-user' ), 10 ) } ).then( function () {
					window.location.reload();
				} ).catch( function () { button.disabled = false; } );
			} );
		} )();
		</script>
		<?php
	}
}
