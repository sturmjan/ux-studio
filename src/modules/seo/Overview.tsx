/**
 * Master switch, part switches and coexistence with other SEO plugins.
 */
import { __, sprintf } from '@wordpress/i18n';
import { Info } from 'lucide-react';
import { type SectionPayload, isTree, useSection } from './api';
import { Loading } from './Common';

interface General extends SectionPayload {
	other_plugin: string;
	available: string[];
}

const PLUGINS: Record< string, string > = {
	'rank-math': 'Rank Math',
	yoast: 'Yoast SEO',
	aioseo: 'All in One SEO',
	seopress: 'SEOPress',
	'the-seo-framework': 'The SEO Framework',
	'slim-seo': 'Slim SEO',
	smartcrawl: 'SmartCrawl',
	squirrly: 'Squirrly SEO',
};

function Switch( { on, label, disabled, onClick }: { on: boolean; label: string; disabled: boolean; onClick: () => void } ): JSX.Element {
	return <button type="button" className={ `uxs-switch${ on ? ' is-on' : '' }` } aria-pressed={ on } aria-label={ label } disabled={ disabled } onClick={ onClick } />;
}

export default function Overview(): JSX.Element {
	const { data, isLoading, save } = useSection< General >( 'general' );

	if ( isLoading || ! data ) {
		return <Loading />;
	}
	const enabled = !! data.values.enabled;
	const parts = isTree( data.values.parts ) ? data.values.parts : {};
	const labels = data.schema.find( ( f ) => 'parts' === f.key )?.fields ?? [];

	return (
		<div className="uxs-groups">
			{ data.other_plugin ? (
				<div className="uxs-notice">
					<p>
						<Info size={ 16 } aria-hidden="true" />{ ' ' }
						{ sprintf(
							/* translators: %s: name of an SEO plugin. */
							__( '%s is active, so UX1 Studio prints no SEO tags on the site. You can prepare the settings here; the output starts after that plugin is deactivated.', 'ux-studio' ),
							PLUGINS[ data.other_plugin ] ?? data.other_plugin
						) }
					</p>
				</div>
			) : null }
			{ save.error instanceof Error ? <p className="uxs-notice__error" role="alert">{ save.error.message }</p> : null }
			<div className="uxs-form">
				<div className="uxs-form__row">
					<label>{ __( 'SEO output', 'ux-studio' ) }</label>
					<Switch on={ enabled } label={ __( 'SEO output', 'ux-studio' ) } disabled={ save.isPending } onClick={ () => save.mutate( { enabled: ! enabled } ) } />
					<p className="uxs-form__help">{ __( 'Prints titles, meta descriptions, indexing rules and social sharing tags on the public site. While it is off, the site stays exactly as it was. The markdown version for AI bots does not depend on this switch.', 'ux-studio' ) }</p>
				</div>
			</div>
			{ enabled ? (
				<>
					<h2 className="uxs-form__section">{ __( 'Parts', 'ux-studio' ) }</h2>
					<div className="uxs-form">
						{ labels
							.filter( ( f ) => data.available.includes( f.key ) )
							.map( ( f ) => (
								<div key={ f.key } className="uxs-form__row">
									<label>{ f.label }</label>
									<Switch on={ !! parts[ f.key ] } label={ f.label } disabled={ save.isPending } onClick={ () => save.mutate( { parts: { [ f.key ]: ! parts[ f.key ] } } ) } />
								</div>
							) ) }
					</div>
				</>
			) : null }
		</div>
	);
}
