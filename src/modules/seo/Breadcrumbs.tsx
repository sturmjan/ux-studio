/**
 * Breadcrumbs: how to place them and what they show.
 */
import { __ } from '@wordpress/i18n';
import type { Field } from '../../app/SettingsForm';
import { PartFields, PartGate } from './parts';

export default function Breadcrumbs(): JSX.Element {
	const toggle = ( key: string, label: string, value: boolean ): Field => ( { key, type: 'toggle', label, default: value } );
	const text = ( key: string, label: string, help?: string ): Field => ( { key, type: 'text', label, help } );
	const fields: Field[] = [
		text( 'separator', __( 'Separator', 'ux-studio' ) ),
		toggle( 'show_home', __( 'Start with the home page', 'ux-studio' ), true ),
		text( 'home_label', __( 'Name of the home page', 'ux-studio' ) ),
		text( 'prefix_archive', __( 'Text of archive pages', 'ux-studio' ), __( '%s stands for the name.', 'ux-studio' ) ),
		text( 'prefix_search', __( 'Text of search results', 'ux-studio' ), __( '%s stands for the searched phrase.', 'ux-studio' ) ),
		text( 'label_404', __( 'Text of a missing page', 'ux-studio' ) ),
		toggle( 'blog_page', __( 'Include the blog page', 'ux-studio' ), true ),
		toggle( 'ancestors', __( 'Include parent categories', 'ux-studio' ), true ),
		toggle( 'primary_term', __( 'Use the primary category', 'ux-studio' ), true ),
		toggle( 'hide_current', __( 'Leave out the current page', 'ux-studio' ), false ),
	];
	return (
		<PartGate parts={ [ 'breadcrumbs' ] } label={ __( 'Breadcrumbs', 'ux-studio' ) }>
			<p className="uxs-form__help">
				{ __( 'Place them with the block or the Elementor widget "Breadcrumbs", with the shortcode, or in a theme template:', 'ux-studio' ) }{ ' ' }
				<code>[uxstudio_breadcrumbs]</code> <code>{ "<?php if ( function_exists( 'uxstudio_breadcrumbs' ) ) { uxstudio_breadcrumbs(); } ?>" }</code>
			</p>
			<PartFields section="breadcrumbs" fields={ fields } />
		</PartGate>
	);
}
