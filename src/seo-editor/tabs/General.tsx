/**
 * Keywords, title and description with live checks.
 */
import { useState } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { Check, CircleAlert, History, Minus, X } from 'lucide-react';
import { message } from '../i18n';
import { Score, type TabProps } from '../Panel';
import { TextField, WidthBar } from '../ui';
import { useEngine } from '../useEngine';
import Suggest from './Suggest';

const ICONS = { good: Check, ok: CircleAlert, bad: X, na: Minus };

export default function General( { engine }: TabProps ): JSX.Element {
	const state = useEngine( engine );
	const { store, boot } = engine;
	const { values, analysis } = state;
	const [ keywords, setKeywords ] = useState( values.keywords.join( ', ' ) );

	const source = ( field: 'title' | 'description' ): string => {
		if ( values[ field ] ) {
			return __( 'Own text for this page.', 'ux-studio' );
		}
		const from = 'title' === field ? boot.templates.titleSource : boot.templates.descriptionSource;
		return 'template' === from ? __( 'From the template of this content type.', 'ux-studio' ) : __( 'From the default template.', 'ux-studio' );
	};

	const field = ( name: 'title' | 'description', label: string ): JSX.Element => (
		<>
			<TextField
				label={ label }
				value={ values[ name ] }
				placeholder={ state[ name ] }
				multiline={ 'description' === name }
				variables
				onChange={ ( v ) => store.set( name, v ) }
				onUndo={ store.canUndo( name ) ? () => store.undo( name ) : undefined }
			>
				<WidthBar text={ state[ name ] } kind={ name } />
				<small>{ source( name ) }</small>
				{ values[ name ].includes( '%' ) ? <small className="uxs-seo__resolved">{ state[ name ] }</small> : null }
			</TextField>
			<Suggest engine={ engine } field={ name } />
		</>
	);

	return (
		<>
			<TextField
				label={ __( 'Focus keywords, separated by commas (the first one is the main one)', 'ux-studio' ) }
				value={ keywords }
				onChange={ ( v ) => {
					setKeywords( v );
					store.set( 'keywords', v.split( ',' ).map( ( k ) => k.trim() ).filter( Boolean ) );
				} }
			/>
			{ field( 'title', __( 'SEO title', 'ux-studio' ) ) }
			{ field( 'description', __( 'Meta description', 'ux-studio' ) ) }

			{ boot.history.length ? (
				<details>
					<summary><History size={ 14 } /> { __( 'Previous texts', 'ux-studio' ) }</summary>
					<ul className="uxs-seo__history">
						{ boot.history.map( ( h, i ) => (
							<li key={ i }>
								<small>{ new Date( h.time * 1000 ).toLocaleString( boot.locale.replace( '_', '-' ) ) }</small>
								<strong>{ h.title || '-' }</strong>
								<span>{ h.description || '-' }</span>
								<button type="button" className="button button-small" onClick={ () => {
									store.set( 'title', h.title );
									store.set( 'description', h.description );
								} }>{ __( 'Restore', 'ux-studio' ) }</button>
							</li>
						) ) }
					</ul>
				</details>
			) : null }

			<h3>{ __( 'Analysis', 'ux-studio' ) } <Score engine={ engine } /></h3>
			{ analysis ? analysis.groups.map( ( group ) => (
				<details key={ group.id } open={ 'good' !== group.status }>
					<summary>{ message( `group.${ group.id }` ) } <small>{ sprintf( '%1$d / %2$d', group.points, group.max ) }</small></summary>
					<ul className="uxs-seo__tests">
						{ analysis.tests.filter( ( t ) => t.group === group.id && 'na' !== t.status ).map( ( t ) => {
							const Icon = ICONS[ t.status ];
							return (
								<li key={ t.id } className={ `is-${ t.status }` }>
									<Icon size={ 14 } aria-label={ 'good' === t.status ? __( 'Passed', 'ux-studio' ) : __( 'To improve', 'ux-studio' ) } />
									<span>{ message( t.message, t.params ) }</span>
								</li>
							);
						} ) }
					</ul>
				</details>
			) ) : <p>{ __( 'Loading…', 'ux-studio' ) }</p> }
		</>
	);
}
